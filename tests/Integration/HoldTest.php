<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PHPUnit\Framework\Attributes\DataProvider;

final class HoldTest extends WorkerTestCase
{
    private const string OTHER_HOLD = 'other-hold';
    private const string CANCEL = 'cancel';
    private const string OPERATION_TYPE = 'operationType';

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException */
    #[DataProvider('earlyCompletions')]
    public function testEarlyCompletionRetriesAfterReservation(OperationType $type, int $balance): void
    {
        $this->receive($this->money(self::CREDIT, 837));
        $completion = new BalanceOperationDto(self::SECOND, $type, holdId: self::HOLD);
        $this->receive($completion);
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_OPERATIONS));
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_EVENTS));
        $this->send($this->money(self::RESERVE, 215, OperationType::Reserve));
        $this->worker(2)->mustRun();
        $this->receive($completion);
        self::assertSame([$balance], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([0], $this->connection->fetchFirstColumn(self::RESERVED));
        self::assertSame(3, $this->connection->fetchOne(self::TOTAL_OPERATIONS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
        $events = $this->publishEvents(3);
        self::assertSame(self::APPLIED, $events[self::SECOND][self::RESULT]);
    }

    /** @param list<int> $postings
     * @throws InfrastructureException|Exception
     */
    #[DataProvider('partialCompletions')]
    public function testPartialReservationPreservesOtherHold(OperationType $type, int $balance, array $postings): void
    {
        $this->receive(
            $this->money(self::CREDIT, 100),
            new BalanceOperationDto(self::SECOND, OperationType::Reserve, self::ALICE, currency: self::EUR, amountInMinorUnits: 10, holdId: self::OTHER_HOLD),
            $this->money(self::RESERVE, 30, OperationType::Reserve),
        );
        self::assertSame([100], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([40], $this->connection->fetchFirstColumn(self::RESERVED));
        $this->receive(new BalanceOperationDto(self::THIRD, $type, holdId: self::HOLD));
        self::assertSame([$balance], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([10], $this->connection->fetchFirstColumn(self::RESERVED));
        self::assertSame($postings, $this->connection->fetchFirstColumn(self::MOVEMENTS));
        $this->assertBalancesConsistent();
    }

    /** @return iterable<array{OperationType, int, list<int>}> */
    public static function partialCompletions(): iterable
    {
        yield [OperationType::Confirm, 70, [-30, 100]];
        yield [OperationType::Cancel, 100, [100]];
    }

    /** @return iterable<array{OperationType, int}> */
    public static function earlyCompletions(): iterable
    {
        yield [OperationType::Confirm, 622];
        yield [OperationType::Cancel, 837];
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException */
    public function testMissingHoldIsRejectedAfterThreeRetries(): void
    {
        $command = new BalanceOperationDto(self::CONFIRM, OperationType::Confirm, holdId: self::HOLD);
        $this->send($command);
        $this->worker(3)->mustRun();
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_OPERATIONS));
        $this->worker(1)->mustRun();
        self::assertSame([ErrorKey::HoldNotFound->value], $this->connection->fetchFirstColumn(self::REJECTIONS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
        $events = $this->publishEvents(1);
        self::assertSame(self::REJECTED, $events[self::CONFIRM][self::RESULT]);
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testReserveAndDebitCompeteForTheSameFunds(): void
    {
        $this->receive($this->money(self::CREDIT, 100));
        $this->race($this->money(self::RESERVE, 30, OperationType::Reserve), $this->money(self::DEBIT, 80, OperationType::Debit));
        $balance = $this->connection->fetchOne(self::BALANCES);
        $reserved = $this->connection->fetchOne(self::RESERVED);
        self::assertContains([$balance, $reserved], [[100, 30], [20, 0]]);
        self::assertSame([ErrorKey::InsufficientFunds->value], $this->connection->fetchFirstColumn(self::REJECTIONS));
        self::assertSame(3, $this->connection->fetchOne(self::TOTAL_EVENTS));
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testReservePreventsOverspendAndOnlyOneCompletionWins(): void
    {
        $this->receive($this->money(self::CREDIT, 100), $this->money(self::RESERVE, 30, OperationType::Reserve), $this->money(self::DEBIT, 71, OperationType::Debit));
        self::assertSame([30], $this->connection->fetchFirstColumn(self::RESERVED));
        self::assertSame([100], $this->connection->fetchFirstColumn(self::BALANCES));
        $this->race(
            new BalanceOperationDto(self::CONFIRM, OperationType::Confirm, holdId: self::HOLD),
            new BalanceOperationDto(self::CANCEL, OperationType::Cancel, holdId: self::HOLD),
        );
        self::assertSame([0], $this->connection->fetchFirstColumn(self::RESERVED));
        self::assertContains($this->connection->fetchOne(self::BALANCES), [70, 100]);
        self::assertEqualsCanonicalizing([ErrorKey::InsufficientFunds->value, ErrorKey::HoldClosed->value], $this->connection->fetchFirstColumn(self::REJECTIONS));
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testConcurrentHoldIdUseAcrossDifferentOwners(): void
    {
        $this->receive($this->money(self::CREDIT, 100), $this->money(self::SECOND, 100, user: self::BOB));
        $this->race($this->money(self::RESERVE, 30, OperationType::Reserve), $this->money(self::THIRD, 30, OperationType::Reserve, self::BOB));
        self::assertEqualsCanonicalizing([30, 0], $this->connection->fetchFirstColumn(self::RESERVED));
        self::assertSame([ErrorKey::HoldExists->value], $this->connection->fetchFirstColumn(self::REJECTIONS));
    }

    /** @return iterable<array{OperationType, int, list<int>}> */
    public static function completions(): iterable
    {
        yield [OperationType::Confirm, 70, [-30, 100]];
        yield [OperationType::Cancel, 100, [100]];
    }

    /**
     * @param list<int> $postings
     * @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException
     */
    #[DataProvider('completions')]
    public function testHoldReplaysHaveOneResultPerTransition(OperationType $type, int $balance, array $postings): void
    {
        $reserve = $this->money(self::RESERVE, 30, OperationType::Reserve);
        $completion = new BalanceOperationDto($type->value, $type, holdId: self::HOLD);
        $this->receive($this->money(self::CREDIT, 100), $reserve, $reserve, $completion, $completion, $reserve);

        self::assertSame([$balance], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([0], $this->connection->fetchFirstColumn(self::RESERVED));
        self::assertSame($postings, $this->connection->fetchFirstColumn(self::MOVEMENTS));
        self::assertSame([], $this->connection->fetchFirstColumn(self::REJECTIONS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
        $events = $this->publishEvents(3);
        self::assertSame(self::APPLIED, $events[self::RESERVE][self::RESULT]);
        self::assertSame($type->value, $events[$type->value][self::OPERATION_TYPE]);
        self::assertSame(self::APPLIED, $events[$type->value][self::RESULT]);
    }
}
