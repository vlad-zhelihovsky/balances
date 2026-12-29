<?php

declare(strict_types=1);

namespace App\Tests\Load;

use App\Gateway\Infrastructure\Messenger\Retry\CommandRetryStrategy;
use RuntimeException;
use function array_map;
use function array_slice;
use function array_sum;
use function count;
use function fgets;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function ksort;
use const PHP_EOL;
use const STDIN;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$attempts = [];
while (($line = fgets(STDIN)) !== false) {
    $record = json_decode($line, true);
    $context = is_array($record) ? $record['context'] ?? [] : [];
    if (!is_array($context) || !isset($context['delay']) || !is_string($context['message_id'] ?? null) || !is_int($context['retryCount'] ?? null)) {
        continue;
    }
    $id = $context['message_id'];
    $number = $context['retryCount'];
    if (isset($attempts[$id][$number])) {
        throw new RuntimeException("Duplicate retry $id #$number");
    }
    $attempts[$id][$number] = $context['delay'];
}
$plan = new Scenario($argv[1], Options::parse(...array_slice($argv, 2)));
Ledger::check('retry IDs', $plan->options->count, count($attempts));
$expected = [];
foreach (CommandRetryStrategy::DELAYS_MS as $index => $delay) {
    $expected[$index + 1] = $delay;
}
foreach ($plan->commands(Phase::Main) as $command) {
    $id = $command->operationId;
    $actual = $attempts[$id] ?? [];
    ksort($actual);
    Ledger::check($id, $expected, $actual);
}
echo 'automatic retries=' . array_sum(array_map('count', $attempts)) . PHP_EOL;
