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

    /** @throws BusinessException */
    public function debit(Account $account, Money $amount): void
    {
        $this->accountMapper->toEntity($this->accountMapper->toValueObject($account)->debit($amount), $account);
    }

    /** @throws BusinessException */
    public function transfer(Account $source, Account $target, Money $amount): void
    {
        // A business rejection is committed, so calculate both balances before writing either.
        $sourceBalance = $this->accountMapper->toValueObject($source)->debit($amount);
        $targetBalance = $this->accountMapper->toValueObject($target)->credit($amount);

        $this->accountMapper->toEntity($sourceBalance, $source);
        $this->accountMapper->toEntity($targetBalance, $target);
    }

    /** @throws BusinessException */
    public function reserve(Account $account, Money $amount): void
    {
        $this->accountMapper->toEntity($this->accountMapper->toValueObject($account)->reserve($amount), $account);
    }

    /** @throws BusinessException */
    public function debitReservedFunds(Account $account, Money $amount): void
    {
        $this->accountMapper->toEntity($this->accountMapper->toValueObject($account)->debitReservedFunds($amount), $account);
    }

    /** @throws BusinessException */
    public function releaseReservedFunds(Account $account, Money $amount): void
    {
        $this->accountMapper->toEntity($this->accountMapper->toValueObject($account)->releaseReservedFunds($amount), $account);
    }
}
