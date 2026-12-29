<?php

declare(strict_types=1);

namespace App\ValueObject;

use App\Enum\HoldStatus;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;

final readonly class HoldState
{
    /** @throws BusinessException */
    public function __construct(
        public Identifier $holdId,
        public Money $amount,
        public HoldStatus $status = HoldStatus::Active,
    ) {
        if ($amount->amountInMinorUnits === 0) {
            throw new BusinessException(ErrorKey::InvalidAmount);
        }
    }

    /** @throws BusinessException */
    public function activeAmount(): Money
    {
        if ($this->status !== HoldStatus::Active) {
            throw new BusinessException(ErrorKey::HoldClosed);
        }

        return $this->amount;
    }

    /** @throws BusinessException */
    public function close(HoldStatus $status): self
    {
        $amount = $this->activeAmount();
        if ($status === HoldStatus::Active) {
            throw new BusinessException(ErrorKey::InvalidState);
        }

        return new self($this->holdId, $amount, $status);
    }
}
