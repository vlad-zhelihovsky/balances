<?php

declare(strict_types=1);

namespace App\Repository\Infrastructure;

use App\Repository\Contract\DemoResultRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use function is_string;

final readonly class DemoResultRepository implements DemoResultRepositoryInterface
{
    private const string BALANCE = 'SELECT total_balance, reserved_balance FROM business.account WHERE user_id = ? AND currency = ?';
    private const string OPERATION = <<<'SQL'
        SELECT o.status, o.error_key, p.amount
        FROM business.operation o LEFT JOIN business.posting p ON p.operation_id = o.id
        WHERE o.operation_id = ?
        ORDER BY p.amount
        SQL;
    private const string HOLD = 'SELECT status FROM business.hold WHERE hold_id = ?';

    public function __construct(private Connection $connection)
    {
    }

    /** @throws Exception */
    public function findBalance(string $userId, string $currency): ?array
    {
        /** @var array{int, int}|false $row */
        $row = $this->connection->fetchNumeric(self::BALANCE, [$userId, $currency]);

        return $row ?: null;
    }

    /** @throws Exception */
    public function findOperation(string $operationId): ?array
    {
        /** @var list<array{string, ?string, ?int}> $rows */
        $rows = $this->connection->fetchAllNumeric(self::OPERATION, [$operationId]);
        if ($rows === []) {
            return null;
        }
        [$status, $error] = $rows[0];
        $postings = [];
        foreach ($rows as [, , $amount]) {
            if ($amount !== null) {
                $postings[] = $amount;
            }
        }

        return [$status, $error, $postings];
    }

    /** @throws Exception */
    public function findHoldStatus(string $holdId): ?string
    {
        $status = $this->connection->fetchOne(self::HOLD, [$holdId]);

        return is_string($status) ? $status : null;
    }
}
