<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Entrypoint\Messenger\EventListener\FailedConsumerGuardListener;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;

final class FailedConsumerGuardTest extends TestCase
{
    private const string COMMANDS = 'commands';
    private const string FAILED = 'failed';

    /** @throws InfrastructureException */
    public function testAllowsCommandWorker(): void
    {
        $worker = new Worker([self::COMMANDS => $this->createStub(ReceiverInterface::class)], $this->createStub(MessageBusInterface::class));
        new FailedConsumerGuardListener()->onWorkerStarted(new WorkerStartedEvent($worker));
        self::assertSame([self::COMMANDS], $worker->getMetadata()->getTransportNames());
    }

    /** @throws InfrastructureException */
    public function testBlocksMixedWorkerBeforeReadingFailed(): void
    {
        $receiver = $this->createStub(ReceiverInterface::class);
        $worker = new Worker([self::COMMANDS => $receiver, self::FAILED => $receiver], $this->createStub(MessageBusInterface::class));
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage(ErrorKey::FailedConsumerForbidden->value);
        new FailedConsumerGuardListener()->onWorkerStarted(new WorkerStartedEvent($worker));
    }
}
