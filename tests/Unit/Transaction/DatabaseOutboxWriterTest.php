<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transaction;

use App\Dto\Message\BalanceEventDto;
use App\Entrypoint\Messenger\Handler\BalanceEventHandler;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\Messenger\Outbox\DatabaseOutboxWriter;
use App\Gateway\Infrastructure\Messenger\Stamp\QueuedAtStamp;
use App\Gateway\Infrastructure\RabbitMq\BalanceEventPublisher;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use App\Tests\Unit\MessageServices;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Throwable;

final class DatabaseOutboxWriterTest extends TestCase
{
    private const string SEND = 'send';
    private const string PUBLISH = 'publishAndWaitForConfirmation';

    /** @throws Throwable */
    public function testSavedEventKeepsItsIdThroughStorageAndPublication(): void
    {
        $event = BalanceEventFixture::credit();
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method(self::SEND)
            ->with(self::callback(static fn (Envelope $envelope): bool =>
                $envelope->getMessage() === $event && $envelope->last(QueuedAtStamp::class)?->timestamp > 0))
            ->willReturnArgument(0);
        new DatabaseOutboxWriter($sender)->saveEventForPublication($event);

        $serializer = MessageServices::storage();
        $restored = $serializer->decode($serializer->encode(new Envelope($event)))->getMessage();
        self::assertInstanceOf(BalanceEventDto::class, $restored);
        self::assertEquals($event, $restored);

        $codec = MessageServices::codec();
        $messagePublisher = $this->createMock(MessagePublisherInterface::class);
        $messagePublisher->expects($this->once())->method(self::PUBLISH)
            ->with($codec->encodeEvent($event), RabbitMqTopology::EVENTS, RabbitMqTopology::FANOUT_KEY);

        $handler = new BalanceEventHandler(new BalanceEventPublisher(new NullLogger(), $messagePublisher, $codec));
        $handler($restored);
    }

    public function testStorageFailurePreservesTheOriginalException(): void
    {
        $failure = new RuntimeException();
        $sender = $this->createStub(SenderInterface::class);
        $sender->method(self::SEND)->willThrowException($failure);
        try {
            new DatabaseOutboxWriter($sender)->saveEventForPublication(BalanceEventFixture::credit());
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::OutboxFailed, $exception->error);
            self::assertSame($failure, $exception->getPrevious());
        }
    }
}
