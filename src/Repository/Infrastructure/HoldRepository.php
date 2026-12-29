<?php

declare(strict_types=1);

namespace App\Repository\Infrastructure;

use App\Entity\Hold;
use App\Repository\Contract\HoldRepositoryInterface;
use App\ValueObject\Identifier;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\ORMInvalidArgumentException;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Hold> */
final class HoldRepository extends ServiceEntityRepository implements HoldRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Hold::class);
    }

    public function add(Hold $hold): void
    {
        $this->getEntityManager()->persist($hold);
    }

    public function exists(Identifier $holdId): bool
    {
        return $this->find($holdId->value) !== null;
    }

    /** @throws ORMException|ORMInvalidArgumentException */
    public function findWithAccountForUpdate(Identifier $holdId): ?Hold
    {
        $hold = $this->find($holdId->value);
        if ($hold === null) {
            return null;
        }

        // The account link is immutable. Refresh both rows after waiting for the locks.
        $entityManager = $this->getEntityManager();
        $entityManager->refresh($hold->account(), LockMode::PESSIMISTIC_WRITE);
        $entityManager->refresh($hold, LockMode::PESSIMISTIC_WRITE);

        return $hold;
    }
}
