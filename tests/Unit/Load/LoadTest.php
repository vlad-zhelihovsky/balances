<?php

declare(strict_types=1);

namespace App\Tests\Unit\Load;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;
use App\Exception\Infrastructure\InfrastructureException;
use App\Tests\Load\EventValidator;
use App\Tests\Load\Ledger;
use App\Tests\Load\Metrics;
use App\Tests\Load\Options;
use App\Tests\Load\Phase;
use App\Tests\Load\Scenario;
use App\Tests\Unit\MessageServices;
use ArrayIterator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use function array_column;
use function array_count_values;
use function array_sum;
use function array_values;
use function file_put_contents;
use function range;
use function str_repeat;
use function str_replace;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class LoadTest extends TestCase
{
    public function testLimits(): void
    {
        $invalidCounts = [
            ['mixed', '11'],
            ['mixed', '100000'],
            ['duplicates', '10001'],
            ['retry', '1001'],
            ['hot-account', '1'],
            ['transfers', '1'],
            ['bad', '1'],
            ['retry', ''],
            ['retry', '-1'],
            ['retry', '1.5'],
            ['retry', '9999999999999999999999999'],
        ];
        foreach ($invalidCounts as [$scenario, $count]) {
            try {
                Options::parse($scenario, $count, '0', '3', '3');
                self::fail('Accepted ' . $scenario . ' ' . $count);
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
        self::assertSame(100000, Options::parse('duplicates', '10000', '10000', '3', '3')->physical);
    }

    public function testMixed(): void
    {
        $plan = new Scenario(str_repeat('a', 20), new Options('mixed', 10000, 0, 3, 3));
        $ids = $holds = $accounts = [];
        $sent = $moves = $seed = $sum = 0;
        foreach ($plan->phases() as $phase) {
            foreach ($plan->commands($phase) as $command) {
                ++$sent;
                if (isset($ids[$command->operationId])) {
                    self::assertEquals($ids[$command->operationId], $command);
                    continue;
                }
                $ids[$command->operationId] = $command;
                if ($command->userId) {
                    $accounts[$command->userId] = true;
                }
                if ($command->holdId) {
                    $holds[$command->holdId] = true;
                }
                if ($phase === Phase::Seed) {
                    ++$seed;
                    $sum += $command->amountInMinorUnits;
                }
                $moves += match ($command->type) {
                    OperationType::Transfer => 2,
                    OperationType::Credit, OperationType::Debit, OperationType::Confirm => 1,
                    OperationType::Reserve, OperationType::Cancel => 0,
                };
            }
        }

        self::assertSame(1000, $seed);
        self::assertSame(8000, $sum);
        self::assertCount(1000, $accounts);
        self::assertSame(11000, $sent - $seed);
        self::assertCount(11000, $ids);
        self::assertSame(10000, $moves);
        self::assertCount(2000, $holds);
        self::assertSame(13000, array_sum(array_column($plan->balances(Phase::Close), 0)));
    }

    public function testUnevenPairs(): void
    {
        $prefix = str_repeat('b', 20);
        $plan = new Scenario($prefix, new Options('mixed', 5010, 0, 3, 3));
        self::assertSame([14, 2], $plan->balances(Phase::Main)[$prefix . '-a0']);
        self::assertSame([7, 1], $plan->balances(Phase::Main)[$prefix . '-b1']);
        self::assertSame([12, 0], $plan->balances(Phase::Close)[$prefix . '-a0']);
        self::assertSame([14, 0], $plan->balances(Phase::Close)[$prefix . '-b0']);
        self::assertCount(1000, $plan->balances(Phase::Seed));
    }

    public function testPercentiles(): void
    {
        $metrics = new Metrics();
        $metrics->latencies = range(100000000, 1000000, -1000000);
        self::assertSame([50.0, 95.0, 99.0, 100.0], $metrics->percentiles());
        $metrics->latencies = [1000000];
        self::assertSame([1.0, 1.0, 1.0, 1.0], $metrics->percentiles());
        $metrics->latencies = [];
        $this->expectException(RuntimeException::class);
        $metrics->percentiles();
    }

    public function testJournal(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'load');
        self::assertIsString($file);
        try {
            file_put_contents($file, "a 10\nb 20\na 30\n! 3 3 40\n");
            $metrics = new Metrics();
            $metrics->record($file, ['b' => 25, 'a' => 35], false);
            self::assertSame([25, 5], $metrics->latencies);
            self::assertSame(30, $metrics->duration);
            foreach ([['b' => 25], ['a' => 9, 'b' => 25]] as $times) {
                try {
                    new Metrics()->record($file, $times, false);
                    self::fail('Incorrect latency accepted');
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString('latency', $exception->getMessage());
                }
            }
        } finally {
            unlink($file);
        }
    }

    /** @throws InfrastructureException */
    public function testEventPayload(): void
    {
        $options = new Options('throughput', 1, 0, 3, 3);
        $command = new Scenario(str_repeat('b', 20), $options)->commands(Phase::Main)->current();
        $id = $command->operationId;
        $body = MessageServices::codec()->encodeEvent(new BalanceEventDto($id, $command, null));
        $validator = new EventValidator(MessageServices::codec());
        self::assertSame($id, $validator->validate($body, $options, [$id => $command])->eventId);
        foreach ([str_replace('"amountMinor":"1"', '"amountMinor":"2"', $body), str_replace($id, 'unknown', $body)] as $invalid) {
            try {
                $validator->validate($invalid, $options, [$id => $command]);
                self::fail('Unexpected event accepted');
            } catch (RuntimeException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    /** @throws Exception */
    public function testLedgerRejectsCorruptRows(): void
    {
        $credit = new BalanceOperationDto('credit', OperationType::Credit, 'A', null, 'EUR', 5);
        $reserve = new BalanceOperationDto('reserve', OperationType::Reserve, 'A', null, 'EUR', 1, 'h');
        $events = [
            'credit' => new BalanceEventDto('credit', $credit, null),
            'reserve' => new BalanceEventDto('reserve', $reserve, null),
        ];

        $common = [
            'user_id' => 'A', 'recipient_id' => null, 'currency' => 'EUR',
            'error_key' => null, 'status' => 'succeeded',
        ];
        $rows = [
            'operations' => [
                ['operation_id' => 'credit', 'type' => 'credit', 'amount' => 5, 'hold_id' => null] + $common,
                ['operation_id' => 'reserve', 'type' => 'reserve', 'amount' => 1, 'hold_id' => 'h'] + $common,
            ],
            'holds' => [[
                'hold_id' => 'h', 'owner' => 'A', 'amount' => 1, 'status' => 'active',
                'creator' => 'reserve', 'finisher' => null,
            ]],
            'postings' => [['operation_id' => 'credit', 'user_id' => 'A', 'amount' => 5]],
            'accounts' => [['user_id' => 'A', 'currency' => 'EUR', 'total_balance' => 5, 'reserved_balance' => 1]],
        ];

        foreach ([
            ['operations', 'amount', 6, 'credit amount'],
            ['holds', 'status', 'cancelled', 'hold h'],
            ['postings', 'amount', -5, 'posting credit A'],
            ['postings', 'user_id', 'B', 'posting credit B'],
            ['accounts', 'total_balance', 4, 'A balance'],
        ] as [$table, $field, $value, $diagnostic]) {
            $corrupt = $rows;
            $corrupt[$table][0][$field] = $value;
            $db = $this->createStub(Connection::class);
            $db->method('iterateAssociative')->willReturn(
                new ArrayIterator($corrupt['operations']),
                new ArrayIterator($corrupt['holds']),
                new ArrayIterator($corrupt['postings']),
                new ArrayIterator($corrupt['accounts']),
            );
            try {
                new Ledger($db)->verify($events, ['A' => [5, 1]]);
                self::fail("Corrupt $table.$field accepted");
            } catch (RuntimeException $error) {
                self::assertStringContainsString($diagnostic, $error->getMessage());
            }
        }
    }

    public function testDuplicatesIncludeEveryReplayInThePlan(): void
    {
        $plan = new Scenario(str_repeat('c', 20), new Options('duplicates', 3, 0, 3, 3));
        $ids = [];
        foreach ($plan->phases() as $phase) {
            if (!$phase->measured()) {
                continue;
            }
            foreach ($plan->commands($phase) as $command) {
                $ids[] = $command->operationId;
            }
        }
        self::assertCount($plan->options->physical, $ids);
        self::assertSame([10, 10, 10], array_values(array_count_values($ids)));
    }
}
