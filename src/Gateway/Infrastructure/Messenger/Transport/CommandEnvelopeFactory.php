<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Transport;

use App\Dto\Message\MalformedMessageDto;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\Messenger\Stamp\DeliveryStamp;
use PhpAmqpLib\Message\AMQPMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

final readonly class CommandEnvelopeFactory
{
    public function __construct(
        private BalanceMessageCodec $balanceMessageCodec,
    ) {
    }

    public function createFromDelivery(AMQPMessage $delivery): Envelope
    {
        $stamps = [new DeliveryStamp($delivery)];
        try {
            $command = $this->balanceMessageCodec->decodeCommand($delivery->getBody());
        } catch (InfrastructureException $exception) {
            return new Envelope(MalformedMessageDto::fromBody($delivery->getBody(), $exception->reason, $exception->field), $stamps);
        }

        $stamps[] = new TransportMessageIdStamp($command->operationId);

        return new Envelope($command, $stamps);
    }
}
