<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;
use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;

final class OperationIdempotencyTest extends WorkerTestCase
{
    private const string RECENT = 'SELECT operation_id FROM business.operation WHERE created_at IS NOT NULL ORDER BY id DESC';
    private const string UPDATE_FIRST = 'UPDATE business.operation SET status = status WHERE operation_id = ?';
    private const string HOLD_ID = 'holdId';
    private const string RECIPIENT_ID = 'recipientId';
    private const string USER_ID = 'userId';

    /** @throws Exception|InfrastructureException */
    public function testRegistrationOrderSurvivesUpdatesAndRedelivery(): void
    {
        $first = $this->money(self::SECOND, 10);
        $this->receive($first, $this->money(self::CREDIT, 20), $first);
        $this->connection->executeStatement(self::UPDATE_FIRST, [self::SECOND]);
        self::assertSame([self::CREDIT, self::SECOND], $this->connection->fetchFirstColumn(self::RECENT));
        self::assertSame([30], $this->connection->fetchFirstColumn(self::BALANCES));
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException */
    public function testLongIdentifiersSurviveTransfersHoldsAndRedelivery(): void
    {
        $prefix = str_repeat(self::PREFIX, 54);
        $sender = $prefix . self::ALICE;
        $recipient = $prefix . self::BOB;
        $hold = $prefix . self::HOLD;
        $credit = $this->money($prefix . self::CREDIT, 8731, user: $sender);
        $transfer = new BalanceOperationDto($prefix . self::TRANSFER, OperationType::Transfer, $sender, $recipient, self::EUR, 1927);
        $reserve = new BalanceOperationDto($prefix . self::RESERVE, OperationType::Reserve, $sender, currency: self::EUR, amountInMinorUnits: 531, holdId: $hold);
        $confirm = new BalanceOperationDto($prefix . self::CONFIRM, OperationType::Confirm, holdId: $hold);

        $this->receive($credit, $transfer, $reserve, $confirm, $credit, $transfer, $reserve, $confirm);

        self::assertSame([6273, 1927], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([0, 0], $this->connection->fetchFirstColumn(self::RESERVED));
        self::assertSame(4, $this->connection->fetchOne(self::TOTAL_OPERATIONS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
        $events = $this->publishEvents(4);
        self::assertSame($sender, $events[$credit->operationId][self::USER_ID]);
        self::assertSame($recipient, $events[$transfer->operationId][self::RECIPIENT_ID]);
        self::assertSame($hold, $events[$reserve->operationId][self::HOLD_ID]);
        self::assertSame($hold, $events[$confirm->operationId][self::HOLD_ID]);
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testConcurrentDuplicateAndConflictingPayload(): void
    {
        $credit = $this->money(self::CREDIT, 25);
        $this->race($credit, $credit);
        $this->receive($this->money(self::CREDIT, 30));
        self::assertSame([25], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([25], $this->connection->fetchFirstColumn(self::MOVEMENTS));
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_FAILED));
        $id = $this->connection->fetchOne(self::FAILED_ID);
        self::assertIsInt($id);
        $this->console(self::RETRY, (string) $id)->mustRun();
        $this->worker(1)->mustRun();
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_FAILED));
    }
}
