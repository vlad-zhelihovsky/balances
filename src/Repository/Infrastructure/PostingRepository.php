<?php

declare(strict_types=1);

namespace App\Repository\Infrastructure;

use App\Entity\Posting;
use App\Repository\Contract\PostingRepositoryInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Posting> */
final class PostingRepository extends ServiceEntityRepository implements PostingRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Posting::class);
    }

    public function add(Posting $posting): void
    {
        $this->getEntityManager()->persist($posting);
    }
}
