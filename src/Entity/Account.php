<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\Infrastructure\AccountRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AccountRepository::class)]
#[ORM\Table(schema: 'business')]
#[ORM\UniqueConstraint(name: self::UNIQUE_OWNER, columns: ['user_id', 'currency'])]
class Account
{
    public const string UNIQUE_OWNER = 'uniq_account_user_currency';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $userId;

    #[ORM\Column(length: 3)]
    private string $currency;

    /** Total in minor currency units, including reserved funds. */
    #[ORM\Column(type: Types::BIGINT)]
    private int $totalBalance = 0;

    /** Reserved funds in minor currency units. */
    #[ORM\Column(type: Types::BIGINT)]
    private int $reservedBalance = 0;

    public function __construct(string $userId, string $currency)
    {
        $this->userId = $userId;
        $this->currency = $currency;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function totalBalance(): int
    {
        return $this->totalBalance;
    }

    public function reservedBalance(): int
    {
        return $this->reservedBalance;
    }

    /** Both values are expressed in minor currency units. */
    public function updateBalance(int $totalBalance, int $reservedBalance): void
    {
        $this->totalBalance = $totalBalance;
        $this->reservedBalance = $reservedBalance;
    }
}
