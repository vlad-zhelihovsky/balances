<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Transport;

use App\Dto\Message\MalformedMessageDto;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\Messenger\Retry\CommandRetryStrategy;
use App\Gateway\Infrastructure\Messenger\Stamp\DeliveryStamp;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqMessagePublisher;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use function is_int;

final readonly class CommandEnvelopeFactory
{
    public const string RETRY_HEADER = 'balance-retry';

    public function __construct(
        private BalanceMessageCodec $balanceMessageCodec,
        private CommandRetryStrategy $retryStrategy,
    ) {
    }

    public function createFromDelivery(AMQPMessage $delivery): Envelope
    {
        $stamps = $this->deliveryStamps($delivery);
        try {
            $command = $this->balanceMessageCodec->decodeCommand($delivery->getBody());
        } catch (InfrastructureException $exception) {
            return new Envelope(MalformedMessageDto::fromBody($delivery->getBody(), $exception->reason, $exception->field), $stamps);
        }

        $stamps[] = new TransportMessageIdStamp($command->operationId);
        $envelope = new Envelope($command, $stamps);

        return $envelope->with(new HandlerArgumentsStamp([$this->retryStrategy->isRetryable($envelope)]));
    }

    /** @return list<DeliveryStamp|RedeliveryStamp> */
    private function deliveryStamps(AMQPMessage $delivery): array
    {
        $headers = $delivery->has(RabbitMqMessagePublisher::HEADERS) ? $delivery->get(RabbitMqMessagePublisher::HEADERS) : null;
        $attempt = $headers instanceof AMQPTable ? ($headers->getNativeData()[self::RETRY_HEADER] ?? 0) : 0;
        $stamps = [new DeliveryStamp($delivery)];
        if (is_int($attempt) && $attempt > 0) {
            $stamps[] = new RedeliveryStamp($attempt);
        }

        return $stamps;
    }
}
