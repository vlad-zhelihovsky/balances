<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transaction;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Entity\Account;
use App\Entity\Hold;
use App\Entity\Operation;
use App\Entrypoint\Messenger\Handler\BalanceOperationHandler;
use App\Enum\OperationType;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Factory\OperationFactory;
use App\Gateway\Contract\EntityManagerResetterInterface;
use App\Gateway\Contract\OutboxWriterInterface;
use App\Gateway\Infrastructure\Doctrine\OperationTransaction;
use App\Gateway\Infrastructure\Doctrine\PostgresConflictClassifier;
use App\Mapper\AccountMapper;
use App\Mapper\HoldMapper;
use App\Mapper\OperationMapper;
use App\Mapper\PostingMapper;
use App\Repository\Contract\AccountRepositoryInterface;
use App\Repository\Contract\HoldRepositoryInterface;
use App\Repository\Contract\OperationRepositoryInterface;
use App\Repository\Contract\PostingRepositoryInterface;
use App\Service\AccountService;
use App\Service\BalanceOperationService;
use App\Service\OperationProcessorService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Throwable;

final class OperationProcessorServiceTest extends TestCase
{
    private const string OPERATION = 'class-fee-853';
    private const string USER = 'attendee-419';
    private const string CURRENCY = 'PLN';
    private const string RESET = 'resetManager';
    private const string TRANSACTION = 'wrapInTransaction';
    private const string SAVE_EVENT_FOR_PUBLICATION = 'saveEventForPublication';
    private const string REGISTER = 'register';
    private const string FIND_BY_OPERATION_ID = 'findByOperationId';

    private EntityManagerResetterInterface&MockObject $registry;
    private OperationRepositoryInterface&MockObject $operations;
    private OutboxWriterInterface&MockObject $outboxWriter;
    private BalanceOperationHandler $handler;
    private BalanceOperationDto $credit;

    protected function setUp(): void
    {
        $this->registry = $this->createMock(EntityManagerResetterInterface::class);
        $this->operations = $this->createMock(OperationRepositoryInterface::class);
        $this->outboxWriter = $this->createMock(OutboxWriterInterface::class);
        $balanceOperationService = new BalanceOperationService(
            $this->createStub(AccountRepositoryInterface::class),
            $this->createStub(HoldRepositoryInterface::class),
            $this->createStub(PostingRepositoryInterface::class),
            new AccountService(new AccountMapper()),
            new HoldMapper(),
            new PostingMapper(),
        );
        $this->handler = new BalanceOperationHandler(new OperationProcessorService(
            new OperationTransaction($this->transactionManager(), $this->registry, new PostgresConflictClassifier()),
            $this->operations,
            $balanceOperationService,
            $this->outboxWriter,
            new OperationFactory(),
            new OperationMapper(),
        ));
        $this->credit = new BalanceOperationDto(self::OPERATION, OperationType::Credit, self::USER, currency: self::CURRENCY, amountInMinorUnits: 3695);
    }

    /** @throws Throwable */
    public function testMissingHoldRollsBackBeforeRetry(): void
    {
        $command = new BalanceOperationDto(self::OPERATION, OperationType::Confirm, holdId: self::USER);
        $this->operations->expects($this->once())->method(self::REGISTER);
        $this->registry->expects($this->once())->method(self::RESET);
        $this->outboxWriter->expects($this->never())->method(self::SAVE_EVENT_FOR_PUBLICATION);
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage(ErrorKey::HoldNotFound->value);
        ($this->handler)($command, true);
    }

    /** @throws Throwable */
    public function testBusinessRejectionSavesRejectedEventInOutbox(): void
    {
        $command = new BalanceOperationDto(self::OPERATION, OperationType::Debit, self::USER, currency: self::CURRENCY, amountInMinorUnits: 8127);
        $this->operations->expects($this->once())->method(self::REGISTER);
        $this->outboxWriter->expects($this->once())->method(self::SAVE_EVENT_FOR_PUBLICATION)
            ->with(new BalanceEventDto(self::OPERATION, $command, ErrorKey::InsufficientFunds));
        $this->registry->expects($this->never())->method(self::RESET);

        ($this->handler)($command);
    }

    /** @throws Throwable */
    public function testDuplicateIsComparedWithWinnerInNewTransaction(): void
    {
        $this->duplicateOf($this->credit);
        $this->registry->expects($this->once())->method(self::RESET);

        ($this->handler)($this->credit);
    }

    /** @throws Throwable */
    public function testChangedAmountIsUnrecoverable(): void
    {
        $this->duplicateOf(new BalanceOperationDto(self::OPERATION, OperationType::Credit, self::USER, currency: self::CURRENCY, amountInMinorUnits: 3749));
        $this->registry->expects($this->exactly(2))->method(self::RESET);

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->expectExceptionMessage(ErrorKey::OperationConflict->value);
        ($this->handler)($this->credit);
    }

    /** @return iterable<array{string}> */
    public static function creationConstraints(): iterable
    {
        yield [Account::UNIQUE_OWNER];
        yield [Hold::UNIQUE_ID];
    }

    /** @throws Throwable */
    #[DataProvider('creationConstraints')]
    public function testCreationRaceSavesOnlyOneResultEventAfterRetry(string $constraint): void
    {
        $first = true;
        $this->operations->expects($this->exactly(2))->method(self::REGISTER)->willReturnCallback(function () use ($constraint, &$first): void {
            if ($first) {
                $first = false;
                throw PostgresErrorFixture::uniqueViolation($constraint);
            }
        });
        $this->registry->expects($this->once())->method(self::RESET);
        $this->outboxWriter->expects($this->once())->method(self::SAVE_EVENT_FOR_PUBLICATION)->with(new BalanceEventDto(self::OPERATION, $this->credit, null));

        ($this->handler)($this->credit);
    }

    /** @throws Throwable */
    public function testOutboxFailureEscapesTransactionAndResetsManager(): void
    {
        $this->operations->expects($this->once())->method(self::REGISTER);
        $this->registry->expects($this->once())->method(self::RESET);
        $this->outboxWriter->expects($this->once())->method(self::SAVE_EVENT_FOR_PUBLICATION)
            ->willThrowException(new InfrastructureException(ErrorKey::OutboxFailed));

        $this->expectException(InfrastructureException::class);
        ($this->handler)($this->credit);
    }

    /** @throws Throwable */
    private function duplicateOf(BalanceOperationDto $original): void
    {
        $this->operations->expects($this->once())->method(self::REGISTER)->willThrowException(PostgresErrorFixture::uniqueViolation(Operation::UNIQUE_ID));
        $this->operations->expects($this->once())->method(self::FIND_BY_OPERATION_ID)->with(self::OPERATION)->willReturn(new OperationMapper()->toEntity(new OperationFactory()->createFromCommand($original)));
        $this->outboxWriter->expects($this->never())->method(self::SAVE_EVENT_FOR_PUBLICATION);
    }

    private function transactionManager(): EntityManagerInterface&MockObject
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects($this->atLeastOnce())->method(self::TRANSACTION)->willReturnCallback(
            static fn (callable $transaction): mixed => $transaction($manager),
        );

        return $manager;
    }
}
