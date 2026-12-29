<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\HoldStatus;
use App\Repository\Infrastructure\HoldRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: HoldRepository::class)]
#[ORM\Table(schema: 'business')]
#[ORM\Index(name: 'idx_hold_account', columns: ['account_id'])]
#[ORM\Index(name: 'idx_hold_creation', columns: ['creation_id'])]
#[ORM\Index(name: 'idx_hold_completion', columns: ['completion_id'])]
#[ORM\Index(name: 'idx_hold_status', columns: ['status', 'account_id'])]
class Hold
{
    public const string UNIQUE_ID = 'pk_hold';

    #[ORM\Id]
    #[ORM\Column(type: Types::TEXT)]
    private string $holdId;

    /** Amount in minor currency units. */
    #[ORM\Column(type: Types::BIGINT)]
    private int $amount;

    #[ORM\Column(length: 16)]
    private HoldStatus $status = HoldStatus::Active;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn]
    private ?Operation $completion = null;

    public function __construct(
        string $holdId,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Account $account,
        int $amount,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Operation $creation,
    ) {
        $this->holdId = $holdId;
        $this->amount = $amount;
    }

    public function holdId(): string
    {
        return $this->holdId;
    }

    public function creation(): Operation
    {
        return $this->creation;
    }

    public function completion(): ?Operation
    {
        return $this->completion;
    }

    public function account(): Account
    {
        return $this->account;
    }

    public function status(): HoldStatus
    {
        return $this->status;
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function updateCompletion(HoldStatus $status, Operation $completion): void
    {
        $this->status = $status;
        $this->completion = $completion;
    }
}
