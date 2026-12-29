<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use function array_filter;

final class ConcurrentBalanceTest extends WorkerTestCase
{
    private const string TRANSFER_PREFIX = 'transfer-';

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testConcurrentCreditsCreateOneAccount(): void
    {
        $this->race($this->money(self::SECOND, 7, user: self::BOB), $this->money(self::THIRD, 13, user: self::BOB));
        self::assertSame([20], $this->connection->fetchFirstColumn(self::BALANCES));
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException */
    public function testDoubleSpendAndRejectedReplayAfterTopUp(): void
    {
        $this->receive($this->money(self::CREDIT, 100));
        $first = $this->money(self::DEBIT, 80, OperationType::Debit);
        $second = $this->money(self::SECOND, 80, OperationType::Debit);
        $this->race($first, $second);
        self::assertSame([20], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([ErrorKey::InsufficientFunds->value], $this->connection->fetchFirstColumn(self::REJECTIONS));
        $this->receive($this->money(self::THIRD, 100), $first, $second);
        self::assertSame([120], $this->connection->fetchFirstColumn(self::BALANCES));
        $events = $this->publishEvents(4);
        $rejected = array_values(array_filter($events, static fn (array $event): bool => $event[self::RESULT] === self::REJECTED));
        self::assertCount(1, $rejected);
        self::assertSame([ErrorKey::InsufficientFunds->value], array_column($rejected, self::ERROR));
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testTenWorkersProcessRepeatedDebitsAndOppositeTransfers(): void
    {
        $this->receive($this->money(self::CREDIT, 100), $this->money(self::SECOND, 1000, user: self::BOB));
        $duplicate = $this->money(self::DEBIT, 10, OperationType::Debit);
        for ($i = 0; $i < 100; ++$i) {
            $this->send($duplicate);
        }
        $this->runWorkers(10, 10);
        self::assertSame([90, 1000], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame(3, $this->connection->fetchOne(self::TOTAL_EVENTS));

        for ($i = 0; $i < 1000; ++$i) {
            $owner = $i % 2 === 0 ? self::ALICE : self::BOB;
            $this->send($this->money(self::TRANSFER_PREFIX . $i, 1, OperationType::Transfer, $owner));
        }
        $this->runWorkers(10, 100);
        self::assertSame([90, 1000], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertCount(2003, $this->connection->fetchFirstColumn(self::MOVEMENTS));
        self::assertSame(1003, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame([], $this->connection->fetchFirstColumn(self::REJECTIONS));
    }
}
