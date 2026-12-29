<?php

declare(strict_types=1);

namespace App\Mapper;

use App\Entity\Operation;
use App\Exception\Domain\BusinessException;
use App\ValueObject\CurrencyCode;
use App\ValueObject\Identifier;
use App\ValueObject\Money;
use App\ValueObject\OperationState;

final readonly class OperationMapper
{
    /** @throws BusinessException */
    public function toValueObject(Operation $operation): OperationState
    {
        $currency = $operation->currency();
        $amount = $operation->amount();

        return new OperationState(
            operationId: new Identifier($operation->operationId()),
            type: $operation->type(),
            userId: $operation->userId() === null ? null : new Identifier($operation->userId()),
            amount: $currency === null || $amount === null ? null : new Money(new CurrencyCode($currency), $amount),
            recipientId: $operation->recipientId() === null ? null : new Identifier($operation->recipientId()),
            holdId: $operation->holdId() === null ? null : new Identifier($operation->holdId()),
            status: $operation->status(),
            error: $operation->errorKey(),
        );
    }

    public function toEntity(OperationState $state, ?Operation $operation = null): Operation
    {
        $operation ??= new Operation(
            operationId: $state->operationId->value,
            type: $state->type,
            userId: $state->userId?->value,
            recipientId: $state->recipientId?->value,
            currency: $state->amount?->currency->value,
            amount: $state->amount?->amountInMinorUnits,
            holdId: $state->holdId?->value,
        );
        $operation->updateResult($state->status, $state->error);

        return $operation;
    }
}
