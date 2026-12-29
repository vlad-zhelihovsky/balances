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

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException */
    public function testDebitCannotOverdrawAccount(): void
    {
        $this->receive(
            $this->money(self::CREDIT, 100),
            $this->money(self::DEBIT, 60, OperationType::Debit),
            $this->money(self::THIRD, 41, OperationType::Debit),
        );
        self::assertSame([40], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([-60, 100], $this->connection->fetchFirstColumn(self::MOVEMENTS));
        $events = $this->publishEvents(3);
        self::assertSame(ErrorKey::InsufficientFunds->value, $events[self::THIRD][self::ERROR]);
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
        $events = $this->publishEvents(4);
        self::assertSame((string) PHP_INT_MAX, $events[self::TRANSFER][self::AMOUNT]);
        self::assertSame(self::APPLIED, $events[self::TRANSFER][self::RESULT]);
        self::assertSame(self::REJECTED, $events[self::THIRD][self::RESULT]);
        self::assertSame(ErrorKey::BalanceOverflow->value, $events[self::THIRD][self::ERROR]);
    }
}
