<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transaction;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;

final class BalanceEventFixture
{
    private const string OPERATION = 'instructor-payout-679';
    private const string USER = 'instructor-326';
    private const string CURRENCY = 'SEK';

    public static function credit(): BalanceEventDto
    {
        $command = new BalanceOperationDto(
            self::OPERATION,
            OperationType::Credit,
            self::USER,
            currency: self::CURRENCY,
            amountInMinorUnits: 28463,
        );

        return new BalanceEventDto($command->operationId, $command, null);
    }
}
