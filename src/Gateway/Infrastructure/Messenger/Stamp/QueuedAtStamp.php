<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Stamp;

use Symfony\Component\Messenger\Stamp\StampInterface;

final readonly class QueuedAtStamp implements StampInterface
{
    public function __construct(public int $timestamp)
    {
    }
}
