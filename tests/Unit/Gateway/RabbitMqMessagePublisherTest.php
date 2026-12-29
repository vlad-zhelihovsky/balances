<?php

declare(strict_types=1);

namespace App\Tests\Unit\Gateway;

use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\RabbitMq\AmqpConnectionFactory;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqMessagePublisher;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RabbitMqMessagePublisherTest extends TestCase
{
    private const string URL = 'amqp://user:pass@localhost/%2f';
    private const string INVALID = 'broken';
    private const string BODY = '{"version":1,"operationId":"confirm-booking-593","type":"confirm","holdId":"studio-slot-593"}';
    private const string IS_OPEN = 'is_open';
    private const string CHANNEL = 'channel';
    private const string OPEN = 'open';
    private const string ACK = 'set_ack_handler';
    private const string NACK = 'set_nack_handler';
    private const string RETURNED = 'set_return_listener';
    private const string PUBLISH = 'basic_publish';

    private AMQPChannel&MockObject $channel;
    private RabbitMqMessagePublisher $messagePublisher;

    protected function setUp(): void
    {
        $this->channel = $this->createMock(AMQPChannel::class);
        $this->channel->method(self::IS_OPEN)->willReturn(true);
        $connection = $this->createStub(AMQPStreamConnection::class);
        $connection->method(self::CHANNEL)->willReturn($this->channel);
        $factory = $this->createStub(AmqpConnectionFactory::class);
        $factory->method(self::OPEN)->willReturn($connection);
        $this->messagePublisher = new RabbitMqMessagePublisher(new RabbitMqConnection(self::URL, $factory));
    }

    /** @throws InfrastructureException */
    public function testInvalidConnectionDoesNotLeakCredentials(): void
    {
        $this->channel->expects($this->never())->method(self::PUBLISH);
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage(ErrorKey::PublishFailed->value);
        new RabbitMqMessagePublisher(new RabbitMqConnection(self::INVALID))->publishAndWaitForConfirmation(self::BODY, RabbitMqTopology::EVENTS, RabbitMqTopology::FANOUT_KEY);
    }

    /** @return iterable<array{string}> */
    public static function failedConfirmations(): iterable
    {
        yield [self::NACK];
        yield [self::RETURNED];
    }

    /**
     * @param self::NACK|self::RETURNED $failure
     * @throws InfrastructureException
     */
    #[DataProvider('failedConfirmations')]
    public function testNackOrReturnedMessageFailsPublication(string $failure): void
    {
        $this->channel->expects($this->once())->method(self::ACK)->willReturnCallback(static fn (callable $ack) => $ack());
        $this->channel->expects($this->once())->method($failure)->willReturnCallback(static fn (callable $failure) => $failure());
        $this->expectException(InfrastructureException::class);
        $this->messagePublisher->publishAndWaitForConfirmation(self::BODY, RabbitMqTopology::EVENTS, RabbitMqTopology::FANOUT_KEY);
    }
}
