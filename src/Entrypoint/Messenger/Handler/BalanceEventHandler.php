<?php

declare(strict_types=1);

namespace App\Entrypoint\Messenger\Handler;

use App\Dto\Message\BalanceEventDto;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\EventPublisherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(fromTransport: 'outbox')]
final readonly class BalanceEventHandler
{
    public function __construct(private EventPublisherInterface $eventPublisher)
    {
    }

    /** @throws InfrastructureException */
    public function __invoke(BalanceEventDto $event): void
    {
        $this->eventPublisher->publishOperationResult($event);
    }
}
