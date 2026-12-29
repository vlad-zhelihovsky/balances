<?php

declare(strict_types=1);

namespace App\Repository\Contract;

use App\Entity\Operation;
use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

interface OperationRepositoryInterface
{
    /** @throws UniqueConstraintViolationException */
    public function register(Operation $operation): void;

    /** @throws InfrastructureException */
    public function findByOperationId(string $operationId): Operation;
}
