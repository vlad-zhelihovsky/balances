<?php

declare(strict_types=1);

namespace App\Repository\Contract;

use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;

interface QueueStatisticsInterface
{
    /**
     * @return array{outbox: int, failed: int, oldest_seconds: int}
     * @throws Exception|InfrastructureException
     */
    public function findStatistics(): array;
}
