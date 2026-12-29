<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Doctrine;

use App\Entity\Account;
use App\Entity\Hold;
use App\Entity\Operation;
use App\Enum\OperationConflictType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use function explode;
use function sprintf;
use function str_contains;

final readonly class PostgresConflictClassifier
{
    private const string QUOTED_CONSTRAINT = '"%s"';

    public function classify(UniqueConstraintViolationException $exception): OperationConflictType
    {
        // Only the first line identifies the constraint. DETAIL can contain user input.
        $diagnostic = explode("\n", $exception->getMessage(), 2)[0];

        return match (true) {
            str_contains($diagnostic, sprintf(self::QUOTED_CONSTRAINT, Operation::UNIQUE_ID)) => OperationConflictType::DuplicateOperation,
            str_contains($diagnostic, sprintf(self::QUOTED_CONSTRAINT, Account::UNIQUE_OWNER)) => OperationConflictType::ConcurrentAccountCreation,
            str_contains($diagnostic, sprintf(self::QUOTED_CONSTRAINT, Hold::UNIQUE_ID)) => OperationConflictType::ConcurrentHoldCreation,
            default => OperationConflictType::Unknown,
        };
    }
}
