<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Entrypoint\Command\EventsCommand;
use App\Entrypoint\Command\Example\ExampleScenarioLoader;
use App\Entrypoint\Command\Example\RunExamplesCommand;
use App\Entrypoint\Command\SetupCommand;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\RabbitMq\AmqpConnectionFactory;
use App\Gateway\Infrastructure\RabbitMq\DemoEventProbe;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqMessagePublisher;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use App\Tests\Unit\MessageServices;
use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use UnexpectedValueException;

final class ConsoleCommandTest extends TestCase
{
    private const string AMQP_URL = 'amqp://balances:balances_dev@rabbitmq:5672/%2f';
    private const string CHANNEL_METHOD = 'channel';
    private const string OPEN_METHOD = 'open';

    private const string CREDIT_TYPE = '"type":"credit"';
    private const string EVENT_JSON = '{"type":"balance.applied","operationId":"credit"}';
    private const string CONFIRM_SELECT_METHOD = 'confirm_select';
    private const string QUEUE_DECLARE_METHOD = 'queue_declare';
    private const string EXCHANGE_DECLARE_METHOD = 'exchange_declare';
    private const string QUEUE_BIND_METHOD = 'queue_bind';
    private const string BASIC_PUBLISH_METHOD = 'basic_publish';
    private const string ACK_HANDLER_METHOD = 'set_ack_handler';
    private const string WAIT_FOR_ACKS_METHOD = 'wait_for_pending_acks_returns';

    public function testSetupCommandDeclaresRabbitMqTopology(): void
    {
        $channel = $this->channelMock();
        $channel->expects($this->once())->method(self::CONFIRM_SELECT_METHOD);
        $declarations = [];
        $channel->expects($this->exactly(5))->method(self::QUEUE_DECLARE_METHOD)->willReturnCallback(
            static function (string $queue, bool $passive, bool $durable, bool $exclusive, bool $autoDelete) use (&$declarations): array {
                $declarations[] = [$queue, $passive, $durable, $exclusive, $autoDelete];

                return [$queue, 0, 0];
            },
        );
        $channel->expects($this->once())->method(self::EXCHANGE_DECLARE_METHOD)->with(
            RabbitMqTopology::EVENTS,
            AMQPExchangeType::FANOUT,
            false,
            true,
            false,
        );
        $channel->expects($this->once())->method(self::QUEUE_BIND_METHOD)->with(RabbitMqTopology::AUDIT, RabbitMqTopology::EVENTS);

        $tester = new CommandTester(new SetupCommand(new RabbitMqTopology($this->connection($channel))));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame([
            [RabbitMqTopology::COMMANDS, false, true, false, false],
            [RabbitMqTopology::RETRY_QUEUE_PREFIX . 250, false, true, false, false],
            [RabbitMqTopology::RETRY_QUEUE_PREFIX . 500, false, true, false, false],
            [RabbitMqTopology::RETRY_QUEUE_PREFIX . 1000, false, true, false, false],
            [RabbitMqTopology::AUDIT, false, true, false, false],
        ], $declarations);
    }

    private function examples(MessagePublisherInterface $publisher, ?AMQPChannel $subscriber = null): RunExamplesCommand
    {
        $connection = $subscriber === null ? new RabbitMqConnection(self::AMQP_URL) : $this->connection($subscriber);
        $probe = new DemoEventProbe($connection, $publisher, MessageServices::codec());

        return new RunExamplesCommand($publisher, new ExampleScenarioLoader(dirname(__DIR__, 3)), $probe);
    }

    public function testDebitExampleWaitsForFundingBeforePublishingDebit(): void
    {
        $channel = $this->channelMock();
        $channel->method(self::QUEUE_DECLARE_METHOD)->willReturn(['tmp', 0, 0]);
        $publisher = $this->createMock(MessagePublisherInterface::class);
        $event = null;
        $published = [];
        $publisher->expects($this->exactly(2))->method('publishAndWaitForConfirmation')
            ->willReturnCallback(static function (string $body) use (&$published, &$event): void {
                $codec = MessageServices::codec();
                $command = $codec->decodeCommand($body);
                $published[] = $command->type->value;
                if ($command->type->value === 'credit') {
                    $dto = new \App\Dto\Message\BalanceEventDto($command->operationId, $command, null);
                    $event = new AMQPMessage($codec->encodeEvent($dto));
                }
            });
        $channel->expects($this->exactly(2))->method('basic_get')
            ->willReturnCallback(static function () use (&$event, &$published): ?AMQPMessage {
                self::assertSame(['credit'], $published);
                $result = $event;
                $event = null;

                return $result;
            });
        $tester = new CommandTester($this->examples($publisher, $channel));
        self::assertSame(Command::SUCCESS, $tester->execute(['--scenario' => 'debit']));
        self::assertSame(['credit', 'debit'], $published);
    }

    public function testExamplesCommandPublishesCredit(): void
    {
        $channel = $this->publisherChannel();
        $channel->expects($this->once())->method(self::BASIC_PUBLISH_METHOD)->with(
            self::callback(static fn (AMQPMessage $message): bool => str_contains($message->getBody(), self::CREDIT_TYPE)),
            RabbitMqTopology::DEFAULT_EXCHANGE,
            RabbitMqTopology::COMMANDS,
            true,
        );

        $tester = new CommandTester($this->examples(new RabbitMqMessagePublisher($this->connection($channel))));

        self::assertSame(Command::SUCCESS, $tester->execute(['--scenario' => 'credit']));
    }

    public function testExamplesCommandPropagatesTransportFailure(): void
    {
        $channel = $this->publisherChannel();
        $channel->expects($this->once())->method(self::BASIC_PUBLISH_METHOD)->willThrowException(new RuntimeException());
        $tester = new CommandTester($this->examples(new RabbitMqMessagePublisher($this->connection($channel))));

        try {
            $tester->execute(['--scenario' => 'credit']);
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::PublishFailed, $exception->error);
        }
    }

    private function connection(AMQPChannel $channel): RabbitMqConnection
    {
        $connection = $this->createMock(AMQPStreamConnection::class);
        $connection->expects($this->once())->method(self::CHANNEL_METHOD)->willReturn($channel);
        $factory = $this->createMock(AmqpConnectionFactory::class);
        $factory->expects($this->once())->method(self::OPEN_METHOD)->with(self::AMQP_URL)->willReturn($connection);

        return new RabbitMqConnection(self::AMQP_URL, $factory);
    }

    /** @return AMQPChannel&MockObject */
    private function publisherChannel(): AMQPChannel&MockObject
    {
        $channel = $this->channelMock();
        $ackHandler = null;
        $channel->method(self::ACK_HANDLER_METHOD)->willReturnCallback(static function (callable $handler) use (&$ackHandler): void {
            $ackHandler = $handler;
        });
        $channel->method(self::WAIT_FOR_ACKS_METHOD)->willReturnCallback(static function () use (&$ackHandler): void {
            self::assertIsCallable($ackHandler);
            $ackHandler();
        });

        return $channel;
    }

    /** @return AMQPChannel&MockObject */
    private function channelMock(): AMQPChannel&MockObject
    {
        return $this->createMock(AMQPChannel::class);
    }

    public function testAuditEventsAreReturnedToQueue(): void
    {
        $channel = $this->channelMock();
        $event = $this->createMock(AMQPMessage::class);
        $event->expects($this->once())->method('getBody')->willReturn(self::EVENT_JSON);
        $event->expects($this->once())->method('reject')->with(true);
        $channel->expects($this->exactly(2))->method('basic_get')->with(RabbitMqTopology::AUDIT)->willReturn($event, null);
        $tester = new CommandTester(new EventsCommand($this->connection($channel)));
        self::assertSame(0, $tester->execute([]));
        self::assertSame(self::EVENT_JSON, trim($tester->getDisplay()));
    }

    public function testUnknownScenarioListsAvailableOptions(): void
    {
        $tester = new CommandTester($this->examples($this->createStub(MessagePublisherInterface::class)));
        self::assertSame(Command::INVALID, $tester->execute(['--scenario'=>'unknown']));
        self::assertStringContainsString('credit', $tester->getDisplay());
    }

    public function testBoundaryExamplesUseExactByteLengths(): void
    {
        $sizes = [];
        $messagePublisher = $this->createMock(MessagePublisherInterface::class);
        $messagePublisher->expects($this->exactly(4))->method('publishAndWaitForConfirmation')->willReturnCallback(static function (string $body) use (&$sizes): void {
            $sizes[] = strlen($body);
        });
        $tester = new CommandTester($this->examples($messagePublisher));
        self::assertSame(0, $tester->execute(['--scenario'=>'boundary']));
        self::assertSame([16384,16385], array_slice($sizes, 2));
    }

    /** @throws InfrastructureException|JsonException|RandomException|UnexpectedValueException */
    public function testExamplesUseIndependentIdsAndKeepReferencesInsideEachScenario(): void
    {
        $loader = new ExampleScenarioLoader(dirname(__DIR__, 3));
        $examples = $loader->load();
        $ids = array_column($examples, ExampleScenarioLoader::ID);
        self::assertCount(count($examples), array_unique($ids));
        self::assertSame([], array_intersect($ids, array_column($loader->load(), ExampleScenarioLoader::ID)));

        $codec = MessageServices::codec();
        $credit = $codec->decodeCommand($examples['credit']['messages'][0]);
        [$fund, $transfer] = array_map($codec->decodeCommand(...), $examples['transfer']['messages']);
        self::assertNotSame($credit->userId, $transfer->recipientId);
        self::assertSame($fund->userId, $transfer->userId);
        self::assertSame($examples['duplicate']['messages'][0], $examples['duplicate']['messages'][1]);
        [, $reserve, $confirm] = array_map($codec->decodeCommand(...), $examples['confirm']['messages']);
        self::assertSame($reserve->holdId, $confirm->holdId);
    }

    /** @throws JsonException|UnexpectedValueException */
    public function testLoaderRejectsMissingScenarioFile(): void
    {
        $this->expectException(UnexpectedValueException::class);
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            new ExampleScenarioLoader(__DIR__)->load();
        } finally {
            restore_error_handler();
        }
    }

    /** @throws JsonException|RandomException */
    public function testLoaderRejectsInvalidScenarioShapes(): void
    {
        $root = sys_get_temp_dir() . '/' . bin2hex(random_bytes(12));
        $directory = $root . '/examples';
        $file = $directory . '/scenarios.json';
        mkdir($directory, 0700, true);
        try {
            foreach (['null', '{"credit":{}}', '{"credit":{"expected":"ok","messages":[1]}}'] as $json) {
                file_put_contents($file, $json);
                try {
                    new ExampleScenarioLoader($root)->load();
                    self::fail();
                } catch (UnexpectedValueException $error) {
                    self::assertSame('Invalid example scenario file.', $error->getMessage());
                }
            }
        } finally {
            unlink($file);
            rmdir($directory);
            rmdir($root);
        }
    }
}
