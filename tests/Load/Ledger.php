<?php

declare(strict_types=1);

namespace App\Tests\Load;

use App\Dto\Message\BalanceEventDto;
use App\Enum\HoldStatus;
use App\Enum\OperationType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use RuntimeException;
use function array_keys;
use function array_map;
use function array_slice;
use function array_sum;
use function count;
use function is_scalar;
use function json_encode;

/**
 * @phpstan-type Hold array{owner:string, amount:int, status:string, creator:string, finisher:?string}
 * @phpstan-type Postings array<string, array<string, int>>
 */
final readonly class Ledger
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * @return array{pending:int, age:float, failed:int}
     * @throws Exception
     */
    public function findQueueStats(): array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT count(*) AS pending,
                   coalesce(max(extract(epoch FROM now() - created_at)), 0) AS age,
                   (SELECT count(*) FROM messaging.failed) AS failed
            FROM messaging.outbox
            SQL) ?: throw new RuntimeException('Queue query failed');

        return [
            'pending' => (int)self::scalar($row['pending']),
            'age' => (float)self::scalar($row['age']),
            'failed' => (int)self::scalar($row['failed']),
        ];
    }

    /** @throws Exception */
    public function assertFreshDatabase(): void
    {
        $this->assertEmptyQueues();
        foreach (['account', 'operation', 'posting', 'hold'] as $table) {
            self::check($table, 0, (int)self::scalar($this->db->fetchOne("SELECT count(*) FROM business.$table")));
        }
    }

    /** @throws Exception */
    public function assertEmptyQueues(): void
    {
        self::check('database', 'balances_load', $this->db->fetchOne('SELECT current_database()'));
        $stats = $this->findQueueStats();
        self::check('outbox', 0, $stats['pending']);
        self::check('failed', 0, $stats['failed']);
    }

    /**
     * @param array<string, BalanceEventDto> $events
     * @param array<string, array{int, int}> $balances
     * @return array{operations:int, postings:int, holds:int, accounts:int, EUR:int, reserved:int}
     * @throws Exception
     */
    public function verify(array $events, array $balances): array
    {
        $this->verifyOperations($events);
        [$holds, $postings] = $this->expectedMovements($events);
        $reserved = $this->verifyHolds($holds);
        $totals = $this->verifyPostings($postings);
        $this->verifyAccounts($balances, $totals, $reserved);
        return [
            'operations' => count($events),
            'postings' => array_sum(array_map('count', $postings)),
            'holds' => count($holds),
            'accounts' => count($balances),
            'EUR' => array_sum($totals),
            'reserved' => array_sum($reserved),
        ];
    }

    /**
     * @param array<string, BalanceEventDto> $events
     * @throws Exception
     */
    private function verifyOperations(array $events): void
    {
        foreach ($this->db->iterateAssociative('SELECT * FROM business.operation') as $row) {
            $id = self::scalar($row['operation_id']);
            $event = $events[$id] ?? throw new RuntimeException("Unexpected operation $id");
            $command = $event->command;
            $expected = [
                'type' => $command->type->value,
                'user_id' => $command->userId,
                'recipient_id' => $command->recipientId,
                'currency' => $command->currency,
                'amount' => $command->amountInMinorUnits,
                'hold_id' => $command->holdId,
                'error_key' => $event->error?->value,
                'status' => $event->error === null ? 'succeeded' : 'rejected',
            ];
            if ($row['amount'] !== null) {
                $row['amount'] = (int)self::scalar($row['amount']);
            }
            foreach ($expected as $field => $value) {
                self::check("$id $field", $value, $row[$field]);
            }
            unset($events[$id]);
        }
        self::check('missing operations', [], array_slice(array_keys($events), 0, 5));
    }

    /**
     * @param array<string, BalanceEventDto> $events
     * @return array{array<string, Hold>, Postings}
     */
    private function expectedMovements(array $events): array
    {
        $holds = $postings = $closing = [];
        foreach ($events as $id => $event) {
            if ($event->error !== null) {
                continue;
            }
            $command = $event->command;
            $user = $command->userId;
            $amount = $command->amountInMinorUnits;
            if ($command->type === OperationType::Confirm || $command->type === OperationType::Cancel) {
                $closing[$id] = $command;
                continue;
            }
            if ($user === null || $amount === null) {
                throw new RuntimeException("Missing account or amount for $id");
            }
            switch ($command->type) {
                case OperationType::Credit:
                    $postings[$id][$user] = $amount;
                    break;
                case OperationType::Debit:
                    $postings[$id][$user] = -$amount;
                    break;
                case OperationType::Transfer:
                    $recipient = $command->recipientId ?? throw new RuntimeException("Missing recipient for $id");
                    $postings[$id] = [$user => -$amount, $recipient => $amount];
                    break;
                case OperationType::Reserve:
                    $holdId = $command->holdId ?? throw new RuntimeException("Missing hold for $id");
                    $holds[$holdId] = [
                        'owner' => $user,
                        'amount' => $amount,
                        'status' => HoldStatus::Active->value,
                        'creator' => $id,
                        'finisher' => null,
                    ];
                    break;
            }
        }

        // Completion commands carry only the hold ID. Resolve them after all reserves.
        foreach ($closing as $id => $command) {
            $key = $command->holdId ?? throw new RuntimeException("Missing hold for $id");
            $hold = $holds[$key] ?? throw new RuntimeException("Missing reserve $key");
            $confirmed = $command->type === OperationType::Confirm;
            $holds[$key]['status'] = $confirmed ? HoldStatus::Confirmed->value : HoldStatus::Cancelled->value;
            $holds[$key]['finisher'] = $id;
            if ($confirmed) {
                $postings[$id][$hold['owner']] = -$hold['amount'];
            }
        }
        return [$holds, $postings];
    }

    /**
     * @param array<string, Hold> $holds
     * @return array<string, int> Active amounts by owner
     * @throws Exception
     */
    private function verifyHolds(array $holds): array
    {
        $sql = <<<'SQL'
            SELECT h.hold_id, a.user_id AS owner, h.amount, h.status,
                   c.operation_id AS creator, f.operation_id AS finisher
            FROM business.hold h
            JOIN business.account a ON a.id = h.account_id
            JOIN business.operation c ON c.id = h.creation_id
            LEFT JOIN business.operation f ON f.id = h.completion_id
            SQL;
        $reserved = [];
        foreach ($this->db->iterateAssociative($sql) as $row) {
            $key = self::scalar($row['hold_id']);
            $owner = self::scalar($row['owner']);
            $amount = (int)self::scalar($row['amount']);
            self::check("hold $key", $holds[$key] ?? null, [
                'owner' => $owner,
                'amount' => $amount,
                'status' => $row['status'],
                'creator' => $row['creator'],
                'finisher' => $row['finisher'],
            ]);
            if ($row['status'] === HoldStatus::Active->value) {
                $reserved[$owner] = ($reserved[$owner] ?? 0) + $amount;
            }
            unset($holds[$key]);
        }
        self::check('missing holds', [], array_slice(array_keys($holds), 0, 5));
        return $reserved;
    }

    /**
     * @param Postings $postings
     * @return array<string, int> Signed totals by owner
     * @throws Exception
     */
    private function verifyPostings(array $postings): array
    {
        $sql = <<<'SQL'
            SELECT o.operation_id, a.user_id, p.amount
            FROM business.posting p
            JOIN business.operation o ON o.id = p.operation_id
            JOIN business.account a ON a.id = p.account_id
            SQL;
        $totals = [];
        foreach ($this->db->iterateAssociative($sql) as $row) {
            $id = self::scalar($row['operation_id']);
            $user = self::scalar($row['user_id']);
            $amount = (int)self::scalar($row['amount']);
            self::check("posting $id $user", $postings[$id][$user] ?? null, $amount);
            unset($postings[$id][$user]);
            if (!$postings[$id]) {
                unset($postings[$id]);
            }
            $totals[$user] = ($totals[$user] ?? 0) + $amount;
        }
        self::check('missing postings', [], array_slice(array_keys($postings), 0, 5));
        return $totals;
    }

    /**
     * @param array<string, array{int, int}> $balances
     * @param array<string, int> $totals
     * @param array<string, int> $reserved
     * @throws Exception
     */
    private function verifyAccounts(array $balances, array $totals, array $reserved): void
    {
        foreach ($this->db->iterateAssociative('SELECT * FROM business.account') as $row) {
            $user = self::scalar($row['user_id']);
            $total = (int)self::scalar($row['total_balance']);
            $active = (int)self::scalar($row['reserved_balance']);
            self::check("$user currency", 'EUR', $row['currency']);
            self::check("$user balance", $balances[$user] ?? null, [$total, $active]);
            self::check("$user postings", $totals[$user] ?? 0, $total);
            self::check("$user holds", $reserved[$user] ?? 0, $active);
            unset($balances[$user]);
        }
        self::check('missing accounts', [], array_slice(array_keys($balances), 0, 5));
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : throw new RuntimeException('Invalid scalar');
    }

    public static function check(string $id, mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException("$id expected=" . json_encode($expected) . " actual=" . json_encode($actual));
        }
    }
}
