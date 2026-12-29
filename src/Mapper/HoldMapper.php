<?php

declare(strict_types=1);

namespace App\Mapper;

use App\Entity\Account;
use App\Entity\Hold;
use App\Entity\Operation;
use App\Exception\Domain\BusinessException;
use App\ValueObject\CurrencyCode;
use App\ValueObject\HoldState;
use App\ValueObject\Identifier;
use App\ValueObject\Money;

final readonly class HoldMapper
{
    /** @throws BusinessException */
    public function toValueObject(Hold $hold): HoldState
    {
        return new HoldState(
            new Identifier($hold->holdId()),
            new Money(new CurrencyCode($hold->account()->currency()), $hold->amount()),
            $hold->status(),
        );
    }

    public function toEntity(HoldState $state, Account $account, Operation $operation, ?Hold $hold = null): Hold
    {
        if ($hold === null) {
            return new Hold($state->holdId->value, $account, $state->amount->amountInMinorUnits, $operation);
        }
        $hold->updateCompletion($state->status, $operation);

        return $hold;
    }
}
