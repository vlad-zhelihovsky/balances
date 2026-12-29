<?php

declare(strict_types=1);

namespace App\Tests\Load;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Messenger\Retry\CommandRetryStrategy;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology as Topology;
use Doctrine\DBAL\Exception;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;
use Symfony\Component\Process\Process;
use function array_diff_key;
use function array_keys;
use function array_slice;
use function array_sum;
use function count;
use function file;
use function file_get_contents;
use function hrtime;
use function is_file;
use function json_encode;
use function max;
use function printf;
use function str_starts_with;
use function strlen;
use function unlink;
use const PHP_BINARY;

final class Coordinator
{
    private const int PROCESSING_TIMEOUT = 300;

    /** @var array<string, BalanceOperationDto> */
    private array $commands = [];
    /** @var array<string, BalanceEventDto> */
    private array $events = [];
    /** @var array<string, int> First delivery times for the current phase only. */
    private array $received = [];
    /** @var array<string, int> */
    private array $errors = [];
    private int $redeliveries = 0;
    private string $rejectedId = '';
    private int $peakCommands = 0;
    private int $peakOutbox = 0;
    private float $peakAge = 0;

    public function __construct(
        private readonly Ledger $ledger,
        private readonly RabbitMqConnection $connection,
        private readonly EventValidator $validator,
    ) {
    }

    /** @throws Exception|InfrastructureException */
    public function run(Scenario $plan): void
    {
        $options = $plan->options;
        echo "run=$plan->id scenario=$options->scenario workers=$options->workers publishers=$options->publishers rate=$options->rate\n";
        if ($options->rate === 0) {
            echo "Burst mode: latency includes time waiting in queues.\n";
        }
        $metrics = new Metrics();
        try {
            $channel = $this->connection->getOrOpenChannel();
            $channel->basic_qos(0, 100, false);
            $channel->basic_consume(
                Topology::AUDIT,
                no_ack: false,
                callback: fn (AMQPMessage $message) => $this->receive($message, $options),
            );
            foreach ($plan->phases() as $phase) {
                $this->runPhase($plan, $phase, $channel, $phase->measured() ? $metrics : new Metrics());
            }
            Ledger::check('physical sends', $options->physical, $metrics->sent);
            Ledger::check('unique results', $options->count, count($metrics->latencies));
            Ledger::check('rejections', $plan->expectedRejections(), array_sum($this->errors));
            $this->report($metrics, $options);
        } finally {
            $this->connection->disconnect();
        }
    }

    /** @throws InfrastructureException */
    private function receive(AMQPMessage $message, Options $options): void
    {
        $now = hrtime(true);
        $event = $this->validator->validate($message->body, $options, $this->commands);
        $id = $event->eventId;
        $error = $event->error?->value;
        if (isset($this->events[$id])) {
            // The payload already matched the command. A replay must also keep its outcome.
            Ledger::check("replay $id", $this->events[$id]->error?->value, $error);
            ++$this->redeliveries;
        } else {
            $this->events[$id] = $event;
            $this->received[$id] = $now;
            if ($error !== null) {
                $this->rejectedId = $id;
                $this->errors[$error] = ($this->errors[$error] ?? 0) + 1;
            }
        }
        $message->ack();
    }

    /** @throws Exception */
    private function runPhase(Scenario $plan, Phase $phase, AMQPChannel $channel, Metrics $metrics): void
    {
        $this->received = [];
        $sends = 0;
        foreach ($plan->commands($phase, $this->rejectedId) as $command) {
            $id = $command->operationId;
            if (isset($this->commands[$id]) && $this->commands[$id] != $command) {
                throw new RuntimeException("Conflicting command $id");
            }
            $this->commands[$id] = $command;
            ++$sends;
        }

        $path = "/tmp/$plan->id-$phase->value";
        $sender = $this->senderProcess($plan, $phase, $path);
        $rate = $phase->measured() ? $plan->options->rate : 0;
        $timeout = self::PROCESSING_TIMEOUT + ($rate ? $sends / $rate : 0);
        $started = hrtime(true);
        $deadline = $started + (int)($timeout * 1e9);
        try {
            $sender->start();
            $this->awaitResults($channel, $sender, $deadline, $phase, $path);
            $metrics->drain += hrtime(true) - $started;
            $before = $metrics->sent;
            $metrics->record($path, $this->received, $phase->replayOnly());
            Ledger::check("$phase->value sends", $sends, $metrics->sent - $before);
            $verified = $this->ledger->verify($this->events, $plan->balances($phase));
            echo "$phase->value sends=$sends events=" . count($this->received) . ' verified';
            foreach ($verified as $field => $value) {
                echo " $field=$value";
            }
            echo "\n";
        } finally {
            $sender->stop();
            foreach ([$path, $path . '.ack'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    private function senderProcess(Scenario $plan, Phase $phase, string $path): Process
    {
        $options = $plan->options;
        return new Process([
            PHP_BINARY, 'bin/console', 'balances:load', $plan->id, $options->scenario,
            (string)$options->count, (string)$options->rate, (string)$options->workers, (string)$options->publishers,
            '--send=' . $phase->value, '--rejected=' . $this->rejectedId,
        ], env: ['LOAD_JOURNAL' => $path], timeout: null);
    }

    /** @throws Exception */
    private function awaitResults(AMQPChannel $channel, Process $sender, int $deadline, Phase $phase, string $path): void
    {
        $nextSample = 0;
        $depth = 0;
        while (true) {
            $now = hrtime(true);
            if ($now >= $deadline) {
                $this->timeout($phase, $path, $depth);
            }
            $running = $sender->isRunning();
            $sender->clearOutput();
            if (!$running && !$sender->isSuccessful()) {
                throw new RuntimeException("$phase->value sender exited " . $sender->getExitCode() . ': ' . $sender->getErrorOutput());
            }
            if (strlen($sender->getErrorOutput()) > 8192) {
                $sender->clearErrorOutput();
            }

            $complete = !$running && count($this->events) === count($this->commands);
            if ($now >= $nextSample || $complete) {
                $depth = $this->sampleQueues($channel);
                if ($complete && $depth === 0) {
                    return;
                }
                $nextSample = $now + 1_000_000_000;
            }
            try {
                $channel->wait(null, false, 0.05);
            } catch (AMQPTimeoutException) {
                $channel->getConnection()?->checkHeartBeat();
            }
        }
    }

    /** @throws Exception */
    private function sampleQueues(AMQPChannel $channel): int
    {
        $stats = $this->ledger->findQueueStats();
        Ledger::check('failed', 0, $stats['failed']);
        $this->peakOutbox = max($this->peakOutbox, $stats['pending']);
        $this->peakAge = max($this->peakAge, $stats['age']);

        $queues = [Topology::COMMANDS, Topology::AUDIT];
        foreach (CommandRetryStrategy::DELAYS_MS as $delay) {
            $queues[] = Topology::RETRY_QUEUE_PREFIX . $delay;
        }
        $depth = $stats['pending'];
        foreach ($queues as $queue) {
            $ready = $channel->queue_declare($queue, true)[1] ?? throw new RuntimeException("Unavailable queue $queue");
            $depth += $ready;
            if ($queue === Topology::COMMANDS) {
                $this->peakCommands = max($this->peakCommands, $ready);
            }
        }
        return $depth;
    }

    /** @throws Exception */
    private function timeout(Phase $phase, string $path, int $depth): never
    {
        $missing = array_diff_key($this->commands, $this->events);
        $journal = is_file($path) ? file($path) ?: [] : [];
        $sent = count($journal);
        if ($sent && str_starts_with($journal[$sent - 1], '!')) {
            --$sent;
        }
        $ack = is_file($path . '.ack') ? (int)file_get_contents($path . '.ack') : 0;
        throw new RuntimeException(
            "$phase->value sent=$sent ACK=$ack missing=" . count($missing)
            . ' IDs=' . json_encode(array_slice(array_keys($missing), 0, 5))
            . " pending=$depth " . json_encode($this->ledger->findQueueStats())
        );
    }

    private function report(Metrics $metrics, Options $options): void
    {
        $seconds = $metrics->duration / 1e9;
        $speed = $metrics->sent * 1e9 / $metrics->publishing;
        printf(
            "sent=%d ACK=%d copies=%d operations=%d events=%d redeliveries=%d success=%d errors=%s\n",
            $metrics->sent,
            $metrics->sent,
            $metrics->sent - $options->count,
            $options->count,
            count($metrics->latencies),
            $this->redeliveries,
            $options->count - array_sum($this->errors),
            json_encode($this->errors)
        );
        printf(
            "seconds=%.3f ops/s=%.2f sends/s=%.2f target_gap=%.2f tail=%.3f drain=%.3f\n",
            $seconds,
            $options->count / $seconds,
            $speed,
            $options->rate ? $options->rate - $speed : 0,
            ($metrics->duration - $metrics->publishing) / 1e9,
            $metrics->drain / 1e9
        );
        printf("p50=%.3f p95=%.3f p99=%.3f max=%.3f ms\n", ...$metrics->percentiles());
        echo "sampled peaks commands=$this->peakCommands outbox=$this->peakOutbox age=$this->peakAge failed=0\n";
    }
}
