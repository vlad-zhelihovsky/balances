<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\Infrastructure\PostingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PostingRepository::class)]
#[ORM\Table(schema: 'business')]
#[ORM\UniqueConstraint(name: 'uq_posting_operation_account', columns: ['operation_id', 'account_id'])]
#[ORM\Index(name: 'idx_posting_account', columns: ['account_id'])]
class Posting
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Operation $operation,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Account $account,
        /** Amount in minor currency units. */
        #[ORM\Column(type: Types::BIGINT)]
        private readonly int $amount,
    ) {
    }

    public function operation(): Operation
    {
        return $this->operation;
    }

    public function account(): Account
    {
        return $this->account;
    }

    public function amount(): int
    {
        return $this->amount;
    }
}
