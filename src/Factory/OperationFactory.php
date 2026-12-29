<?php

declare(strict_types=1);

namespace App\Factory;

use App\Dto\Message\BalanceOperationDto;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\ValueObject\CurrencyCode;
use App\ValueObject\Identifier;
use App\ValueObject\Money;
use App\ValueObject\OperationState;

final readonly class OperationFactory
{
    /** @throws BusinessException */
    public function createFromCommand(BalanceOperationDto $command): OperationState
    {
        return new OperationState(
            operationId: new Identifier($command->operationId),
            type: $command->type,
            userId: $this->createOptionalIdentifier($command->userId),
            amount: $this->createAmount($command),
            recipientId: $this->createOptionalIdentifier($command->recipientId),
            holdId: $this->createOptionalIdentifier($command->holdId),
        );
    }

    /** @throws BusinessException */
    private function createAmount(BalanceOperationDto $command): ?Money
    {
        $amount = null;
        if ($command->currency !== null || $command->amountInMinorUnits !== null) {
            $currency = new CurrencyCode($command->currency ?? throw new BusinessException(ErrorKey::InvalidCurrency));
            $amount = new Money($currency, $command->amountInMinorUnits ?? throw new BusinessException(ErrorKey::InvalidAmount));
        }

        return $amount;
    }

    /** @throws BusinessException */
    private function createOptionalIdentifier(?string $value): ?Identifier
    {
        return $value === null ? null : new Identifier($value);
    }
}
