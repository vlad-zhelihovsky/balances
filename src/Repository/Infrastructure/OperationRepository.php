<?php

declare(strict_types=1);

namespace App\Repository\Infrastructure;

use App\Entity\Operation;
use App\Enum\OperationStatus;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Repository\Contract\OperationRepositoryInterface;
use App\Repository\Contract\OperationStatisticsInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Operation> */
final class OperationRepository extends ServiceEntityRepository implements OperationRepositoryInterface, OperationStatisticsInterface
{
    private const string OPERATION_ID = 'operationId';
    private const string STATUS = 'status';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Operation::class);
    }

    /** @throws UniqueConstraintViolationException */
    public function register(Operation $operation): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->persist($operation);
        // Check operationId before locking accounts. The outer transaction commits later.
        $entityManager->flush();
    }

    /** @throws InfrastructureException */
    public function findByOperationId(string $operationId): Operation
    {
        return $this->findOneBy([self::OPERATION_ID => $operationId]) ?? throw new InfrastructureException(ErrorKey::OperationNotFound);
    }

    public function countRejected(): int
    {
        return $this->count([self::STATUS => OperationStatus::Rejected]);
    }
}
