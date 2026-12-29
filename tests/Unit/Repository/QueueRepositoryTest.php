<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Repository\Infrastructure\QueueRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueueRepositoryTest extends TestCase
{
    private const string INVALID_ROWS = 'invalidRows';
    private const string FETCH_ONE = 'fetchOne';
    private const string FETCH_COLUMN = 'fetchFirstColumn';
    private const string FETCH_ASSOCIATIVE = 'fetchAssociative';
    private const string FAILED_TABLE = 'messaging.failed';
    private const string OUTBOX_TABLE = 'messaging.outbox';
    private const string LIMIT = 'LIMIT :size';
    private const string OUTBOX = 'outbox';
    private const string FAILED = 'failed';
    private const string AGE = 'oldest_seconds';
    private const string INVALID = 'invalid';
    private const string COUNT = '3';
    private const string LAST_ID = '102';

    /** @throws Exception|InfrastructureException */
    public function testEmptyQueueSkipsBatchQueries(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method(self::FETCH_ONE)->willReturn(null);
        $connection->expects($this->never())->method(self::FETCH_COLUMN);
        self::assertSame([], iterator_to_array(new QueueRepository($connection)->findFailedIds()));
    }

    /** @throws Exception|InfrastructureException */
    public function testBatchesUseLastSeenIdAndInitialUpperBound(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method(self::FETCH_ONE)
            ->with(self::stringContains(self::FAILED_TABLE))->willReturn(self::LAST_ID);
        $cursors = [];
        $connection->expects($this->exactly(2))->method(self::FETCH_COLUMN)
            ->willReturnCallback(static function (string $sql, array $parameters) use (&$cursors): array {
                self::assertStringContainsString(self::FAILED_TABLE, $sql);
                self::assertStringContainsString(self::LIMIT, $sql);
                self::assertSame(self::LAST_ID, $parameters['last']);
                $cursors[] = $parameters['cursor'];

                return $parameters['cursor'] === 0 ? range(1, 100) : [self::LAST_ID];
            });

        self::assertSame([...range(1, 100), 102], iterator_to_array(new QueueRepository($connection)->findFailedIds()));
        self::assertSame([0, 100], $cursors);
    }

    /** @throws Exception|InfrastructureException */
    public function testDeletedRowsStopIterationWhenBatchIsEmpty(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method(self::FETCH_ONE)->willReturn(2);
        $connection->method(self::FETCH_COLUMN)->willReturn([1], []);
        self::assertSame([1], iterator_to_array(new QueueRepository($connection)->findFailedIds()));
    }

    /** @throws Exception */
    public function testInvalidUpperBoundIsRejected(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method(self::FETCH_ONE)->willReturn(self::INVALID);
        $this->assertInvalidIds(new QueueRepository($connection));
    }

    /** @throws Exception */
    public function testInvalidBatchIdIsRejected(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method(self::FETCH_ONE)->willReturn(1);
        $connection->method(self::FETCH_COLUMN)->willReturn([self::INVALID]);
        $this->assertInvalidIds(new QueueRepository($connection));
    }

    /** @throws Exception|InfrastructureException */
    public function testStatisticsConvertDatabaseNumbersToIntegers(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method(self::FETCH_ASSOCIATIVE)
            ->with(self::logicalAnd(self::stringContains(self::OUTBOX_TABLE), self::stringContains(self::FAILED_TABLE)))
            ->willReturn([self::OUTBOX => self::COUNT, self::FAILED => 2, self::AGE => 10]);
        self::assertSame([self::OUTBOX => 3, self::FAILED => 2, self::AGE => 10], new QueueRepository($connection)->findStatistics());
    }

    /** @return iterable<array{array<string, int|string>|false}> */
    public static function invalidRows(): iterable
    {
        yield [false];
        yield [[self::OUTBOX => self::INVALID, self::FAILED => 0, self::AGE => 0]];
        yield [[self::OUTBOX => 0, self::FAILED => self::INVALID, self::AGE => 0]];
        yield [[self::OUTBOX => 0, self::FAILED => 0, self::AGE => self::INVALID]];
    }

    /**
     * @param array<string, int|string>|false $row
     * @throws Exception
     */
    #[DataProvider(self::INVALID_ROWS)]
    public function testInvalidStatisticsAreRejected(array|false $row): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method(self::FETCH_ASSOCIATIVE)->willReturn($row);
        try {
            new QueueRepository($connection)->findStatistics();
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::InvalidState, $exception->error);
        }
    }

    /** @throws Exception */
    private function assertInvalidIds(QueueRepository $repository): void
    {
        try {
            iterator_to_array($repository->findFailedIds());
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::InvalidState, $exception->error);
        }
    }
}
