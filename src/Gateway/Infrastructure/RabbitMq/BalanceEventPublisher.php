<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\RabbitMq;

use App\Dto\Message\BalanceEventDto;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\EventPublisherInterface;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;

use Psr\Log\LoggerInterface;

final readonly class BalanceEventPublisher implements EventPublisherInterface
{
    private const string PUBLISHED = 'Balance event published';

    public function __construct(
        private LoggerInterface $logger,
        private MessagePublisherInterface $messagePublisher,
        private BalanceMessageCodec $balanceMessageCodec,
    ) {
    }

    /** @throws InfrastructureException */
    public function publishOperationResult(BalanceEventDto $event): void
    {
        $body = $this->balanceMessageCodec->encodeEvent($event);
        $this->messagePublisher->publishAndWaitForConfirmation(
            $body,
            RabbitMqTopology::EVENTS,
            RabbitMqTopology::FANOUT_KEY,
        );
        $this->logger->info(self::PUBLISHED, [
            'eventId' => $event->eventId,
            'operationId' => $event->command->operationId,
            'errorKey' => $event->error?->value,
        ]);
    }
}
