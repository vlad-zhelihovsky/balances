<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Doctrine;

use App\Enum\OperationConflictType;
use App\Gateway\Contract\EntityManagerResetterInterface;
use App\Gateway\Contract\OperationTransactionInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;
use function range;

final readonly class OperationTransaction implements OperationTransactionInterface
{
    private const int MAX_ATTEMPTS = 2;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntityManagerResetterInterface $entityManagerResetter,
        private PostgresConflictClassifier $conflictClassifier,
    ) {
    }

    /**
     * @param callable(): void $processNewOperation
     * @param callable(Throwable): void $onDuplicate Runs in a fresh transaction after rollback.
     * @throws Throwable
     */
    public function execute(callable $processNewOperation, callable $onDuplicate): void
    {
        try {
            $this->runWithRetry($processNewOperation, $onDuplicate);
            $this->entityManager->clear();
        } catch (Throwable $exception) {
            $this->entityManagerResetter->resetManager();
            throw $exception;
        }
    }

    /**
     * @param callable(): void $processNewOperation
     * @param callable(Throwable): void $onDuplicate
     * @throws Throwable
     */
    private function runWithRetry(callable $processNewOperation, callable $onDuplicate): void
    {
        foreach (range(1, self::MAX_ATTEMPTS) as $attempt) {
            try {
                $this->entityManager->wrapInTransaction($processNewOperation);
                return;
            } catch (UniqueConstraintViolationException $exception) {
                $conflict = $this->conflictClassifier->classify($exception);
                if ($conflict === OperationConflictType::DuplicateOperation) {
                    $this->entityManagerResetter->resetManager();
                    $this->entityManager->wrapInTransaction(static function () use ($onDuplicate, $exception): void {
                        $onDuplicate($exception);
                    });
                    return;
                }

                $creationRace = $conflict === OperationConflictType::ConcurrentAccountCreation
                    || $conflict === OperationConflictType::ConcurrentHoldCreation;
                if (!$creationRace || $attempt === self::MAX_ATTEMPTS) {
                    throw $exception;
                }
                $this->entityManagerResetter->resetManager();
            }
        }
    }
}
