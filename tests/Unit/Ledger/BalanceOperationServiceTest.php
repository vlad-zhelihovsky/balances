<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ledger;

use App\Dto\Message\BalanceOperationDto;
use App\Entity\Account;
use App\Entity\Hold;
use App\Entity\Posting;
use App\Enum\HoldStatus;
use App\Enum\OperationType;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\Factory\OperationFactory;
use App\Mapper\AccountMapper;
use App\Mapper\HoldMapper;
use App\Mapper\OperationMapper;
use App\Mapper\PostingMapper;
use App\Repository\Contract\AccountRepositoryInterface;
use App\Repository\Contract\HoldRepositoryInterface;
use App\Repository\Contract\PostingRepositoryInterface;
use App\Service\AccountService;
use App\Service\BalanceOperationService;
use App\ValueObject\CurrencyCode;
use App\ValueObject\Identifier;
use PHPUnit\Framework\TestCase;

final class BalanceOperationServiceTest extends TestCase
{
    private const string OWNER = '47';
    private const string RECIPIENT = '047';
    private const string CURRENCY = 'NOK';
    private const string HOLD_ID = 'studio-slot-587';
    private const string OPERATION_ID = 'workshop-settlement-587';

    private const string FIND_FOR_UPDATE = 'findForUpdate';
    private const string ADD = 'add';
    private const string EXISTS = 'exists';
    private const string FIND_WITH_ACCOUNT_FOR_UPDATE = 'findWithAccountForUpdate';

    private BalanceOperationService $balanceOperationService;
    /** @var array<string, Account> */
    private array $accounts = [];
    /** @var list<string> */
    private array $locks = [];
    /** @var list<int> */
    private array $postings = [];
    private ?Hold $hold = null;

    protected function setUp(): void
    {
        $accounts = $this->createStub(AccountRepositoryInterface::class);
        $accounts->method(self::FIND_FOR_UPDATE)->willReturnCallback(function (Identifier $userId, CurrencyCode $currency): ?Account {
            $this->locks[] = $userId->value;

            return $this->accounts[$currency->value . $userId->value] ?? null;
        });
        $accounts->method(self::ADD)->willReturnCallback(function (Account $account): void {
            $this->accounts[$account->currency() . $account->userId()] = $account;
        });

        $holds = $this->createStub(HoldRepositoryInterface::class);
        $holds->method(self::EXISTS)->willReturnCallback(fn (): bool => $this->hold !== null);
        $holds->method(self::FIND_WITH_ACCOUNT_FOR_UPDATE)->willReturnCallback(fn (): ?Hold => $this->hold);
        $holds->method(self::ADD)->willReturnCallback(function (Hold $hold): void {
            $this->hold = $hold;
        });

        $postings = $this->createStub(PostingRepositoryInterface::class);
        $postings->method(self::ADD)->willReturnCallback(function (Posting $posting): void {
            $this->postings[] = $posting->amount();
        });

        $this->balanceOperationService = new BalanceOperationService($accounts, $holds, $postings, new AccountService(new AccountMapper()), new HoldMapper(), new PostingMapper());
    }

    /**
     * @throws BusinessException
     */
    public function testTransferLocksInStableOrderAndCreatesRecipient(): void
    {
        $this->updateAccountBalances(OperationType::Credit, 12437);
        $this->updateAccountBalances(OperationType::Credit, 863);
        $this->locks = [];
        $this->updateAccountBalances(OperationType::Transfer, 3279, self::RECIPIENT);
        $this->updateAccountBalances(OperationType::Transfer, 416, self::OWNER, self::RECIPIENT);
        $this->updateAccountBalances(OperationType::Debit, 863);

        self::assertSame([self::RECIPIENT, self::OWNER, self::RECIPIENT, self::OWNER, self::OWNER], $this->locks);
        self::assertSame([12437, 863, -3279, 3279, -416, 416, -863], $this->postings);
        self::assertSame(9574, $this->accounts[self::CURRENCY . self::OWNER]->totalBalance());
        self::assertSame(2863, $this->accounts[self::CURRENCY . self::RECIPIENT]->totalBalance());
    }

    /** @throws BusinessException */
    public function testRejectionsLeaveAccountsAndPostingsUntouched(): void
    {
        $this->reject(ErrorKey::InsufficientFunds, OperationType::Debit, 1);
        $this->reject(ErrorKey::InsufficientFunds, OperationType::Transfer, 1, self::RECIPIENT);
        $this->reject(ErrorKey::SelfTransfer, OperationType::Transfer, 1, self::OWNER);
        $this->updateAccountBalances(OperationType::Credit, 1);
        $this->reject(ErrorKey::InsufficientFunds, OperationType::Transfer, 2, self::RECIPIENT);
        self::assertCount(1, $this->accounts);
        $this->updateAccountBalances(OperationType::Credit, PHP_INT_MAX, null, self::RECIPIENT);
        $this->reject(ErrorKey::BalanceOverflow, OperationType::Transfer, 1, self::RECIPIENT);
        $this->reject(ErrorKey::BalanceOverflow, OperationType::Credit, PHP_INT_MAX);
        self::assertSame([1, PHP_INT_MAX], $this->postings);
        self::assertSame(1, $this->accounts[self::CURRENCY . self::OWNER]->totalBalance());
        self::assertSame(PHP_INT_MAX, $this->accounts[self::CURRENCY . self::RECIPIENT]->totalBalance());
    }

    /** @throws BusinessException */
    public function testConfirmationConsumesReservedFundsOnce(): void
    {
        $this->reject(ErrorKey::HoldNotFound, OperationType::Confirm);
        $this->updateAccountBalances(OperationType::Credit, 9437);
        $this->reject(ErrorKey::InsufficientFunds, OperationType::Reserve, 9438);
        $this->updateAccountBalances(OperationType::Reserve, 2854);
        $this->reject(ErrorKey::HoldExists, OperationType::Reserve, 1);
        $this->reject(ErrorKey::InsufficientFunds, OperationType::Debit, 6584);
        $this->reject(ErrorKey::InsufficientFunds, OperationType::Transfer, 6584, self::RECIPIENT);
        $account = $this->accounts[self::CURRENCY . self::OWNER];
        self::assertSame(9437, $account->totalBalance());
        self::assertSame(2854, $account->reservedBalance());
        self::assertSame(HoldStatus::Active, $this->hold?->status());
        $this->updateAccountBalances(OperationType::Debit, 6583);
        $this->updateAccountBalances(OperationType::Confirm);
        $this->reject(ErrorKey::HoldClosed, OperationType::Cancel);
        self::assertSame(HoldStatus::Confirmed, $this->hold?->status());
        self::assertSame(0, $account->totalBalance());
        self::assertSame(0, $account->reservedBalance());
        self::assertSame([9437, -6583, -2854], $this->postings);
    }

    /** @throws BusinessException */
    public function testCancellationFreesReservedFundsWithoutPosting(): void
    {
        $this->updateAccountBalances(OperationType::Credit, PHP_INT_MAX);
        $this->updateAccountBalances(OperationType::Reserve, PHP_INT_MAX);
        $this->updateAccountBalances(OperationType::Cancel);
        $this->reject(ErrorKey::HoldClosed, OperationType::Confirm);
        self::assertSame(HoldStatus::Cancelled, $this->hold?->status());
        self::assertSame([PHP_INT_MAX], $this->postings);
        $this->updateAccountBalances(OperationType::Debit, PHP_INT_MAX);
    }

    public function testInputChecks(): void
    {
        $this->reject(ErrorKey::InvalidAmount, OperationType::Credit, 0);
        $this->reject(ErrorKey::InvalidIdentifier, OperationType::Transfer, 1);
        $this->reject(ErrorKey::InvalidIdentifier, OperationType::Credit, 1, null, null);
    }

    private function reject(
        ErrorKey $error,
        OperationType $type,
        ?int $amount = null,
        ?string $recipient = null,
        ?string $owner = self::OWNER,
    ): void {
        try {
            $this->updateAccountBalances($type, $amount, $recipient, $owner);
            self::fail();
        } catch (BusinessException $exception) {
            self::assertSame($error, $exception->error);
        }
    }

    /** @throws BusinessException */
    private function updateAccountBalances(
        OperationType $type,
        ?int $amount = null,
        ?string $recipient = null,
        ?string $owner = self::OWNER,
    ): void {
        $command = new BalanceOperationDto(
            self::OPERATION_ID,
            $type,
            $amount === null ? null : $owner,
            $recipient,
            $amount === null ? null : self::CURRENCY,
            $amount,
            in_array($type, [OperationType::Reserve, OperationType::Confirm, OperationType::Cancel], true) ? self::HOLD_ID : null,
        );
        $state = new OperationFactory()->createFromCommand($command);
        $this->balanceOperationService->updateAccountBalances(new OperationMapper()->toEntity($state), $state);
    }
}
