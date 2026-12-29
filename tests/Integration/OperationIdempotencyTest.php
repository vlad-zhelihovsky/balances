<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;
use PhpAmqpLib\Exception\AMQPExceptionInterface;

final class OperationIdempotencyTest extends WorkerTestCase
{
    private const string RECENT = 'SELECT operation_id FROM business.operation WHERE created_at IS NOT NULL ORDER BY id DESC';
    private const string UPDATE_FIRST = 'UPDATE business.operation SET status = status WHERE operation_id = ?';

    /** @throws Exception|InfrastructureException */
    public function testRegistrationOrderSurvivesUpdatesAndRedelivery(): void
    {
        $first = $this->money(self::SECOND, 10);
        $this->receive($first, $this->money(self::CREDIT, 20), $first);
        $this->connection->executeStatement(self::UPDATE_FIRST, [self::SECOND]);
        self::assertSame([self::CREDIT, self::SECOND], $this->connection->fetchFirstColumn(self::RECENT));
        self::assertSame([30], $this->connection->fetchFirstColumn(self::BALANCES));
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
