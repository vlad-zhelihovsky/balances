<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Dto\Message\BalanceOperationDto;
use App\Enum\HoldStatus;
use App\Enum\OperationType;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\Messenger\Retry\CommandRetryStrategy;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqMessagePublisher;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Message\AMQPMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Process\Process;
use function array_filter;
use function array_map;
use function implode;
use function var_export;

abstract class WorkerTestCase extends KernelTestCase
{
    private const string TEST_DATABASE = 'balances_test';
    private const string VHOST = '/balances_test';
    protected const string AMQP = 'AMQP_URL';
    private const string ENV = 'APP_ENV';
    private const string DEBUG = 'APP_DEBUG';
    private const string TEST = 'test';
    private const string OFF = '0';
    private const string CONSOLE = 'bin/console';
    private const string CONSUME = 'messenger:consume';
    protected const string COMMANDS = 'commands';
    protected const string OUTBOX = 'outbox';
    protected const string RETRY = 'balances:retry';
    protected const string FAILED = 'failed';
    private const string LIMIT = '--limit=';
    private const int WORKER_TIMEOUT_SECONDS = 60;
    private const string MEMORY = '--memory-limit=96M';
    private const string SLEEP = '--sleep=0.02';
    private const string BUS = 'messenger.bus.default';
    protected const string BAD_DSN = 'amqp://user:pass@127.0.0.1:1/%2Fbalances_test';
    protected const string EUR = 'EUR';
    protected const string ALICE = 'alice';
    protected const string BOB = 'bob';
    protected const string HOLD = 'hold';
    private const string RESET = 'TRUNCATE business.posting, business.hold, business.account, business.operation, messaging.outbox, messaging.failed RESTART IDENTITY';
    private const string INCONSISTENT_ACCOUNTS = <<<'SQL'
        SELECT a.id FROM business.account a
        WHERE a.total_balance <> COALESCE(
            (SELECT SUM(p.amount) FROM business.posting p WHERE p.account_id = a.id), 0
        ) OR a.reserved_balance <> COALESCE(
            (SELECT SUM(h.amount) FROM business.hold h WHERE h.account_id = a.id AND h.status = ?), 0
        )
        ORDER BY a.id
        SQL;
    protected const string BALANCES = 'SELECT total_balance FROM business.account ORDER BY user_id';
    protected const string RESERVED = 'SELECT reserved_balance FROM business.account ORDER BY user_id';
    protected const string MOVEMENTS = 'SELECT amount FROM business.posting ORDER BY amount';
    protected const string TOTAL_EVENTS = 'SELECT COUNT(*) FROM messaging.outbox';
    protected const string TOTAL_FAILED = 'SELECT COUNT(*) FROM messaging.failed';
    protected const string TOTAL_OPERATIONS = 'SELECT COUNT(*) FROM business.operation';
    protected const string REJECTIONS = 'SELECT error_key FROM business.operation WHERE error_key IS NOT NULL';
    protected const string FAILED_ID = 'SELECT id FROM messaging.failed ORDER BY id DESC LIMIT 1';
    private const string BLOCK_OUTBOX = 'ALTER TABLE messaging.outbox ADD CONSTRAINT simulate_failure CHECK (false) NOT VALID';
    private const string RESTORE_OUTBOX = 'ALTER TABLE messaging.outbox DROP CONSTRAINT IF EXISTS simulate_failure';
    protected const string RESTORE_RECEIVER = 'ALTER TABLE business.account DROP CONSTRAINT IF EXISTS simulate_failure';
    private const string LOCK_OPERATIONS = 'LOCK TABLE business.operation IN SHARE MODE';
    private const string WAITERS = "SELECT COUNT(*) FROM pg_locks WHERE relation = 'business.operation'::regclass AND NOT granted";
    protected const string BAD_JSON = '{"version":1}';
    protected const string EVENT_ID = 'eventId';
    protected const string APPLIED = 'applied';
    protected const string RESULT = 'result';
    protected const string ERROR = 'errorCode';
    protected const string REJECTED = 'rejected';
    protected const string CREDIT = 'credit';
    protected const string DEBIT = 'debit';
    protected const string TRANSFER = 'transfer';
    protected const string SECOND = 'second';
    protected const string THIRD = 'third';
    protected const string RESERVE = 'reserve';
    protected const string CONFIRM = 'confirm';
    protected const string PREFIX = 'batch-';

    protected Connection $connection;
    protected RabbitMqConnection $rabbitConnection;
    protected RabbitMqMessagePublisher $messagePublisher;
    protected BalanceMessageCodec $codec;
    private bool $isolated = false;

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    protected function setUp(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertSame(self::TEST_DATABASE, $connection->getDatabase());
        $url = $_SERVER[self::AMQP] ?? null;
        self::assertIsString($url);
        self::assertSame(self::VHOST, rawurldecode(substr((string) parse_url($url, PHP_URL_PATH), 1)));
        $this->connection = $connection;
        $this->rabbitConnection = new RabbitMqConnection($url);
        $this->messagePublisher = new RabbitMqMessagePublisher(new RabbitMqConnection($url));
        new RabbitMqTopology($this->rabbitConnection)->setup();
        $this->purgeCommands();
        $this->rabbitConnection->getOrOpenChannel()->queue_purge(RabbitMqTopology::AUDIT);
        $codec = $container->get(BalanceMessageCodec::class);
        self::assertInstanceOf(BalanceMessageCodec::class, $codec);
        $this->codec = $codec;
        $connection->executeStatement(self::RESTORE_OUTBOX);
        $connection->executeStatement(self::RESTORE_RECEIVER);
        $connection->executeStatement(self::RESET);
        $this->isolated = true;
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    protected function tearDown(): void
    {
        try {
            if ($this->isolated) {
                $this->connection->executeStatement(self::RESET);
                $this->purgeCommands();
                $this->rabbitConnection->getOrOpenChannel()->queue_purge(RabbitMqTopology::AUDIT);
            }
        } finally {
            parent::tearDown();
        }
    }

    /** @throws Exception|InfrastructureException */
    protected function failCreditDuringOutboxWrite(): void
    {
        $this->connection->executeStatement(self::BLOCK_OUTBOX);
        try {
            $this->send($this->money(self::CREDIT, 50));
            $this->worker(4)->mustRun();
        } finally {
            $this->connection->executeStatement(self::RESTORE_OUTBOX);
        }
    }

    /**
     * @return array<string,array<string,mixed>>
     * @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException
     */
    protected function publishEvents(int $count): array
    {
        self::assertSame($count, $this->connection->fetchOne(self::TOTAL_EVENTS));
        $this->worker($count, self::OUTBOX)->mustRun();
        $events = [];
        for ($i = 0; $i < $count; ++$i) {
            $event = $this->event();
            $id = $event[self::EVENT_ID];
            self::assertIsString($id);
            self::assertArrayNotHasKey($id, $events);
            $events[$id] = $event;
        }
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_EVENTS));

        return $events;
    }

    /** @throws MessengerException */
    protected function dispatch(Envelope $envelope, string $transport): void
    {
        $bus = self::getContainer()->get(self::BUS);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch($envelope->with(new ReceivedStamp($transport)));
    }

    protected function money(string $id, int $amount, OperationType $type = OperationType::Credit, string $user = self::ALICE): BalanceOperationDto
    {
        $recipient = $user === self::ALICE ? self::BOB : self::ALICE;

        return new BalanceOperationDto($id, $type, $user, $type === OperationType::Transfer ? $recipient : null, self::EUR, $amount, $type === OperationType::Reserve ? self::HOLD : null);
    }

    /** @throws AMQPExceptionInterface|InfrastructureException */
    private function purgeCommands(): void
    {
        foreach (CommandRetryStrategy::DELAYS_MS as $delay) {
            $this->rabbitConnection->getOrOpenChannel()->queue_purge(RabbitMqTopology::RETRY_QUEUE_PREFIX . $delay);
        }
        $this->rabbitConnection->getOrOpenChannel()->queue_purge(RabbitMqTopology::COMMANDS);
    }

    /** @throws InfrastructureException */
    protected function send(BalanceOperationDto $command): void
    {
        $this->messagePublisher->publishAndWaitForConfirmation($this->codec->encodeCommand($command), RabbitMqTopology::DEFAULT_EXCHANGE, RabbitMqTopology::COMMANDS);
    }

    /** @throws InfrastructureException */
    protected function receive(BalanceOperationDto ...$commands): void
    {
        foreach ($commands as $command) {
            $this->send($command);
        }
        $this->worker(count($commands))->mustRun();
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    protected function race(BalanceOperationDto $first, BalanceOperationDto $second): void
    {
        $this->send($first);
        $this->send($second);
        $this->runWorkers(2, 1);
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    protected function runWorkers(int $count, int $limit): void
    {
        $failedBefore = $this->connection->fetchOne(self::TOTAL_FAILED);
        self::assertIsInt($failedBefore);
        $workers = [];
        for ($i = 0; $i < $count; ++$i) {
            $workers[] = $this->worker($limit);
        }
        $this->connection->beginTransaction();
        try {
            // Release the first INSERT only after every process is waiting in PostgreSQL.
            $this->connection->executeStatement(self::LOCK_OPERATIONS);
            foreach ($workers as $worker) {
                $worker->start();
            }
            $deadline = microtime(true) + 6;
            do {
                usleep(20000);
                $waiting = $this->connection->fetchOne(self::WAITERS);
            } while ($waiting !== $count && microtime(true) < $deadline);
        } finally {
            $this->connection->commit();
            $this->waitForWorkers($workers);
        }

        foreach ($workers as $worker) {
            self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        }
        self::assertSame($count, $waiting);
        $this->assertBalancesConsistent();

        $pending = [];
        foreach (CommandRetryStrategy::DELAYS_MS as $delay) {
            $queue = RabbitMqTopology::RETRY_QUEUE_PREFIX . $delay;
            $pending[$queue] = $this->rabbitConnection->getOrOpenChannel()->queue_declare($queue, true)[1] ?? null;
        }
        $pending[RabbitMqTopology::COMMANDS] = $this->rabbitConnection->getOrOpenChannel()->queue_declare(RabbitMqTopology::COMMANDS, true)[1] ?? null;
        $failedAfter = $this->connection->fetchOne(self::TOTAL_FAILED);
        self::assertIsInt($failedAfter);
        $pending[self::FAILED] = $failedAfter - $failedBefore;
        $unexpected = array_filter($pending, static fn (mixed $count): bool => $count !== 0);
        if ($unexpected !== []) {
            $errors = array_map(static fn (Process $worker): string => $worker->getErrorOutput(), $workers);
            self::fail(var_export($unexpected, true) . PHP_EOL . implode(PHP_EOL, $errors));
        }
    }

    /** @param list<Process> $workers */
    protected function waitForWorkers(array $workers): void
    {
        try {
            // Poll every process to drain stderr. Waiting on just one can block the others before ACK.
            do {
                $running = false;
                foreach ($workers as $worker) {
                    if ($worker->isRunning()) {
                        $worker->checkTimeout();
                        $running = true;
                    }
                }
                if ($running) {
                    usleep(10000);
                }
            } while ($running);
        } finally {
            // Stop any remaining processes before tearDown truncates the tables.
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(0);
                }
            }
        }
    }

    /** @throws Exception */
    protected function assertBalancesConsistent(): void
    {
        $ids = $this->connection->fetchFirstColumn(self::INCONSISTENT_ACCOUNTS, [HoldStatus::Active->value]);
        self::assertSame([], $ids);
    }

    /**
     * @return array<string,mixed>
     * @throws AMQPExceptionInterface|InfrastructureException|JsonException
     */
    protected function event(string $queue = RabbitMqTopology::AUDIT): array
    {
        $delivery = $this->rabbitConnection->getOrOpenChannel()->basic_get($queue, true);
        self::assertInstanceOf(AMQPMessage::class, $delivery);
        $data = json_decode($delivery->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertArrayHasKey(self::EVENT_ID, $data);

        return $data;
    }

    protected function worker(int $limit, string $transport = self::COMMANDS): Process
    {
        // Messenger exits successfully on --time-limit, even with messages left in the queue.
        return $this->console(self::CONSUME, $transport, self::LIMIT . $limit, self::SLEEP, self::MEMORY)
            ->setTimeout(self::WORKER_TIMEOUT_SECONDS);
    }

    protected function console(string ...$arguments): Process
    {
        return new Process([PHP_BINARY, self::CONSOLE, ...$arguments], PROJECT_ROOT, [self::ENV => self::TEST, self::DEBUG => self::OFF], timeout: 18);
    }
}
