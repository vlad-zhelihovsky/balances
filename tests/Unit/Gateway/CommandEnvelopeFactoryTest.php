<?php

declare(strict_types=1);

namespace App\Tests\Unit\Gateway;

use App\Dto\Message\MalformedMessageDto;
use App\Gateway\Infrastructure\Messenger\Retry\CommandRetryStrategy;
use App\Gateway\Infrastructure\Messenger\Stamp\DeliveryStamp;
use App\Gateway\Infrastructure\Messenger\Transport\CommandEnvelopeFactory;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqMessagePublisher;
use App\Tests\Unit\MessageServices;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

final class CommandEnvelopeFactoryTest extends TestCase
{
    private const string INVALID = 'broken';
    private const string BODY = '{"version":1,"operationId":"confirm-booking-593","type":"confirm","holdId":"studio-slot-593"}';
    private const string RETRY = 'balance-retry';
    private const string OPERATION_ID = 'confirm-booking-593';

    public function testFinalAttemptKeepsTheDeliveryAndDisablesAnotherRetry(): void
    {
        $attempt = count(CommandRetryStrategy::DELAYS_MS);
        $delivery = new AMQPMessage(self::BODY, [
            RabbitMqMessagePublisher::HEADERS => new AMQPTable([self::RETRY => $attempt]),
        ]);
        $factory = new CommandEnvelopeFactory(MessageServices::codec(), new CommandRetryStrategy());
        $envelope = $factory->createFromDelivery($delivery);

        self::assertSame($delivery, $envelope->last(DeliveryStamp::class)?->delivery);
        self::assertSame($attempt, RedeliveryStamp::getRetryCountFromEnvelope($envelope));
        self::assertSame([false], $envelope->last(HandlerArgumentsStamp::class)?->getAdditionalArguments());
        self::assertSame(self::OPERATION_ID, $envelope->last(TransportMessageIdStamp::class)?->getId());
    }

    public function testMalformedDeliveryRetainsBodyWithoutHandlerArguments(): void
    {
        $delivery = new AMQPMessage(self::INVALID);
        $factory = new CommandEnvelopeFactory(MessageServices::codec(), new CommandRetryStrategy());
        $envelope = $factory->createFromDelivery($delivery);

        $message = $envelope->getMessage();
        self::assertInstanceOf(MalformedMessageDto::class, $message);
        self::assertSame(self::INVALID, $message->body());
        self::assertSame($delivery, $envelope->last(DeliveryStamp::class)?->delivery);
        self::assertNull($envelope->last(HandlerArgumentsStamp::class));
    }
}
