<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transaction;

use App\Dto\Message\MalformedMessageDto;
use App\Entrypoint\Messenger\EventListener\MessageFailedListener;
use App\Enum\MessageValidationError;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class MessageFailedListenerTest extends TestCase
{
    public function testFailureLogIncludesContextForEachMessageType(): void
    {
        $event = BalanceEventFixture::credit();
        $business = new BusinessException(ErrorKey::InsufficientFunds);
        $failure = new InfrastructureException(ErrorKey::PublishFailed);
        $malformed = MalformedMessageDto::fromBody('bad', MessageValidationError::MissingField, 'currency');
        $cases = [
            [$event->command, $business, ErrorKey::InsufficientFunds, $event->command->operationId, null],
            [$event, $failure, ErrorKey::PublishFailed, $event->command->operationId, $event->eventId],
            [$event, new RuntimeException(previous: $failure), ErrorKey::PublishFailed, $event->command->operationId, $event->eventId],
            [$malformed, $failure, ErrorKey::InvalidMessage, null, null],
            [$event->command, new RuntimeException(), ErrorKey::InternalError, $event->command->operationId, null],
        ];
        foreach ($cases as [$message, $cause, $key, $operationId, $eventId]) {
            $envelope = new Envelope($message, [new RedeliveryStamp(2)]);
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())->method('error')->with('Message processing failed', [
                'operationId'=>$operationId, 'eventId'=>$eventId, 'errorKey'=>$key->value, 'retryCount'=>2,
                'reason'=>$message === $malformed ? $malformed->reason?->value : null,
                'field'=>$message === $malformed ? $malformed->field : null,
                'exception'=>$cause,
            ]);
            $wrapped = new HandlerFailedException($envelope, [$cause]);
            new MessageFailedListener($logger)->onFailure(
                new WorkerMessageFailedEvent($envelope, 'commands', $wrapped)
            );
        }
    }
}
