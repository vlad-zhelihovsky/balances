<?php

declare(strict_types=1);

namespace App\Repository\Contract;

use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;

interface FailedMessageReaderInterface
{
    /**
     * @return iterable<int>
     * @throws Exception|InfrastructureException
     */
    public function findFailedIds(): iterable;
}
