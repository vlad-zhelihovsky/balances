<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Account;
use App\Entity\Operation;
use App\Enum\OperationType;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\Mapper\PostingMapper;
use App\Repository\Contract\AccountRepositoryInterface;
use App\Repository\Contract\PostingRepositoryInterface;
use App\ValueObject\CurrencyCode;
use App\ValueObject\Identifier;
use App\ValueObject\OperationState;
use App\ValueObject\PostingAmount;
use function strcmp;

final readonly class BalanceOperationService
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
        private PostingRepositoryInterface $postingRepository,
        private AccountService $accountService,
        private PostingMapper $postingMapper,
    ) {
    }

    /** @throws BusinessException */
    public function updateAccountBalances(Operation $operation, OperationState $state): void
    {
        $state->assertPending();
        $state->assertTransferAllowed();
        match ($state->type) {
            OperationType::Credit => $this->credit($operation, $state),
            OperationType::Debit => $this->debit($operation, $state),
            OperationType::Transfer => $this->transfer($operation, $state),
        };
    }

    /** @throws BusinessException */
    private function credit(Operation $operation, OperationState $state): void
    {
        $owner = $state->owner();
        $amount = $state->amount();
        $account = $this->accountRepository->findForUpdate($owner, $amount->currency);
        $newAccount = $account === null;
        $account ??= new Account($owner->value, $amount->currency->value);

        $accountMovement = PostingAmount::credit($amount);
        $this->accountService->credit($account, $amount);
        if ($newAccount) {
            $this->accountRepository->add($account);
        }
        $this->postingRepository->add($this->postingMapper->toEntity($accountMovement, $operation, $account));
    }

    /** @throws BusinessException */
    private function debit(Operation $operation, OperationState $state): void
    {
        $amount = $state->amount();
        $account = $this->lockExistingAccount($state->owner(), $amount->currency);
        $accountMovement = PostingAmount::debit($amount);
        $this->accountService->debit($account, $amount);
        $this->postingRepository->add($this->postingMapper->toEntity($accountMovement, $operation, $account));
    }

    /** @throws BusinessException */
    private function lockExistingAccount(Identifier $owner, CurrencyCode $currency): Account
    {
        return $this->accountRepository->findForUpdate($owner, $currency)
            ?? throw new BusinessException(ErrorKey::InsufficientFunds);
    }

    /** @throws BusinessException */
    private function transfer(Operation $operation, OperationState $state): void
    {
        $owner = $state->owner();
        $recipient = $state->recipient();
        $amount = $state->amount();
        [$source, $target] = $this->lockTransferAccounts($owner, $recipient, $amount->currency);
        $newTarget = $target === null;
        $target ??= new Account($recipient->value, $amount->currency->value);
        $sourceMovement = PostingAmount::debit($amount);
        $targetMovement = PostingAmount::credit($amount);
        $this->accountService->transfer($source, $target, $amount);
        if ($newTarget) {
            $this->accountRepository->add($target);
        }

        $this->postingRepository->add($this->postingMapper->toEntity($sourceMovement, $operation, $source));
        $this->postingRepository->add($this->postingMapper->toEntity($targetMovement, $operation, $target));
    }

    /** @return array{Account, ?Account}
     * @throws BusinessException
     */
    private function lockTransferAccounts(Identifier $owner, Identifier $recipient, CurrencyCode $currency): array
    {
        $order = strcmp($owner->value, $recipient->value);
        if ($order < 0) {
            $source = $this->lockExistingAccount($owner, $currency);
            $target = $this->accountRepository->findForUpdate($recipient, $currency);
        } else {
            $target = $this->accountRepository->findForUpdate($recipient, $currency);
            $source = $this->lockExistingAccount($owner, $currency);
        }

        return [$source, $target];
    }
}
