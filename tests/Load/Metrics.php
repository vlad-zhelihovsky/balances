<?php

declare(strict_types=1);

namespace App\Tests\Load;

use RuntimeException;
use function array_map;
use function count;
use function explode;
use function fclose;
use function fgets;
use function fopen;
use function intdiv;
use function max;
use function sort;
use function trim;
use const SORT_NUMERIC;

final class Metrics
{
    public int $sent = 0;
    public int $duration = 0;
    public int $publishing = 0;
    public int $drain = 0;
    /** @var list<int> */
    public array $latencies = [];

    /** @param array<string,int> $received */
    public function record(string $file, array $received, bool $copies): void
    {
        $first = $last = $count = 0;
        $seen = [];
        $stream = fopen($file, 'r');
        if (!$stream) {
            throw new RuntimeException('Missing journal');
        }
        try {
            while (($line = fgets($stream)) !== false) {
                $fields = explode(' ', trim($line));
                if ($fields[0] === '!') {
                    if ((int)$fields[1] !== $count || (int)$fields[2] !== $count || !$count) {
                        throw new RuntimeException('Incorrect ACK count');
                    }
                    $end = (int)$fields[3];
                    break;
                }
                [$id, $time] = $fields;
                ++$count;
                $first = $first ?: (int)$time;
                if ($copies || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $latency = ($received[$id] ?? 0) - (int)$time;
                if ($latency < 0) {
                    throw new RuntimeException("Missing or negative latency $id");
                }
                $this->latencies[] = $latency;
                $last = max($last, $received[$id]);
            }
        } finally {
            fclose($stream);
        }
        if (!isset($end) || $end <= $first || count($seen) !== count($received)) {
            throw new RuntimeException('Incomplete phase');
        }
        $this->sent += $count;
        $this->publishing += $end - $first;
        $this->duration += max($last, $end) - $first;
    }

    /** @return list<float> */
    public function percentiles(): array
    {
        sort($this->latencies, SORT_NUMERIC);
        $n = count($this->latencies);
        if (!$n) {
            throw new RuntimeException('Empty sample');
        }
        return array_map(fn (int $p): float => $this->latencies[intdiv($p * $n + 99, 100) - 1] / 1e6, [50, 95, 99, 100]);
    }
}
