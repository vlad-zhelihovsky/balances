<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Entrypoint\Command\Example\DemoActivity;
use App\Entrypoint\Command\Example\DemoCommand;
use App\Entrypoint\Command\Example\DemoResultVerifier;
use App\Entrypoint\Command\Example\DemoScenario;
use App\Entrypoint\Command\Example\ExampleScenarioLoader;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\RabbitMq\AmqpConnectionFactory;
use App\Gateway\Infrastructure\RabbitMq\DemoEventProbe;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use App\Repository\Infrastructure\DemoResultRepository;
use App\Tests\Unit\MessageServices;
use Doctrine\DBAL\Connection;
use Monolog\Handler\StreamHandler;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class DemoCommandTest extends TestCase
{
    private const string MISSING_LOG = '/nonexistent/demo.log';
    private const string QUEUE = 'amq.gen-demo';
    private const string DECLARE = 'queue_declare';
    private const string GET = 'basic_get';
    private const string FETCH = 'fetchNumeric';
    private const string FAILED = '[FAIL]';
    private const string SUCCESS = '28/28 checks passed';
    private const string OPERATION = 'credit-demo';

    private AMQPChannel&MockObject $channel;
    private MessagePublisherInterface&MockObject $publisher;
    private DemoEventProbe $probe;
    private BalanceMessageCodec $codec;
    private BalanceOperationDto $credit;
    /** @var array<string, BalanceOperationDto> */
    private array $sent = [];
    /** @var array<string, int> */
    private array $holds = [];

    protected function setUp(): void
    {
        $this->channel = $this->createMock(AMQPChannel::class);
        $connection = $this->createStub(AMQPStreamConnection::class);
        $connection->method('channel')->willReturn($this->channel);
        $factory = $this->createStub(AmqpConnectionFactory::class);
        $factory->method('open')->willReturn($connection);
        $this->publisher = $this->createMock(MessagePublisherInterface::class);
        $this->codec = MessageServices::codec();
        $this->probe = new DemoEventProbe(new RabbitMqConnection('amqp://test', $factory), $this->publisher, $this->codec);
        $this->credit = new BalanceOperationDto(self::OPERATION, OperationType::Credit, 'alice', currency: 'EUR', amountInMinorUnits: 25);
    }

    private function subscribe(): void
    {
        $this->channel->expects($this->once())->method(self::DECLARE)
            ->with('', false, false, true)->willReturn([self::QUEUE, 0, 0]);
        $this->channel->expects($this->once())->method('queue_bind')->with(self::QUEUE, RabbitMqTopology::EVENTS);
        $this->channel->expects($this->once())->method('queue_delete')->with(self::QUEUE);
    }

    public function testDemoChecksResultsAndIgnoresUnrelatedMessages(): void
    {
        $db = $this->createStub(Connection::class);
        $balances = [];
        foreach ([1, 5, 10] as $factor) {
            foreach ([[10050, 0], [50, 0], [70, 0], [30, 0], [100, 30], [70, 0], [100, 0], [25, 0]] as [$total, $reserved]) {
                $balances[] = [$total * $factor, $reserved * $factor];
            }
        }
        $db->method(self::FETCH)->willReturn(...$balances);
        $db->method('fetchAllNumeric')->willReturnCallback(
            function (string $sql, array $params): array {
                self::assertIsString($params[0]);
                $command = $this->sent[$params[0]];
                $amount = $command->amountInMinorUnits ?? 0;
                $applied = 'succeeded';

                return match ($command->type) {
                    OperationType::Credit => [[$applied, null, $amount]],
                    OperationType::Debit => $amount >= 999999
                        ? [['rejected', 'insufficient_funds', null]]
                        : [[$applied, null, -$amount]],
                    OperationType::Transfer => $command->userId === $command->recipientId
                        ? [['rejected', 'self_transfer', null]]
                        : [[$applied, null, -$amount], [$applied, null, $amount]],
                    OperationType::Reserve, OperationType::Cancel => [[$applied, null, null]],
                    OperationType::Confirm => [[$applied, null, -$this->holds[(string) $command->holdId]]],
                };
            },
        );
        $db->method('fetchOne')->willReturn(...array_merge(...array_fill(0, 3, ['active', 'confirmed', 'cancelled'])));

        $tester = $this->demo($db);
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString(self::SUCCESS, $tester->getDisplay());
        self::assertSame(28, substr_count($tester->getDisplay(), '[PASS]'));
    }

    public function testMissingOperationFailsEvenWhenAllEventsArrived(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method(self::FETCH)->willReturn([10050, 0]);
        $db->method('fetchAllNumeric')->willReturn([]);
        $tester = $this->demo($db);
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('got null', $tester->getDisplay());
    }

    public function testUnexpectedBalanceFailsEvenWhenAllEventsArrived(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method(self::FETCH)->willReturn([10080, 0]);
        $tester = $this->demo($db);
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString(self::FAILED, $tester->getDisplay());
        self::assertStringContainsString('expected [10050,0], got [10080,0]', $tester->getDisplay());
    }

    private function demo(Connection $db): CommandTester
    {
        $this->subscribe();
        $queue = [null, new AMQPMessage('invalid'), new AMQPMessage('{"operationId":"other"}')];
        $this->publisher->expects($this->exactly(54))->method('publishAndWaitForConfirmation')
            ->willReturnCallback(function (string $body) use (&$queue): void {
                $command = $this->codec->decodeCommand($body);
                $id = $command->operationId;
                if (isset($this->sent[$id])) {
                    self::assertEquals($this->sent[$id], $command);
                    return;
                }
                $this->sent[$id] = $command;
                if ($command->type === OperationType::Reserve) {
                    self::assertNotNull($command->holdId);
                    self::assertNotNull($command->amountInMinorUnits);
                    $this->holds[$command->holdId] = $command->amountInMinorUnits;
                }
                $error = match (true) {
                    str_contains($id, '-overdraw-') => ErrorKey::InsufficientFunds,
                    str_contains($id, '-self-') => ErrorKey::SelfTransfer,
                    default => null,
                };
                $queue[] = new AMQPMessage($this->codec->encodeEvent(new BalanceEventDto($id, $command, $error)));
            });
        $this->channel->method(self::GET)->with(self::QUEUE, true)->willReturnCallback(
            static function () use (&$queue): ?AMQPMessage {
                return array_shift($queue);
            },
        );

        return new CommandTester(new DemoCommand(new DemoScenario(
            new ExampleScenarioLoader(dirname(__DIR__, 3)),
            $this->codec,
            $this->probe,
            new DemoResultVerifier(new DemoResultRepository($db)),
        ), new DemoActivity(new StreamHandler(self::MISSING_LOG))));
    }

    /** @throws InfrastructureException */
    public function testMissingSubscriptionPreventsPublishing(): void
    {
        $this->channel->expects($this->once())->method(self::DECLARE)->willReturn(null);
        $this->publisher->expects($this->never())->method('publishAndWaitForConfirmation');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot create');
        $this->probe->publishBatchesAndVerifyEvents([[$this->credit]], []);
    }

    /** @throws InfrastructureException */
    public function testTimeoutReportsOutstandingOperationAndDeletesSubscription(): void
    {
        $this->subscribe();
        $this->publisher->expects($this->once())->method('publishAndWaitForConfirmation');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(self::OPERATION);
        $this->probe->publishBatchesAndVerifyEvents([[$this->credit]], [], 0);
    }

    /** @throws InfrastructureException */
    public function testIncorrectEventFails(): void
    {
        $this->subscribe();
        $this->publisher->expects($this->once())->method('publishAndWaitForConfirmation');
        $this->channel->method(self::GET)->willReturn(new AMQPMessage('{"operationId":"credit-demo","amountMinor":"99"}'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Event credit-demo expected');
        $this->probe->publishBatchesAndVerifyEvents([[$this->credit]], []);
    }

    /** @throws InfrastructureException */
    public function testReplayCannotProduceAnotherEvent(): void
    {
        $this->subscribe();
        $event = new AMQPMessage($this->codec->encodeEvent(new BalanceEventDto(self::OPERATION, $this->credit, null)));
        $this->publisher->expects($this->exactly(2))->method('publishAndWaitForConfirmation');
        $this->channel->method(self::GET)->willReturn($event, null, $event);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected second event');
        $this->probe->publishBatchesAndVerifyEvents([[$this->credit], [$this->credit]], []);
    }
}
