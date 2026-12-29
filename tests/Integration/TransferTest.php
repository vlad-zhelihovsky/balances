<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;

final class TransferTest extends WorkerTestCase
{
    private const string AMOUNT = 'amountMinor';
    private const string POSTING_IDS = 'SELECT id FROM business.posting ORDER BY id';
    private const string LAST_INT_ID = 'ALTER TABLE business.posting ALTER COLUMN id RESTART WITH 2147483647';

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testOppositeTransfersPreserveTotalBalance(): void
    {
        $this->receive($this->money(self::CREDIT, 70), $this->money(self::SECOND, 50, user: self::BOB));
        $this->race($this->money(self::THIRD, 15, OperationType::Transfer), $this->money(self::DEBIT, 5, OperationType::Transfer, self::BOB));
        self::assertSame([60, 60], $this->connection->fetchFirstColumn(self::BALANCES));
    }

    /** @throws Exception|InfrastructureException */
    public function testPostingIdentityCrossesIntLimitDuringTransfer(): void
    {
        $this->receive($this->money(self::CREDIT, 100));
        $this->connection->executeStatement(self::LAST_INT_ID);
        $this->receive($this->money(self::TRANSFER, 30, OperationType::Transfer));
        self::assertSame([1, 2147483647, 2147483648], $this->connection->fetchFirstColumn(self::POSTING_IDS));
        self::assertSame([70, 30], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([-30, 30, 100], $this->connection->fetchFirstColumn(self::MOVEMENTS));
        self::assertSame(2, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException */
    public function testTransferAtBigintLimitPreservesExactValuesAndRejectsOverflowAtomically(): void
    {
        $initial = $this->money(self::CREDIT, PHP_INT_MAX);
        $transfer = $this->money(self::TRANSFER, PHP_INT_MAX, OperationType::Transfer);
        $this->receive($initial, $transfer, $transfer);
        self::assertSame([0, PHP_INT_MAX], $this->connection->fetchFirstColumn(self::BALANCES));
        $this->receive(
            $this->money(self::SECOND, 1),
            $this->money(self::THIRD, 1, OperationType::Transfer),
        );

        self::assertSame([1, PHP_INT_MAX], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([-PHP_INT_MAX, 1, PHP_INT_MAX, PHP_INT_MAX], $this->connection->fetchFirstColumn(self::MOVEMENTS));
        self::assertSame([ErrorKey::BalanceOverflow->value], $this->connection->fetchFirstColumn(self::REJECTIONS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
        $events = $this->publishEvents(4);
        self::assertSame((string) PHP_INT_MAX, $events[self::TRANSFER][self::AMOUNT]);
        self::assertSame(self::APPLIED, $events[self::TRANSFER][self::RESULT]);
        self::assertSame(self::REJECTED, $events[self::THIRD][self::RESULT]);
        self::assertSame(ErrorKey::BalanceOverflow->value, $events[self::THIRD][self::ERROR]);
    }
}
