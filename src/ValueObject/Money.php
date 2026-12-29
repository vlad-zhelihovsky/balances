<?php

declare(strict_types=1);

namespace App\ValueObject;

use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use const PHP_INT_MAX;

final readonly class Money
{
    /**
     * @param int $amountInMinorUnits Amount in minor currency units.
     * @throws BusinessException
     */
    public function __construct(public CurrencyCode $currency, public int $amountInMinorUnits)
    {
        if ($amountInMinorUnits < 0) {
            throw new BusinessException(ErrorKey::InvalidAmount);
        }
    }

    /** @throws BusinessException */
    public function add(self $other): self
    {
        $this->assertSameCurrency($other);
        if ($other->amountInMinorUnits > PHP_INT_MAX - $this->amountInMinorUnits) {
            throw new BusinessException(ErrorKey::BalanceOverflow);
        }

        return new self($this->currency, $this->amountInMinorUnits + $other->amountInMinorUnits);
    }

    /** @throws BusinessException */
    public function subtract(self $other): self
    {
        if ($other->isGreaterThan($this)) {
            throw new BusinessException(ErrorKey::InsufficientFunds);
        }

        return new self($this->currency, $this->amountInMinorUnits - $other->amountInMinorUnits);
    }

    /** @throws BusinessException */
    public function isGreaterThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amountInMinorUnits > $other->amountInMinorUnits;
    }

    /** @throws BusinessException */
    private function assertSameCurrency(self $other): void
    {
        if ($this->currency->value !== $other->currency->value) {
            throw new BusinessException(ErrorKey::CurrencyMismatch);
        }
    }
}
