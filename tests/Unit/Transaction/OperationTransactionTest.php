<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transaction;

use App\Entity\Account;
use App\Entity\Operation;
use App\Gateway\Contract\EntityManagerResetterInterface;
use App\Gateway\Infrastructure\Doctrine\OperationTransaction;
use App\Gateway\Infrastructure\Doctrine\PostgresConflictClassifier;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Throwable;

final class OperationTransactionTest extends TestCase
{
    private const string OTHER_CONSTRAINT = 'uniq_posting';
    private const string RESET = 'resetManager';
    private const string TRANSACTION = 'wrapInTransaction';
    private const string CLEAR = 'clear';

    private EntityManagerInterface&MockObject $manager;
    private EntityManagerResetterInterface&MockObject $resetter;
    private OperationTransaction $transaction;

    protected function setUp(): void
    {
        $this->manager = $this->createMock(EntityManagerInterface::class);
        $this->resetter = $this->createMock(EntityManagerResetterInterface::class);
        $this->transaction = new OperationTransaction($this->manager, $this->resetter, new PostgresConflictClassifier());
    }

    /** @throws Throwable */
    public function testDuplicateAfterCreationRaceUsesFreshTransactionForComparison(): void
    {
        $race = PostgresErrorFixture::uniqueViolation(Account::UNIQUE_OWNER);
        $duplicate = PostgresErrorFixture::uniqueViolation(Operation::UNIQUE_ID);
        $attempts = 0;
        $this->manager->expects($this->exactly(3))->method(self::TRANSACTION)
            ->willReturnCallback(static function (callable $work) use (&$attempts, $race): void {
                ++$attempts;
                $work();
                if ($attempts === 1) {
                    throw $race;
                }
            });
        $this->resetter->expects($this->exactly(2))->method(self::RESET);
        $this->manager->expects($this->once())->method(self::CLEAR);
        $this->transaction->execute(
            static function () use (&$attempts, $duplicate): void {
                if ($attempts === 2) {
                    throw $duplicate;
                }
            },
            static function (Throwable $cause) use ($duplicate, &$attempts): void {
                self::assertSame(3, $attempts);
                self::assertSame($duplicate, $cause);
            },
        );
    }

    /** @throws Throwable */
    public function testRepeatedCreationConflictStopsAfterSecondAttempt(): void
    {
        $this->manager->expects($this->exactly(2))->method(self::TRANSACTION)
            ->willThrowException(PostgresErrorFixture::uniqueViolation(Account::UNIQUE_OWNER));
        $this->resetter->expects($this->exactly(2))->method(self::RESET);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->transaction->execute(static fn () => self::fail(), static fn () => self::fail());
    }

    /** @throws Throwable */
    public function testUnknownConstraintIsPropagatedWithoutRetry(): void
    {
        $this->manager->expects($this->once())->method(self::TRANSACTION)
            ->willThrowException(PostgresErrorFixture::uniqueViolation(self::OTHER_CONSTRAINT));
        $this->resetter->expects($this->once())->method(self::RESET);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->transaction->execute(static fn () => self::fail(), static fn () => self::fail());
    }
}
