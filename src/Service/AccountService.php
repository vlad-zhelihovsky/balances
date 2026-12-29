<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Account;
use App\Exception\Domain\BusinessException;
use App\Mapper\AccountMapper;
use App\ValueObject\Money;

final readonly class AccountService
{
    public function __construct(private AccountMapper $accountMapper)
    {
    }

    /** @throws BusinessException */
    public function credit(Account $account, Money $amount): void
    {
        $this->accountMapper->toEntity($this->accountMapper->toValueObject($account)->credit($amount), $account);
    }
}
