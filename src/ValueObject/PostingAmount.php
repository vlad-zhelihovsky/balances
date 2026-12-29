<?php

declare(strict_types=1);

namespace App\ValueObject;

use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;

final readonly class PostingAmount
{
    /** @throws BusinessException */
    public function __construct(public int $value)
    {
        if ($value === 0) {
            throw new BusinessException(ErrorKey::InvalidAmount);
        }
    }

    /** @throws BusinessException */
    public static function credit(Money $amount): self
    {
        return new self($amount->amountInMinorUnits);
    }

    /** @throws BusinessException */
    public static function debit(Money $amount): self
    {
        return new self(-$amount->amountInMinorUnits);
    }
}
