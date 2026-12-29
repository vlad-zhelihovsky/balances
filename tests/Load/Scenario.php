<?php

declare(strict_types=1);

namespace App\Tests\Load;

use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;
use Generator;
use InvalidArgumentException;
use function intdiv;
use function min;
use function preg_match;
use function strlen;
use function substr;

final readonly class Scenario
{
    private string $prefix;
    private int $blocks;
    private int $groups;

    public function __construct(public string $id, public Options $options)
    {
        if (!preg_match('/^[a-f0-9]{20}$/D', $id)) {
            throw new InvalidArgumentException('Invalid run ID');
        }
        $this->prefix = $id . '-';
        $mixed = $options->scenario === 'mixed';
        $this->blocks = $mixed ? intdiv($options->count, 10) : $options->count;
        $this->groups = min($this->blocks, $mixed ? 500 : 1000);
    }

    /** @return list<Phase> */
    public function phases(): array
    {
        return match ($this->options->scenario) {
            'throughput', 'retry' => [Phase::Main],
            'hot-account' => [Phase::Seed, Phase::Main, Phase::Control, Phase::Repeat],
            'duplicates' => [Phase::Seed, Phase::Main, Phase::Copies],
            'mixed' => [Phase::Seed, Phase::Main, Phase::Close],
            'transfers' => [Phase::Seed, Phase::Main],
            default => throw new InvalidArgumentException('Unknown scenario'),
        };
    }

    public function expectedRejections(): int
    {
        $count = $this->options->count;
        return match ($this->options->scenario) {
            'retry' => $count,
            'hot-account' => $count - intdiv($count, 2),
            default => 0,
        };
    }

    /** Expected [total, reserved] in minor units, keyed by account owner.
     * @return array<string, array{int, int}>
     */
    public function balances(Phase $phase): array
    {
        $count = $this->options->count;
        $seed = $phase === Phase::Seed;
        $a = $this->prefix . 'a0';
        $b = $this->prefix . 'b0';
        switch ($this->options->scenario) {
            case 'retry':
                return [];
            case 'hot-account':
                $amount = match ($phase) {
                    Phase::Seed => intdiv($count, 2),
                    Phase::Main => 0,
                    default => 1,
                };
                return [$a => [$amount, 0]];
            case 'transfers':
                $delta = $seed ? 0 : $count % 2;
                return [$a => [$count - $delta, 0], $b => [$count + $delta, 0]];
        }

        // Round-robin assigns one extra block to each of the first remainder groups.
        $balances = [];
        for ($i = 0; $i < $this->groups; ++$i) {
            $blocks = intdiv($this->blocks, $this->groups) + (int)($i < $this->blocks % $this->groups);
            $owner = $this->prefix . "a$i";
            if ($this->options->scenario === 'mixed') {
                [$left, $right, $reserved] = match ($phase) {
                    Phase::Seed => [4, 4, 0],
                    Phase::Main => [7, 7, 1],
                    Phase::Close => [6, 7, 0],
                    default => throw new InvalidArgumentException('Invalid mixed phase'),
                };
                $balances[$owner] = [$left * $blocks, $reserved * $blocks];
                $balances[$this->prefix . "b$i"] = [$right * $blocks, $reserved * $blocks];
            } else {
                $funded = $seed || $this->options->scenario === 'throughput';
                $balances[$owner] = [$funded ? $blocks : 0, 0];
            }
        }
        return $balances;
    }

    /** Each yield represents one physical send, including all replays.
     * @return Generator<int, BalanceOperationDto>
     */
    public function commands(Phase $phase, string $rejectedId = ''): Generator
    {
        switch ($phase) {
            case Phase::Seed:
                foreach ($this->balances($phase) as $user => [$amount]) {
                    $key = 'seed-' . substr($user, strlen($this->prefix));
                    yield $this->command($key, OperationType::Credit, $user, $amount);
                }
                return;
            case Phase::Control:
                yield $this->command('control', OperationType::Credit, $this->prefix . 'a0', 1);
                return;
            case Phase::Repeat:
                if ($rejectedId === '') {
                    throw new InvalidArgumentException('Missing rejected debit ID');
                }
                $key = substr($rejectedId, strlen($this->prefix));
                yield $this->command($key, OperationType::Debit, $this->prefix . 'a0', 1);
                return;
            case Phase::Copies:
                // The first two sends per ID already completed in the main phase.
                for ($pass = 2; $pass < Options::DUPLICATE_SENDS; ++$pass) {
                    for ($i = 0; $i < $this->blocks; ++$i) {
                        yield $this->duplicateDebit($i);
                    }
                }
                return;
            case Phase::Close:
                for ($i = 0; $i < $this->blocks; ++$i) {
                    yield $this->command("close-a$i", OperationType::Confirm, hold: "ha$i");
                    yield $this->command("close-b$i", OperationType::Cancel, hold: "hb$i");
                }
                return;
            case Phase::Main:
                yield from $this->mainCommands();
        }
    }

    /** @return Generator<int, BalanceOperationDto> */
    private function mainCommands(): Generator
    {
        for ($i = 0; $i < $this->blocks; ++$i) {
            $pair = $i % $this->groups;
            $a = $this->prefix . "a$pair";
            $b = $this->prefix . "b$pair";
            $key = "op-$i";
            switch ($this->options->scenario) {
                case 'throughput':
                    yield $this->command($key, OperationType::Credit, $a, 1);
                    break;
                case 'hot-account':
                    yield $this->command($key, OperationType::Debit, $this->prefix . 'a0', 1);
                    break;
                case 'transfers':
                    $from = $this->prefix . ($i % 2 ? 'b0' : 'a0');
                    $to = $this->prefix . ($i % 2 ? 'a0' : 'b0');
                    yield $this->command($key, OperationType::Transfer, $from, 1, $to);
                    break;
                case 'retry':
                    yield $this->command($key, OperationType::Confirm, hold: "h$i");
                    break;
                case 'duplicates':
                    $debit = $this->duplicateDebit($i);
                    yield $debit;
                    yield $debit;
                    break;
                case 'mixed':
                    yield $this->command("$key-ca", OperationType::Credit, $a, 5);
                    yield $this->command("$key-cb", OperationType::Credit, $b, 5);
                    $debit = $this->command("$key-da", OperationType::Debit, $a, 2);
                    yield $debit;
                    yield $debit;
                    yield $this->command("$key-db", OperationType::Debit, $b, 2);
                    yield $this->command("$key-ta", OperationType::Transfer, $a, 1, $b);
                    yield $this->command("$key-tb", OperationType::Transfer, $b, 1, $a);
                    yield $this->command("$key-ra", OperationType::Reserve, $a, 1, hold: "ha$i");
                    yield $this->command("$key-rb", OperationType::Reserve, $b, 1, hold: "hb$i");
            }
        }
    }

    private function duplicateDebit(int $index): BalanceOperationDto
    {
        $user = $this->prefix . 'a' . ($index % $this->groups);
        return $this->command("op-$index", OperationType::Debit, $user, 1);
    }

    private function command(
        string $key,
        OperationType $type,
        ?string $user = null,
        ?int $amount = null,
        ?string $recipient = null,
        ?string $hold = null,
    ): BalanceOperationDto {
        return new BalanceOperationDto(
            $this->prefix . $key,
            $type,
            $user,
            $recipient,
            $user === null ? null : 'EUR',
            $amount,
            $hold === null ? null : $this->prefix . $hold,
        );
    }
}
