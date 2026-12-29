<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\RabbitMq;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use RuntimeException;
use function array_keys;
use function count;
use function hrtime;
use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function ksort;
use function sprintf;
use function usleep;
use const JSON_THROW_ON_ERROR;

/** Observe a private copy of events without consuming the shared audit queue. */
final readonly class DemoEventProbe
{
    private const string OPERATION_ID = 'operationId';
    private const int TIMEOUT_NS = 20_000_000_000;
    private const int POLL_US = 50_000;
    private const string TIMEOUT = 'Timed out waiting for balance.events [%s]. Check make status and make logs.';
    private const string DUPLICATE = 'Unexpected second event for %s.';
    private const string MISMATCH = 'Event %s expected %s, got %s';
    private const string NO_QUEUE = 'Cannot create demo event subscription.';

    public function __construct(
        private RabbitMqConnection $subscriber,
        private MessagePublisherInterface $publisher,
        private BalanceMessageCodec $codec,
    ) {
    }

    /** @throws InfrastructureException|AMQPExceptionInterface|JsonException|RuntimeException */
    public function publishAndWait(string $body): void
    {
        $this->publishBatchesAndVerifyEvents([[$this->codec->decodeCommand($body)]], []);
    }

    /**
     * Wait for each batch before submitting dependent commands. A replay has no new event.
     *
     * @param list<list<BalanceOperationDto>> $batches
     * @param array<string,ErrorKey> $rejections
     * @throws InfrastructureException|AMQPExceptionInterface|JsonException|RuntimeException
     */
    public function publishBatchesAndVerifyEvents(array $batches, array $rejections, int $timeoutNs = self::TIMEOUT_NS): int
    {
        $channel = $this->subscriber->getOrOpenChannel();
        $queue = $channel->queue_declare(exclusive: true)[0] ?? null;
        if (!is_string($queue)) {
            throw new RuntimeException(self::NO_QUEUE);
        }
        $seen = [];
        $deadline = hrtime(true) + $timeoutNs;
        try {
            $channel->queue_bind($queue, RabbitMqTopology::EVENTS);
            foreach ($batches as $batch) {
                $pending = $this->publishBatch($batch, $rejections, $seen);
                $seen = $this->awaitEvents($channel, $queue, $pending, $seen, $deadline);
            }
        } finally {
            $channel->queue_delete($queue);
        }

        return count($seen);
    }

    /**
     * @param list<BalanceOperationDto> $batch
     * @param array<string,ErrorKey> $rejections
     * @param array<string,true> $seen
     * @return array<string,BalanceEventDto>
     * @throws InfrastructureException
     */
    private function publishBatch(array $batch, array $rejections, array $seen): array
    {
        $pending = [];
        foreach ($batch as $command) {
            $id = $command->operationId;
            if (!isset($seen[$id])) {
                $pending[$id] = new BalanceEventDto($id, $command, $rejections[$id] ?? null);
            }
            $this->publisher->publishAndWaitForConfirmation(
                $this->codec->encodeCommand($command),
                RabbitMqTopology::DEFAULT_EXCHANGE,
                RabbitMqTopology::COMMANDS,
            );
        }

        return $pending;
    }

    /**
     * @param array<string,BalanceEventDto> $pending
     * @param array<string,true> $seen
     * @return array<string,true>
     * @throws InfrastructureException|AMQPExceptionInterface|JsonException|RuntimeException
     */
    private function awaitEvents(AMQPChannel $channel, string $queue, array $pending, array $seen, int $deadline): array
    {
        while (hrtime(true) < $deadline) {
            $delivery = $channel->basic_get($queue, true);
            if ($delivery === null) {
                if ($pending === []) {
                    return $seen;
                }
                usleep(self::POLL_US);
                continue;
            }

            $event = json_decode($delivery->getBody(), true);
            $id = is_array($event) ? ($event[self::OPERATION_ID] ?? null) : null;
            if (!is_string($id)) {
                continue;
            }
            if (isset($seen[$id])) {
                throw new RuntimeException(sprintf(self::DUPLICATE, $id));
            }
            if (!isset($pending[$id])) {
                continue;
            }

            $body = $this->codec->encodeEvent($pending[$id]);
            /** @var array<string,mixed> $expected */
            $expected = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            ksort($expected);
            ksort($event);
            if ($event !== $expected) {
                throw new RuntimeException(sprintf(self::MISMATCH, $id, $body, $delivery->getBody()));
            }
            unset($pending[$id]);
            $seen[$id] = true;
        }

        throw new RuntimeException(sprintf(self::TIMEOUT, implode(', ', array_keys($pending))));
    }
}
