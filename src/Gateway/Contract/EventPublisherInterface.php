<?php

declare(strict_types=1);

namespace App\Gateway\Contract;

use App\Dto\Message\BalanceEventDto;
use App\Exception\Infrastructure\InfrastructureException;

interface EventPublisherInterface
{
    /** @throws InfrastructureException */
    public function publishOperationResult(BalanceEventDto $event): void;
}
