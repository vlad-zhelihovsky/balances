<?php

declare(strict_types=1);

namespace App\Repository\Contract;

use Doctrine\DBAL\Exception;

interface DemoResultRepositoryInterface
{
    /**
     * @return array{int, int}|null Total and reserved amounts in minor currency units.
     * @throws Exception
     */
    public function findBalance(string $userId, string $currency): ?array;

    /**
     * @return array{string, ?string, list<int>}|null Status, error code and signed postings in ascending order.
     * @throws Exception
     */
    public function findOperation(string $operationId): ?array;

    /** @throws Exception */
    public function findHoldStatus(string $holdId): ?string;
}
