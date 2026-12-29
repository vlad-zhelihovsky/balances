<?php

declare(strict_types=1);

namespace App\Tests\Unit\Gateway;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\RabbitMq\AmqpConnectionFactory;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqMessagePublisher;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use Exception;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RabbitMqConnectionTest extends TestCase
{
    private const string URL = 'amqp://user:pass@localhost/%2f';
    private const string TLS_URL = 'amqps://user:pass@rabbitmq.example.org/%2Fbalances';
    private const string UNSUPPORTED_URL = 'https://user:pass@rabbitmq.example.org/%2Fbalances';
    private const string BODY = '{"version":1,"operationId":"confirm-booking-593","type":"confirm","holdId":"studio-slot-593"}';
    private const string CLOSE = 'close';
    private const string IS_OPEN = 'is_open';
    private const string HEARTBEAT = 'getHeartbeat';
    private const string LAST_ACTIVITY = 'getLastActivity';
    private const string CONFIRM_SELECT = 'confirm_select';
    private const string CHANNEL = 'channel';
    private const string OPEN = 'open';
    private const string ACK = 'set_ack_handler';
    private const string PUBLISH = 'basic_publish';

    /** @throws Exception */
    public function testAmqpsConnectionIsLazy(): void
    {
        self::assertFalse(new AmqpConnectionFactory()->open(self::TLS_URL)->isConnected());
    }

    /** @throws Exception */
    public function testUnknownSchemeDoesNotFallBackToPlainAmqp(): void
    {
        $this->expectException(InfrastructureException::class);
        new AmqpConnectionFactory()->open(self::UNSUPPORTED_URL);
    }

    public function testBrokenSocketIsDiscardedEvenWhenCloseFails(): void
    {
        $failure = new RuntimeException();
        $connection = $this->createStub(AMQPStreamConnection::class);
        $connection->method(self::CHANNEL)->willThrowException($failure);
        $connection->method(self::CLOSE)->willThrowException(new RuntimeException());
        $factory = $this->createMock(AmqpConnectionFactory::class);
        $factory->expects($this->exactly(2))->method(self::OPEN)->willReturn($connection);
        $rabbitConnection = new RabbitMqConnection(self::URL, $factory);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $rabbitConnection->getOrOpenChannel();
                self::fail();
            } catch (InfrastructureException $exception) {
                self::assertSame($failure, $exception->getPrevious());
            }
        }
    }

    /** @throws InfrastructureException */
    public function testExpiredConnectionIsReplacedBeforePublishing(): void
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method(self::IS_OPEN)->willReturn(true);
        $expired = $this->createMock(AMQPStreamConnection::class);
        $expired->method(self::CHANNEL)->willReturn($channel);
        $expired->method(self::HEARTBEAT)->willReturn(4);
        $expired->method(self::LAST_ACTIVITY)->willReturn(microtime(true) - 12);
        $expired->expects($this->once())->method(self::CLOSE);
        $channel->expects($this->never())->method(self::PUBLISH);

        $replacement = $this->createMock(AMQPChannel::class);
        $replacement->expects($this->once())->method(self::CONFIRM_SELECT);
        $replacement->expects($this->once())->method(self::PUBLISH);
        $replacement->method(self::ACK)->willReturnCallback(static fn (callable $ack) => $ack());
        $active = $this->createStub(AMQPStreamConnection::class);
        $active->method(self::CHANNEL)->willReturn($replacement);
        $factory = $this->createMock(AmqpConnectionFactory::class);
        $factory->expects($this->exactly(2))->method(self::OPEN)->willReturn($expired, $active);

        $rabbitConnection = new RabbitMqConnection(self::URL, $factory);
        self::assertSame($channel, $rabbitConnection->getOrOpenChannel());
        new RabbitMqMessagePublisher($rabbitConnection)->publishAndWaitForConfirmation(self::BODY, RabbitMqTopology::EVENTS, RabbitMqTopology::FANOUT_KEY);
    }
}
