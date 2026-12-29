<?php

declare(strict_types=1);

namespace App\Entrypoint\Command\Example;

use App\Dto\Message\BalanceOperationDto;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;
use function array_sum;
use function fclose;
use function fgets;
use function filesize;
use function fopen;
use function fseek;
use function is_array;
use function is_readable;
use function is_string;
use function json_decode;
use function ksort;
use function sprintf;
use function str_starts_with;

#[When(env: 'demo')]
final readonly class DemoActivity
{
    private const string TITLE = 'Activity by container';
    private const string INCOMPLETE = '<comment>Incomplete activity data. Check make logs.</comment>';
    private const string WORKER = '  worker     %-12s  %3d commands';
    private const string PUBLISHER = '  publisher  %-12s  %3d result events';

    public function __construct(
        #[Autowire(service: 'monolog.handler.file')]
        private StreamHandler $log,
    ) {
    }

    public function logOffset(): int
    {
        $path = (string) $this->log->getUrl();

        return is_readable($path) ? (int) filesize($path) : 0;
    }

    /** @return list<string> */
    public function report(string $run, int $offset, int $deliveries, int $operations): array
    {
        // Diagnostics must not turn a verified operation into a failed demo.
        $stream = @fopen((string) $this->log->getUrl(), 'rb');
        if ($stream === false) {
            return [self::INCOMPLETE];
        }
        fseek($stream, $offset);
        $commands = $events = [];
        while (($line = fgets($stream)) !== false) {
            $record = json_decode($line, true);
            if (!is_array($record) || !is_array($record['extra'] ?? null) || !is_array($record['context'] ?? null)) {
                continue;
            }
            $host = $record['extra']['hostname'] ?? null;
            $context = $record['context'];
            if (!is_string($host) || ($record['level'] ?? null) !== Level::Info->value) {
                continue;
            }

            $command = ($context['class'] ?? null) === BalanceOperationDto::class;
            $id = $command ? ($context['message_id'] ?? null) : ($context['operationId'] ?? null);
            if (!is_string($id) || !str_starts_with($id, $run . '-')) {
                continue;
            }
            if ($command) {
                $commands[$host] = ($commands[$host] ?? 0) + 1;
            } elseif (isset($context['eventId'])) {
                $events[$host] = ($events[$host] ?? 0) + 1;
            }
        }
        fclose($stream);

        $lines = ['', self::TITLE];
        ksort($commands);
        ksort($events);
        foreach ($commands as $host => $count) {
            $lines[] = sprintf(self::WORKER, $host, $count);
        }
        foreach ($events as $host => $count) {
            $lines[] = sprintf(self::PUBLISHER, $host, $count);
        }
        if (array_sum($commands) !== $deliveries || array_sum($events) !== $operations) {
            $lines[] = self::INCOMPLETE;
        }

        return $lines;
    }
}
