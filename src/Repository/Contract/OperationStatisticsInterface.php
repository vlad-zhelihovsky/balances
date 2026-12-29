<?php

declare(strict_types=1);

namespace App\Repository\Contract;

interface OperationStatisticsInterface
{
    public function countRejected(): int;
}
