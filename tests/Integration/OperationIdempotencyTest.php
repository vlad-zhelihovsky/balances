<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;

final class OperationIdempotencyTest extends WorkerTestCase
{
    private const string RECENT = 'SELECT operation_id FROM business.operation WHERE created_at IS NOT NULL ORDER BY id DESC';
    private const string UPDATE_FIRST = 'UPDATE business.operation SET status = status WHERE operation_id = ?';

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|JsonException */
    public function testRegistrationOrderSurvivesUpdatesAndRedelivery(): void
    {
        $first = $this->money(self::SECOND, 10);
        $this->receive($first, $this->money(self::CREDIT, 20), $first);
        $this->connection->executeStatement(self::UPDATE_FIRST, [self::SECOND]);
        self::assertSame([self::CREDIT, self::SECOND], $this->connection->fetchFirstColumn(self::RECENT));
        self::assertSame([30], $this->connection->fetchFirstColumn(self::BALANCES));
        $events = $this->publishEvents(2);
        self::assertSame(self::APPLIED, $events[self::CREDIT][self::RESULT]);
        self::assertSame(self::APPLIED, $events[self::SECOND][self::RESULT]);
    }
}
