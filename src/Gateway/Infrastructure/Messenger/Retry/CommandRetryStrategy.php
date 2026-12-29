<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Retry;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Throwable;

final class CommandRetryStrategy implements RetryStrategyInterface
{
    // Each delay has a dedicated RabbitMQ queue with the same TTL.
    public const array DELAYS_MS = [250, 500, 1000];

    public function isRetryable(Envelope $message, ?Throwable $throwable = null): bool
    {
        return $this->getWaitingTime($message) > 0;
    }

    public function getWaitingTime(Envelope $message, ?Throwable $throwable = null): int
    {
        return self::DELAYS_MS[RedeliveryStamp::getRetryCountFromEnvelope($message)] ?? 0;
    }
}
