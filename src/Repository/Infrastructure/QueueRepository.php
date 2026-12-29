<?php

declare(strict_types=1);

namespace App\Repository\Infrastructure;

use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Repository\Contract\FailedMessageReaderInterface;
use App\Repository\Contract\QueueStatisticsInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use function is_numeric;

final readonly class QueueRepository implements QueueStatisticsInterface, FailedMessageReaderInterface
{
    private const string STATS = <<<'SQL'
        SELECT COUNT(*) AS outbox, (SELECT COUNT(*) FROM messaging.failed) AS failed,
               COALESCE(FLOOR(EXTRACT(EPOCH FROM CURRENT_TIMESTAMP) - MIN(COALESCE(
                   ((headers::json ->> 'X-Message-Stamp-App\Gateway\Infrastructure\Messenger\Stamp\QueuedAtStamp')
                       ::json -> 0 ->> 'timestamp')::bigint,
                   EXTRACT(EPOCH FROM created_at)
               )))::bigint, 0) AS oldest_seconds
        FROM messaging.outbox
        SQL;
    private const string LAST_ID = 'SELECT MAX(id) FROM messaging.failed';
    private const int BATCH_SIZE = 100;
    private const string BATCH = <<<'SQL'
        SELECT id FROM messaging.failed
        WHERE id > :cursor AND id <= :last
        ORDER BY id LIMIT :size
        SQL;
    private const string OUTBOX = 'outbox';
    private const string FAILED = 'failed';
    private const string AGE = 'oldest_seconds';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return iterable<int>
     * @throws Exception|InfrastructureException
     */
    public function findFailedIds(): iterable
    {
        $last = $this->connection->fetchOne(self::LAST_ID);
        $cursor = 0;
        if ($last === null) {
            return;
        }
        if (!is_numeric($last)) {
            throw new InfrastructureException(ErrorKey::InvalidState);
        }
        do {
            $ids = $this->connection->fetchFirstColumn(self::BATCH, ['cursor' => $cursor, 'last' => $last, 'size' => self::BATCH_SIZE]);
            foreach ($ids as $id) {
                if (!is_numeric($id)) {
                    throw new InfrastructureException(ErrorKey::InvalidState);
                }
                $cursor = (int) $id;
                yield $cursor;
            }
        } while ($ids !== [] && $cursor < $last);
    }

    /**
     * @return array{outbox: int, failed: int, oldest_seconds: int}
     * @throws Exception|InfrastructureException
     */
    public function findStatistics(): array
    {
        $row = $this->connection->fetchAssociative(self::STATS);
        if (!$row) {
            throw new InfrastructureException(ErrorKey::InvalidState);
        }

        foreach ([self::OUTBOX, self::FAILED, self::AGE] as $key) {
            if (!is_numeric($row[$key] ?? null)) {
                throw new InfrastructureException(ErrorKey::InvalidState);
            }
        }

        return [
            self::OUTBOX => (int) $row[self::OUTBOX],
            self::FAILED => (int) $row[self::FAILED],
            self::AGE => (int) $row[self::AGE],
        ];
    }
}
