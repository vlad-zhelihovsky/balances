<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqMessagePublisher;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Message\AMQPMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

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
    private const string LIMIT = '--limit=';
    private const int WORKER_TIMEOUT_SECONDS = 60;
    private const string MEMORY = '--memory-limit=96M';
    private const string SLEEP = '--sleep=0.02';
    protected const string BAD_DSN = 'amqp://user:pass@127.0.0.1:1/%2Fbalances_test';
    protected const string EUR = 'EUR';
    protected const string ALICE = 'alice';
    protected const string BOB = 'bob';
    protected const string HOLD = 'hold';
    private const string RESET = 'TRUNCATE business.posting, business.hold, business.account, business.operation, messaging.outbox, messaging.failed RESTART IDENTITY';
    protected const string BALANCES = 'SELECT total_balance FROM business.account ORDER BY user_id';
    protected const string RESERVED = 'SELECT reserved_balance FROM business.account ORDER BY user_id';
    protected const string MOVEMENTS = 'SELECT amount FROM business.posting ORDER BY amount';
    protected const string TOTAL_OPERATIONS = 'SELECT COUNT(*) FROM business.operation';
    protected const string REJECTIONS = 'SELECT error_key FROM business.operation WHERE error_key IS NOT NULL';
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

    /**
     * @return array<string,array<string,mixed>>
     * @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException
     */
    protected function publishEvents(int $count): array
    {
        $events = [];
        for ($i = 0; $i < $count; ++$i) {
            $event = $this->event();
            $id = $event[self::EVENT_ID];
            self::assertIsString($id);
            self::assertArrayNotHasKey($id, $events);
            $events[$id] = $event;
        }

        return $events;
    }

    protected function money(string $id, int $amount, OperationType $type = OperationType::Credit, string $user = self::ALICE): BalanceOperationDto
    {
        $recipient = $user === self::ALICE ? self::BOB : self::ALICE;

        return new BalanceOperationDto($id, $type, $user, $type === OperationType::Transfer ? $recipient : null, self::EUR, $amount);
    }

    /** @throws AMQPExceptionInterface|InfrastructureException */
    private function purgeCommands(): void
    {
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
