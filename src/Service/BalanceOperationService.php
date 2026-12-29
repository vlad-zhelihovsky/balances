<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Account;
use App\Entity\Operation;
use App\Exception\Domain\BusinessException;
use App\Mapper\PostingMapper;
use App\Repository\Contract\AccountRepositoryInterface;
use App\Repository\Contract\PostingRepositoryInterface;
use App\ValueObject\OperationState;
use App\ValueObject\PostingAmount;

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
        $this->credit($operation, $state);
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
}
