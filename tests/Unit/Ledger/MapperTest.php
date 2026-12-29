<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ledger;

use App\Entity\Account;
use App\Enum\HoldStatus;
use App\Enum\OperationType;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\Mapper\AccountMapper;
use App\Mapper\HoldMapper;
use App\Mapper\OperationMapper;
use App\Mapper\PostingMapper;
use App\ValueObject\CurrencyCode;
use App\ValueObject\HoldState;
use App\ValueObject\Identifier;
use App\ValueObject\Money;
use App\ValueObject\OperationState;
use App\ValueObject\PostingAmount;
use PHPUnit\Framework\TestCase;

final class MapperTest extends TestCase
{
    private const string OWNER = '047';
    private const string CURRENCY = 'EUR';
    private const string HOLD = 'hold-1';
    private const string CREATION = 'reserve-1';
    private const string COMPLETION = 'confirm-1';

    /** @throws BusinessException */
    public function testAccountKeepsIdentityAndBothBalances(): void
    {
        $mapper = new AccountMapper();
        $account = new Account(self::OWNER, self::CURRENCY);
        $account->updateBalance(100, 10);
        $initial = $mapper->toValueObject($account);
        $reserved = $initial->reserve(new Money(new CurrencyCode(self::CURRENCY), 30));
        self::assertSame($account, $mapper->toEntity($reserved, $account));
        self::assertSame(10, $initial->reservedBalance->amountInMinorUnits);
        self::assertSame(100, $account->totalBalance());
        self::assertSame(40, $account->reservedBalance());
        self::assertEquals($reserved, $mapper->toValueObject($account));
    }

    /** @throws BusinessException */
    public function testOperationHoldAndPostingRoundTrip(): void
    {
        $operations = new OperationMapper();
        $holds = new HoldMapper();
        $postings = new PostingMapper();
        $account = new Account(self::OWNER, self::CURRENCY);
        $id = new Identifier(self::HOLD);
        $amount = new Money(new CurrencyCode(self::CURRENCY), 30);
        $reserve = new OperationState(new Identifier(self::CREATION), OperationType::Reserve, new Identifier(self::OWNER), $amount, holdId: $id);
        $creation = $operations->toEntity($reserve);
        self::assertSame($creation, $operations->toEntity($reserve->succeeded(), $creation));
        self::assertEquals($reserve->succeeded(), $operations->toValueObject($creation));
        $active = new HoldState($id, $amount);
        $hold = $holds->toEntity($active, $account, $creation);
        self::assertEquals($active, $holds->toValueObject($hold));
        $confirm = new OperationState(new Identifier(self::COMPLETION), OperationType::Confirm, holdId: $id);
        $completion = $operations->toEntity($confirm);
        self::assertEquals($confirm, $operations->toValueObject($completion));
        $closed = $active->close(HoldStatus::Confirmed);
        self::assertSame($hold, $holds->toEntity($closed, $account, $completion, $hold));
        self::assertSame($account, $hold->account());
        self::assertSame($creation, $hold->creation());
        self::assertSame($completion, $hold->completion());
        self::assertEquals($closed, $holds->toValueObject($hold));
        $posting = $postings->toEntity(PostingAmount::debit($amount), $completion, $account);
        self::assertSame($account, $posting->account());
        self::assertSame($completion, $posting->operation());
        self::assertSame(-30, $postings->toValueObject($posting)->value);
        $rejected = $reserve->rejected(ErrorKey::InsufficientFunds);
        self::assertEquals($rejected, $operations->toValueObject($operations->toEntity($rejected)));
    }
}
