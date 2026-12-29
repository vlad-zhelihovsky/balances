<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Outbox;

use App\Dto\Message\BalanceEventDto;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\OutboxWriterInterface;
use App\Gateway\Infrastructure\Messenger\Stamp\QueuedAtStamp;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Throwable;
use function time;

final readonly class DatabaseOutboxWriter implements OutboxWriterInterface
{
    public function __construct(
        #[Autowire(service: 'messenger.transport.outbox')]
        private SenderInterface $sender,
    ) {
    }

    /** @throws InfrastructureException */
    public function saveEventForPublication(BalanceEventDto $event): void
    {
        try {
            $this->sender->send(new Envelope($event, [new QueuedAtStamp(time())]));
        } catch (Throwable $exception) {
            throw new InfrastructureException(ErrorKey::OutboxFailed, $exception);
        }
    }
}
