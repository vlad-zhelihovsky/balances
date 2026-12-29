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

    /** @throws BusinessException */
    public function debit(Money $amount): self
    {
        $this->assertAvailable($amount);

        return new self($this->totalBalance->subtract($amount), $this->reservedBalance);
    }

    /** @throws BusinessException */
    public function reserve(Money $amount): self
    {
        $this->assertAvailable($amount);

        return new self($this->totalBalance, $this->reservedBalance->add($amount));
    }

    /** @throws BusinessException */
    public function debitReservedFunds(Money $amount): self
    {
        return new self(
            $this->totalBalance->subtract($amount),
            $this->reservedBalance->subtract($amount),
        );
    }

    /** @throws BusinessException */
    public function releaseReservedFunds(Money $amount): self
    {
        return new self($this->totalBalance, $this->reservedBalance->subtract($amount));
    }

    /** @throws BusinessException */
    private function assertAvailable(Money $amount): void
    {
        if ($amount->isGreaterThan($this->availableBalance())) {
            throw new BusinessException(ErrorKey::InsufficientFunds);
        }
    }
}
