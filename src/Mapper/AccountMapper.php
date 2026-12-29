<?php

declare(strict_types=1);

namespace App\Mapper;

use App\Entity\Account;
use App\Exception\Domain\BusinessException;
use App\ValueObject\AccountBalance;
use App\ValueObject\CurrencyCode;
use App\ValueObject\Money;

final readonly class AccountMapper
{
    /** @throws BusinessException */
    public function toValueObject(Account $account): AccountBalance
    {
        $currency = new CurrencyCode($account->currency());

        return new AccountBalance(
            new Money($currency, $account->totalBalance()),
            new Money($currency, $account->reservedBalance()),
        );
    }

    public function toEntity(AccountBalance $balance, Account $account): Account
    {
        $account->updateBalance($balance->totalBalance->amountInMinorUnits, $balance->reservedBalance->amountInMinorUnits);

        return $account;
    }
}
