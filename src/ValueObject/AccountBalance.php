<?php

declare(strict_types=1);

namespace App\ValueObject;

use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;

final readonly class AccountBalance
{
    /** @throws BusinessException */
    public function __construct(
        public Money $totalBalance,
        public Money $reservedBalance,
    ) {
        if ($reservedBalance->isGreaterThan($totalBalance)) {
            throw new BusinessException(ErrorKey::InsufficientFunds);
        }
    }

    /** @throws BusinessException */
    public function availableBalance(): Money
    {
        return $this->totalBalance->subtract($this->reservedBalance);
    }

    /** @throws BusinessException */
    public function credit(Money $amount): self
    {
        return new self($this->totalBalance->add($amount), $this->reservedBalance);
    }
}
