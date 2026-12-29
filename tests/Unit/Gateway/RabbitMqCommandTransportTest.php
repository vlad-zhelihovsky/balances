<?php

declare(strict_types=1);

namespace App\Tests\Unit\Gateway;

use App\Dto\Message\BalanceOperationDto;
use App\Dto\Message\MalformedMessageDto;
use App\Entrypoint\Messenger\Handler\MalformedMessageHandler;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\Messenger\Retry\CommandRetryStrategy;
use App\Gateway\Infrastructure\Messenger\Transport\CommandEnvelopeFactory;
use App\Gateway\Infrastructure\Messenger\Transport\RabbitMqCommandTransport;
use App\Gateway\Infrastructure\Messenger\Transport\RabbitMqCommandTransportFactory;
use App\Gateway\Infrastructure\RabbitMq\AmqpConnectionFactory;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqMessagePublisher;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use App\Tests\Unit\MessageServices;
use Exception;
use JsonException;
use LogicException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPChannelClosedException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

final class RabbitMqCommandTransportTest extends TestCase
{
    private const string URL = 'amqp://user:pass@localhost/%2f';
    private const string INVALID = 'broken';
    private const string INVALID_UTF8_BYTE_FOR_JSON_ENCODING = "\xff";
    private const string TRANSPORT_DSN = 'balances://commands';
    private const string BODY = '{"version":1,"operationId":"confirm-booking-593","type":"confirm","holdId":"studio-slot-593"}';
    private const string IS_OPEN = 'is_open';
    private const string CONFIRM_SELECT = 'confirm_select';
    private const string CHANNEL = 'channel';
    private const string OPEN = 'open';
    private const string ACK = 'set_ack_handler';
    private const string PUBLISH = 'basic_publish';
    private const string PUBLISH_METHOD = 'publishAndWaitForConfirmation';
    private const string BIND = 'queue_bind';
    private const string DECLARE = 'queue_declare';
    private const string GET = 'basic_get';
    private const string ACCEPT = 'basic_ack';
    private const string REJECT = 'basic_reject';
    private const string RETRY = 'balance-retry';

    private AMQPChannel&MockObject $channel;
    private RabbitMqConnection $receiver;
    private RabbitMqCommandTransport $transport;

    protected function setUp(): void
    {
        $this->channel = $this->createMock(AMQPChannel::class);
        $this->channel->method(self::IS_OPEN)->willReturn(true);
        $connection = $this->createStub(AMQPStreamConnection::class);
        $connection->method(self::CHANNEL)->willReturn($this->channel);
        $factory = $this->createStub(AmqpConnectionFactory::class);
        $factory->method(self::OPEN)->willReturn($connection);
        $this->receiver = new RabbitMqConnection(self::URL, $factory);
        $publisher = new RabbitMqMessagePublisher(new RabbitMqConnection(self::URL, $factory));
        $this->transport = $this->createTransport($publisher);
    }

    private function createTransport(MessagePublisherInterface $publisher): RabbitMqCommandTransport
    {
        $codec = MessageServices::codec();

        return new RabbitMqCommandTransport(
            $this->receiver,
            $publisher,
            $codec,
            new CommandEnvelopeFactory($codec, new CommandRetryStrategy()),
        );
    }

    /** @throws AMQPExceptionInterface|Exception */
    public function testRabbitMqCommandTransportFactoryUsesConfiguredTopology(): void
    {
        self::assertFalse(new AmqpConnectionFactory()->open(self::URL)->isConnected());
        $this->channel->expects($this->once())->method(self::BIND)->with(RabbitMqTopology::AUDIT, RabbitMqTopology::EVENTS);
        new RabbitMqTopology($this->receiver)->setup();
        $factory = new RabbitMqCommandTransportFactory($this->transport);
        self::assertTrue($factory->supports(self::TRANSPORT_DSN, []));
        self::assertSame($this->transport, $factory->createTransport(self::TRANSPORT_DSN, [], new PhpSerializer()));
    }

    public function testReadTimeoutIsReportedAsTransportFailure(): void
    {
        $timeout = new AMQPTimeoutException();
        $this->channel->expects($this->once())->method(self::GET)->willThrowException($timeout);
        try {
            $this->transport->get();
            self::fail();
        } catch (TransportException $exception) {
            self::assertSame(ErrorKey::BrokerUnavailable->value, $exception->getMessage());
            self::assertSame($timeout, $exception->getPrevious());
        }
    }

    public function testConnectionFailureIsNotTreatedAsAnEmptyQueue(): void
    {
        $failure = new AMQPChannelClosedException();
        $this->channel->expects($this->once())->method(self::CONFIRM_SELECT)->willThrowException($failure);
        $this->channel->expects($this->never())->method(self::GET);
        try {
            $this->transport->get();
            self::fail();
        } catch (TransportException $exception) {
            self::assertSame(ErrorKey::BrokerUnavailable->value, $exception->getMessage());
            $previous = $exception->getPrevious();
            self::assertInstanceOf(InfrastructureException::class, $previous);
            self::assertSame($failure, $previous->getPrevious());
        }
    }

    /** @throws InfrastructureException */
    public function testFailedSendPreservesThePublicationFailure(): void
    {
        $failure = new AMQPChannelClosedException();
        $this->channel->expects($this->once())->method(self::PUBLISH)->willThrowException($failure);
        $command = MessageServices::codec()->decodeCommand(self::BODY);
        try {
            $this->transport->send(new Envelope($command));
            self::fail();
        } catch (TransportException $exception) {
            self::assertSame(ErrorKey::PublishFailed->value, $exception->getMessage());
            $previous = $exception->getPrevious();
            self::assertInstanceOf(InfrastructureException::class, $previous);
            self::assertSame($failure, $previous->getPrevious());
        }
    }

    /** @throws TransportException */
    public function testEncodingFailureDoesNotReachTheBroker(): void
    {
        $this->channel->expects($this->never())->method(self::PUBLISH);
        $command = new BalanceOperationDto(self::INVALID_UTF8_BYTE_FOR_JSON_ENCODING, OperationType::Credit);
        try {
            $this->transport->send(new Envelope($command));
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::MessageEncodingFailed, $exception->error);
            self::assertInstanceOf(JsonException::class, $exception->getPrevious());
            self::assertSame(JSON_ERROR_UTF8, $exception->getPrevious()->getCode());
        }
    }

    /** @throws TransportException */
    private function receiveCommand(): Envelope
    {
        $delivery = new AMQPMessage(self::BODY);
        $delivery->setChannel($this->channel);
        $delivery->setDeliveryTag(42);
        $this->channel->expects($this->once())->method(self::GET)->willReturn($delivery);

        return iterator_to_array($this->transport->get())[0];
    }

    /** @return iterable<array{self::ACCEPT|self::REJECT}> */
    public static function deliveryResponses(): iterable
    {
        yield [self::ACCEPT];
        yield [self::REJECT];
    }

    /**
     * @param self::ACCEPT|self::REJECT $method
     * @throws InfrastructureException|TransportException
     */
    #[DataProvider('deliveryResponses')]
    public function testClosedChannelDuringDeliveryResponsePreservesCause(string $method): void
    {
        $envelope = $this->receiveCommand();
        $failure = new AMQPChannelClosedException();
        $this->channel->expects($this->once())->method($method)->willThrowException($failure);

        try {
            if ($method === self::ACCEPT) {
                $this->transport->ack($envelope);
            } else {
                $this->transport->reject($envelope);
            }
            self::fail();
        } catch (TransportException $exception) {
            self::assertSame(ErrorKey::BrokerUnavailable->value, $exception->getMessage());
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    /** @throws InfrastructureException|LogicException|TransportException */
    public function testDoubleAcknowledgementRemainsALogicError(): void
    {
        $envelope = $this->receiveCommand();
        $this->channel->expects($this->once())->method(self::ACCEPT);
        $this->transport->ack($envelope);

        $this->expectException(LogicException::class);
        $this->transport->ack($envelope);
    }

    /** @throws InfrastructureException|TransportException */
    public function testDeliveryAcknowledgesOnlyWhenRequestedAndRetriesWithJson(): void
    {
        $delivery = new AMQPMessage(self::BODY, [RabbitMqMessagePublisher::HEADERS => new AMQPTable([self::RETRY => 2])]);
        $delivery->setChannel($this->channel);
        $delivery->setDeliveryTag(42);
        $this->channel->expects($this->exactly(2))->method(self::GET)->willReturn($delivery, null);
        $this->channel->expects($this->once())->method(self::ACCEPT)->with(42, false);
        $this->channel->expects($this->once())->method(self::ACK)->willReturnCallback(static fn (callable $ack) => $ack());
        $this->channel->expects($this->once())->method(self::PUBLISH)->with(
            self::callback(static fn (AMQPMessage $message): bool => $message->getBody() === self::BODY),
            RabbitMqTopology::DEFAULT_EXCHANGE,
            RabbitMqTopology::COMMANDS,
            true,
        );
        $envelope = iterator_to_array($this->transport->get())[0];
        self::assertInstanceOf(BalanceOperationDto::class, $envelope->getMessage());
        self::assertSame(2, RedeliveryStamp::getRetryCountFromEnvelope($envelope));
        $this->transport->send($envelope->with(new DelayStamp(0)));
        $this->transport->ack($envelope);
        self::assertSame([], $this->transport->get());
    }

    /** @throws InfrastructureException|TransportException */
    public function testRetryUsesSeparatePublisherBeforeRejectingOriginalDelivery(): void
    {
        $delivery = new AMQPMessage(self::BODY);
        $delivery->setChannel($this->channel);
        $delivery->setDeliveryTag(9);
        $this->channel->expects($this->once())->method(self::GET)->willReturn($delivery);
        $this->channel->expects($this->never())->method(self::PUBLISH);
        $this->channel->expects($this->once())->method(self::REJECT)->with(9, false);
        $publisher = $this->createMock(MessagePublisherInterface::class);
        $publisher->expects($this->once())->method(self::PUBLISH_METHOD)
            ->with(self::BODY, RabbitMqTopology::DEFAULT_EXCHANGE, RabbitMqTopology::COMMANDS, [self::RETRY => 1]);

        $transport = $this->createTransport($publisher);
        $received = iterator_to_array($transport->get())[0];
        $transport->send($received->with(new RedeliveryStamp(1)));
        $transport->reject($received);
    }

    /** @throws InfrastructureException|TransportException */
    public function testMalformedBodyIsRetainedForDiagnosisAndRejectedWithoutRetry(): void
    {
        $delivery = new AMQPMessage(self::INVALID);
        $delivery->setChannel($this->channel);
        $delivery->setDeliveryTag(7);
        $this->channel->expects($this->once())->method(self::GET)->willReturn($delivery);
        $this->channel->expects($this->once())->method(self::REJECT)->with(7, false);
        $envelope = iterator_to_array($this->transport->get())[0];
        $message = $envelope->getMessage();
        self::assertInstanceOf(MalformedMessageDto::class, $message);
        self::assertSame(self::INVALID, $message->body());
        $this->transport->reject($envelope);
        $this->expectException(UnrecoverableMessageHandlingException::class);
        $handler = new MalformedMessageHandler();
        $handler($message);
    }

    /** @throws InfrastructureException|TransportException */
    public function testInvalidEnvelopeCannotBeRepublishedOrAcknowledged(): void
    {
        $this->channel->expects($this->never())->method(self::PUBLISH);
        $envelope = new Envelope(MalformedMessageDto::fromBody(self::INVALID));
        try {
            $this->transport->send($envelope);
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::InvalidMessage, $exception->error);
        }
        $this->expectException(InfrastructureException::class);
        $this->transport->ack($envelope);
    }

    /** @throws InfrastructureException */
    public function testPassiveQueueInspection(): void
    {
        $this->channel->expects($this->exactly(2))->method(self::DECLARE)->willReturn([RabbitMqTopology::COMMANDS, 15], null);
        self::assertSame(15, $this->transport->getMessageCount());
        $this->expectException(InfrastructureException::class);
        $this->transport->getMessageCount();
    }

    /** @throws InfrastructureException */
    public function testMissingQueueIsReportedAsInfrastructureFailure(): void
    {
        $this->channel->expects($this->once())->method(self::DECLARE)->willThrowException(new RuntimeException());
        $this->expectException(InfrastructureException::class);
        $this->transport->getMessageCount();
    }
}
