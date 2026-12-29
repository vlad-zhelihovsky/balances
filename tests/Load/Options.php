<?php

declare(strict_types=1);

namespace App\Tests\Load;

use InvalidArgumentException;
use function array_map;
use function in_array;
use function intdiv;
use function min;
use function preg_match;

final readonly class Options
{
    public const int DUPLICATE_SENDS = 10;

    public int $physical;

    public function __construct(
        public string $scenario,
        public int $count,
        public int $rate,
        public int $workers,
        public int $publishers,
    ) {
        $this->physical = match ($scenario) {
            'duplicates' => self::DUPLICATE_SENDS * $count,
            'mixed' => $count + intdiv($count, 10),
            'throughput', 'hot-account', 'transfers', 'retry' => $count,
            default => throw new InvalidArgumentException('scenario: mixed throughput transfers hot-account duplicates retry'),
        };
        if ($count < 1 || $count > 100000 || ($scenario === 'mixed' && $count % 10)
            || (in_array($scenario, ['hot-account', 'transfers'], true) && $count < 2)
            || ($scenario === 'retry' && $count > 1000) || $this->physical > 100000) {
            throw new InvalidArgumentException('count: 1..100000, mixed multiple of 10, transfers/hot-account >=2, retry <=1000, physical <=100000');
        }
        if ($rate < 0 || $rate > 10000 || min($workers, $publishers) < 1) {
            throw new InvalidArgumentException('rate: 0..10000, replicas: positive integers');
        }
    }

    public static function parse(string $scenario, string ...$values): self
    {
        foreach ($values as $value) {
            if (!preg_match('/^[0-9]+$/D', $value) || (int)$value > 2147483647) {
                throw new InvalidArgumentException('count, rate and replicas must be nonnegative integers');
            }
        }
        return new self($scenario, ...array_map('intval', $values));
    }
}
