<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ledger;

use App\Enum\HoldStatus;
use App\Enum\OperationStatus;
use App\Enum\OperationType;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\ValueObject\AccountBalance;
use App\ValueObject\CurrencyCode;
use App\ValueObject\HoldState;
use App\ValueObject\Identifier;
use App\ValueObject\Money;
use App\ValueObject\OperationState;
use App\ValueObject\PostingAmount;
use PHPUnit\Framework\TestCase;

final class DomainTest extends TestCase
{
    private const string OWNER = '047';
    private const string OTHER = '47';
    private const string CURRENCY = 'NOK';
    private const string OTHER_CURRENCY = 'SEK';
    private const string INVALID_CURRENCY = 'nok';
    private const string INVALID_IDENTIFIER = ' ';
    private const string EMPTY_IDENTIFIER = '';
    private const string OPERATION_ID = 'workshop-fee-912';
    private const string OTHER_OPERATION_ID = 'workshop-fee-913';

    /** @throws BusinessException */
    public function testMoneyArithmeticIsExactAndCurrencyBound(): void
    {
        $currency = new CurrencyCode(self::CURRENCY);
        $amount = new Money($currency, PHP_INT_MAX);
        $unit = new Money($currency, 1);
        $foreign = new Money(new CurrencyCode(self::OTHER_CURRENCY), 1);
        self::assertTrue($amount->isGreaterThan($unit));
        self::assertFalse($unit->isGreaterThan($unit));
        self::assertSame(PHP_INT_MAX, $amount->subtract($unit)->add($unit)->amountInMinorUnits);
        $this->reject(ErrorKey::BalanceOverflow, fn () => $amount->add($unit));
        $this->reject(ErrorKey::InsufficientFunds, fn () => $unit->subtract($amount));
        $this->reject(ErrorKey::CurrencyMismatch, fn () => $unit->add($foreign));
        $this->reject(ErrorKey::CurrencyMismatch, fn () => $unit->subtract($foreign));
        $this->reject(ErrorKey::CurrencyMismatch, fn () => $unit->isGreaterThan($foreign));
        $this->reject(ErrorKey::InvalidAmount, fn () => new Money($currency, -1));
        $this->reject(ErrorKey::InvalidCurrency, fn () => new CurrencyCode(self::INVALID_CURRENCY));
    }

    /** @throws BusinessException */
    public function testIdentifierAcceptsLongValuesAndRejectsEmptyOrInvalidOnes(): void
    {
        $id = str_repeat(self::OPERATION_ID, 21);
        self::assertSame($id, new Identifier($id)->value);
        $this->reject(ErrorKey::InvalidIdentifier, fn () => new Identifier(self::EMPTY_IDENTIFIER));
        $this->reject(ErrorKey::InvalidIdentifier, fn () => new Identifier($id . self::INVALID_IDENTIFIER));
    }

    /** @throws BusinessException */
    public function testBalanceProtectsReservedFundsAndValidatesCurrency(): void
    {
        $currency = new CurrencyCode(self::CURRENCY);
        $total = new Money($currency, 9371);
        $reserved = new Money($currency, 2804);
        $foreign = new Money(new CurrencyCode(self::OTHER_CURRENCY), 1);
        $this->reject(ErrorKey::InsufficientFunds, fn () => new AccountBalance($reserved, $total));
        $this->reject(ErrorKey::CurrencyMismatch, fn () => new AccountBalance($total, $foreign));

        $balance = new AccountBalance($total, $reserved);
        $excess = new Money($currency, 6568);
        $this->reject(ErrorKey::InsufficientFunds, fn () => $balance->debit($excess));
        $this->reject(ErrorKey::InsufficientFunds, fn () => $balance->reserve($excess));
        $this->reject(ErrorKey::InsufficientFunds, fn () => $balance->debitReservedFunds($excess));
        $this->reject(ErrorKey::InsufficientFunds, fn () => $balance->releaseReservedFunds($excess));
        $empty = $balance->debit($balance->availableBalance());
        self::assertSame(0, $empty->availableBalance()->amountInMinorUnits);
        self::assertSame(6567, $balance->availableBalance()->amountInMinorUnits);
    }

    /** @throws BusinessException */
    public function testConfirmAndCancelAffectOnlyTheirOwnReservation(): void
    {
        $currency = new CurrencyCode(self::CURRENCY);
        $original = new AccountBalance(new Money($currency, PHP_INT_MAX), new Money($currency, 0));
        $first = new Money($currency, 7153);
        $second = new Money($currency, 1207);
        $held = $original->reserve($first)->reserve($second);
        $confirmed = $held->debitReservedFunds($first);
        $cancelled = $confirmed->releaseReservedFunds($second);

        self::assertSame(PHP_INT_MAX, $original->availableBalance()->amountInMinorUnits);
        self::assertSame(8360, $held->reservedBalance->amountInMinorUnits);
        self::assertSame(1207, $confirmed->reservedBalance->amountInMinorUnits);
        self::assertSame($held->availableBalance()->amountInMinorUnits, $confirmed->availableBalance()->amountInMinorUnits);
        self::assertSame(0, $cancelled->reservedBalance->amountInMinorUnits);
        self::assertSame(PHP_INT_MAX - 7153, $cancelled->availableBalance()->amountInMinorUnits);
        $this->reject(ErrorKey::BalanceOverflow, fn () => $held->credit($second));
    }

    /** @throws BusinessException */
    public function testTransferRejectsSameOwner(): void
    {
        $amount = new Money(new CurrencyCode(self::CURRENCY), 217);
        $state = new OperationState(new Identifier(self::OPERATION_ID), OperationType::Transfer, new Identifier(self::OWNER), $amount, new Identifier(self::OWNER));
        $this->reject(ErrorKey::SelfTransfer, $state->assertTransferAllowed(...));
    }

    /** @throws BusinessException */
    public function testOperationMatchesAllFieldsStrictlyAndSettlesOnlyOnce(): void
    {
        $id = new Identifier(self::OPERATION_ID);
        $owner = new Identifier(self::OWNER);
        $currency = new CurrencyCode(self::CURRENCY);
        $amount = new Money($currency, 1);
        $operation = new OperationState($id, OperationType::Credit, $owner, $amount);
        $rejected = new OperationState($id, OperationType::Credit, $owner, $amount);
        self::assertTrue($operation->hasSameParametersAs($rejected));
        self::assertFalse($operation->hasSameParametersAs(new OperationState(new Identifier(self::OTHER_OPERATION_ID), OperationType::Credit, $owner, $amount)));
        self::assertFalse($operation->hasSameParametersAs(new OperationState($id, OperationType::Debit, $owner, $amount)));
        self::assertFalse($operation->hasSameParametersAs(new OperationState($id, OperationType::Credit, $owner, new Money(new CurrencyCode(self::OTHER_CURRENCY), 1))));
        self::assertFalse($operation->hasSameParametersAs(new OperationState($id, OperationType::Credit, new Identifier(self::OTHER), $amount)));
        self::assertFalse($operation->hasSameParametersAs(new OperationState($id, OperationType::Credit, $owner, new Money($currency, 2))));
        $operation = $operation->succeeded();
        $this->reject(ErrorKey::InvalidState, fn () => $operation->rejected(ErrorKey::InsufficientFunds));
        self::assertNull($operation->error);

        $rejected = $rejected->rejected(ErrorKey::InsufficientFunds);
        self::assertTrue($operation->hasSameParametersAs($rejected));
        $this->reject(ErrorKey::InvalidState, $rejected->succeeded(...));
        self::assertSame(ErrorKey::InsufficientFunds, $rejected->error);
    }

    /** @throws BusinessException */
    public function testOperationChecksRequiredFieldsAndComparesTargets(): void
    {
        $id = new Identifier(self::OPERATION_ID);
        $owner = new Identifier(self::OWNER);
        $other = new Identifier(self::OTHER);
        $amount = new Money(new CurrencyCode(self::CURRENCY), 4697);
        $transfer = new OperationState($id, OperationType::Transfer, $owner, $amount, $other);
        $this->reject(ErrorKey::InvalidState, fn () => new OperationState($id, OperationType::Credit, $owner, $amount, status: OperationStatus::Rejected));
        $this->reject(ErrorKey::InvalidIdentifier, $transfer->holdId(...));

        $this->reject(ErrorKey::InvalidIdentifier, fn () => new OperationState($id, OperationType::Transfer, $owner, $amount));
        $this->reject(ErrorKey::InvalidIdentifier, fn () => new OperationState($id, OperationType::Credit, $owner, $amount, $other));
        $this->reject(ErrorKey::InvalidIdentifier, fn () => new OperationState($id, OperationType::Confirm));
        $this->reject(ErrorKey::InvalidAmount, fn () => new OperationState($id, OperationType::Debit, $owner));
        $this->reject(ErrorKey::InvalidAmount, fn () => new OperationState($id, OperationType::Cancel, amount: $amount, holdId: $other));
        self::assertFalse($transfer->hasSameParametersAs(new OperationState($id, OperationType::Transfer, $owner, $amount, $id)));
        $confirm = new OperationState($id, OperationType::Confirm, holdId: $other);
        $this->reject(ErrorKey::InvalidIdentifier, $confirm->owner(...));
        $this->reject(ErrorKey::InvalidIdentifier, $confirm->recipient(...));
        $this->reject(ErrorKey::InvalidAmount, $confirm->amount(...));
        self::assertFalse($confirm->hasSameParametersAs(new OperationState($id, OperationType::Confirm, holdId: $id)));
    }

    /** @throws BusinessException */
    public function testHoldAndPostingAmounts(): void
    {
        $currency = new CurrencyCode(self::CURRENCY);
        $amount = new Money($currency, 1);
        $zero = new Money($currency, 0);
        $hold = new HoldState(new Identifier(self::OTHER), $amount);
        $this->reject(ErrorKey::InvalidState, fn () => $hold->close(HoldStatus::Active));
        $this->reject(ErrorKey::InvalidAmount, fn () => new HoldState(new Identifier(self::OTHER), $zero));
        $this->reject(ErrorKey::InvalidAmount, fn () => new PostingAmount(0));
        $this->reject(ErrorKey::HoldClosed, fn () => $hold->close(HoldStatus::Cancelled)->close(HoldStatus::Confirmed));
    }

    private function reject(ErrorKey $error, callable $action): void
    {
        try {
            $action();
            self::fail();
        } catch (BusinessException $exception) {
            self::assertSame($error, $exception->error);
        }
    }
}
