<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use App\Repository\Infrastructure\QueueRepository;
use Doctrine\DBAL\Exception;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Wire\AMQPTable;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

final class OutboxDeliveryTest extends WorkerTestCase
{
    private const string BACKDATE_RETRY = "UPDATE messaging.outbox SET created_at = NOW() - INTERVAL '1 day'";
    private const string OLDEST_SECONDS = 'oldest_seconds';
    private const string UNLOCK_EVENT = "UPDATE messaging.outbox SET delivered_at = NOW() - INTERVAL '2 minutes', available_at = NOW() - INTERVAL '1 second'";
    private const string OUTBOX_SERVICE = 'messenger.transport.outbox';
    private const array ONE_SLOT = ['x-max-length' => 1, 'x-overflow' => 'reject-publish'];

    /** @throws Exception|InfrastructureException */
    public function testOutboxWriteFailureRollsBackOperationAndBalance(): void
    {
        $this->failCreditDuringOutboxWrite();
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_FAILED));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_OPERATIONS));
        self::assertSame([], $this->connection->fetchFirstColumn(self::BALANCES));
    }

    /** @throws Exception|InfrastructureException */
    public function testUnavailableBrokerKeepsEventForRetry(): void
    {
        $this->receive($this->money(self::CREDIT, 100));
        $this->worker(1, self::OUTBOX)->mustRun(null, [self::AMQP => self::BAD_DSN]);
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_EVENTS));

        // A retry gets a new row. Its age must still come from the original QueuedAtStamp.
        $this->connection->executeStatement(self::BACKDATE_RETRY);
        $statistics = new QueueRepository($this->connection)->findStatistics();
        self::assertGreaterThanOrEqual(0, $statistics[self::OLDEST_SECONDS]);
        self::assertLessThan(86400, $statistics[self::OLDEST_SECONDS]);
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testUnroutableEventRemainsInOutbox(): void
    {
        $this->receive($this->money(self::CREDIT, 100));
        $this->rabbitConnection->getOrOpenChannel()->queue_unbind(RabbitMqTopology::AUDIT, RabbitMqTopology::EVENTS);
        try {
            $this->worker(1, self::OUTBOX)->mustRun();
            self::assertSame(1, $this->connection->fetchOne(self::TOTAL_EVENTS));
        } finally {
            new RabbitMqTopology($this->rabbitConnection)->setup();
        }
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException */
    public function testFullSubscriberKeepsOldestEventAndOutboxRetriesAfterSpaceIsFreed(): void
    {
        $channel = $this->rabbitConnection->getOrOpenChannel();
        $queue = $channel->queue_declare(exclusive: true, arguments: new AMQPTable(self::ONE_SLOT))[0] ?? null;
        self::assertIsString($queue);
        try {
            $channel->queue_bind($queue, RabbitMqTopology::EVENTS);
            $this->receive($this->money(self::CREDIT, 100));
            $this->worker(1, self::OUTBOX)->mustRun();
            self::assertSame(self::CREDIT, $this->event()[self::EVENT_ID]);

            $this->receive($this->money(self::SECOND, 10));
            $this->worker(1, self::OUTBOX)->mustRun();
            self::assertSame(1, $this->connection->fetchOne(self::TOTAL_EVENTS));
            // Fanout still delivered to the subscriber that had room.
            self::assertSame(self::SECOND, $this->event()[self::EVENT_ID]);
            self::assertSame(self::CREDIT, $this->event($queue)[self::EVENT_ID]);

            $this->worker(1, self::OUTBOX)->mustRun();
            self::assertSame(self::SECOND, $this->event($queue)[self::EVENT_ID]);
            self::assertSame(self::SECOND, $this->event()[self::EVENT_ID]);
            self::assertSame(0, $this->connection->fetchOne(self::TOTAL_EVENTS));
            self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
        } finally {
            $channel->queue_delete($queue);
        }
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException|MessengerException */
    public function testCrashAfterPublicationReplaysSameEventId(): void
    {
        $this->receive($this->money(self::CREDIT, 100));
        $receiver = self::getContainer()->get(self::OUTBOX_SERVICE);
        self::assertInstanceOf(ReceiverInterface::class, $receiver);
        $event = iterator_to_array($receiver->get())[0];
        $this->dispatch($event, self::OUTBOX);
        self::assertSame(self::CREDIT, $this->event()[self::EVENT_ID]);
        // Simulate a publisher crash before deleting the claimed row.
        $this->connection->executeStatement(self::UNLOCK_EVENT);
        $this->worker(1, self::OUTBOX)->mustRun();
        self::assertSame(self::CREDIT, $this->event()[self::EVENT_ID]);
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
    }
}
