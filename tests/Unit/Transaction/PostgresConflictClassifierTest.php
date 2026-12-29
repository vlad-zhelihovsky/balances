<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transaction;

use App\Entity\Account;
use App\Entity\Hold;
use App\Entity\Operation;
use App\Enum\OperationConflictType;
use App\Gateway\Infrastructure\Doctrine\PostgresConflictClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostgresConflictClassifierTest extends TestCase
{
    private const string OTHER_CONSTRAINT = 'uniq_posting';

    /** @return iterable<array{string, OperationConflictType}> */
    public static function constraints(): iterable
    {
        yield [Operation::UNIQUE_ID, OperationConflictType::DuplicateOperation];
        yield [Account::UNIQUE_OWNER, OperationConflictType::ConcurrentAccountCreation];
        yield [Hold::UNIQUE_ID, OperationConflictType::ConcurrentHoldCreation];
        yield [self::OTHER_CONSTRAINT, OperationConflictType::Unknown];
    }

    #[DataProvider('constraints')]
    public function testClassifiesTheViolatedConstraint(string $constraint, OperationConflictType $expected): void
    {
        $error = PostgresErrorFixture::uniqueViolation($constraint);
        self::assertSame($expected, new PostgresConflictClassifier()->classify($error));
    }

    public function testConstraintNamesInDetailAreIgnored(): void
    {
        $error = PostgresErrorFixture::uniqueViolation(self::OTHER_CONSTRAINT, "\nDETAIL: \"" . Operation::UNIQUE_ID . '"');
        self::assertSame(OperationConflictType::Unknown, new PostgresConflictClassifier()->classify($error));
    }
}
