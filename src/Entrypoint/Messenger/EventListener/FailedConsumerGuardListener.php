<?php

declare(strict_types=1);

namespace App\Entrypoint\Messenger\EventListener;

use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use function in_array;

final class FailedConsumerGuardListener
{
    private const string FAILED = 'failed';

    /** @throws InfrastructureException */
    #[AsEventListener]
    public function onWorkerStarted(WorkerStartedEvent $event): void
    {
        $transports = $event->getWorker()->getMetadata()->getTransportNames();
        if (in_array(self::FAILED, $transports, true)) {
            throw new InfrastructureException(ErrorKey::FailedConsumerForbidden);
        }
    }
}
