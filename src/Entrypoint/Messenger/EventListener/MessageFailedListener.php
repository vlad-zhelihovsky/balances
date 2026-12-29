<?php

declare(strict_types=1);

namespace App\Entrypoint\Messenger\EventListener;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Dto\Message\MalformedMessageDto;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final readonly class MessageFailedListener
{
    private const string MESSAGE = 'Message processing failed';

    public function __construct(private LoggerInterface $logger)
    {
    }

    #[AsEventListener(priority: -10)]
    public function onFailure(WorkerMessageFailedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $message = $envelope->getMessage();
        $exception = $event->getThrowable();
        if ($exception instanceof HandlerFailedException) {
            $exception = $exception->getPrevious() ?? $exception;
        }
        $previous = $exception->getPrevious();
        $key = match (true) {
            $message instanceof MalformedMessageDto => ErrorKey::InvalidMessage,
            $exception instanceof BusinessException => $exception->error,
            $exception instanceof InfrastructureException => $exception->error,
            $previous instanceof InfrastructureException => $previous->error,
            default => ErrorKey::InternalError,
        };
        $command = $message instanceof BalanceEventDto ? $message->command : $message;
        $this->logger->error(self::MESSAGE, [
            'operationId' => $command instanceof BalanceOperationDto ? $command->operationId : null,
            'eventId' => $message instanceof BalanceEventDto ? $message->eventId : null,
            'errorKey' => $key->value,
            'retryCount' => RedeliveryStamp::getRetryCountFromEnvelope($envelope),
            'reason' => $message instanceof MalformedMessageDto ? $message->reason?->value : null,
            'field' => $message instanceof MalformedMessageDto ? $message->field : null,
            'exception' => $exception,
        ]);
    }
}
