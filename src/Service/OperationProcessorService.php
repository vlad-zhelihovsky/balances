<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Factory\OperationFactory;
use App\Gateway\Contract\OperationTransactionInterface;
use App\Gateway\Contract\OutboxWriterInterface;
use App\Mapper\OperationMapper;
use App\Repository\Contract\OperationRepositoryInterface;
use App\ValueObject\OperationState;
use Throwable;

final readonly class OperationProcessorService
{
    public function __construct(
        private OperationTransactionInterface $operationTransaction,
        private OperationRepositoryInterface $operationRepository,
        private BalanceOperationService $balanceOperationService,
        private OutboxWriterInterface $outboxWriter,
        private OperationFactory $operationFactory,
        private OperationMapper $operationMapper,
    ) {
    }

    /** @throws Throwable */
    public function process(BalanceOperationDto $command, bool $canRetry): void
    {
        $initial = $this->operationFactory->createFromCommand($command);
        $this->operationTransaction->execute(
            processNewOperation: function () use ($command, $canRetry, $initial): void {
                $this->processNewOperation($command, $canRetry, $initial);
            },
            onDuplicate: function (Throwable $exception) use ($initial): void {
                $this->assertDuplicateMatchesCommand($initial, $exception);
            },
        );
    }

    /** @throws BusinessException|InfrastructureException */
    private function assertDuplicateMatchesCommand(OperationState $initial, Throwable $exception): void
    {
        $original = $this->operationRepository->findByOperationId($initial->operationId->value);
        if (!$this->operationMapper->toValueObject($original)->hasSameParametersAs($initial)) {
            throw new InfrastructureException(ErrorKey::OperationConflict, $exception);
        }
    }

    /** @throws Throwable */
    private function processNewOperation(BalanceOperationDto $command, bool $canRetry, OperationState $initial): void
    {
        $operation = $this->operationMapper->toEntity($initial);
        $this->operationRepository->register($operation);

        try {
            $this->balanceOperationService->updateAccountBalances($operation, $initial);
            $result = $initial->succeeded();
        } catch (BusinessException $exception) {
            if ($canRetry && $exception->error === ErrorKey::HoldNotFound) {
                throw $exception;
            }

            $result = $initial->rejected($exception->error);
        }

        $this->operationMapper->toEntity($result, $operation);
        $event = new BalanceEventDto(
            $command->operationId,
            $command,
            $result->error,
        );

        $this->outboxWriter->saveEventForPublication($event);
    }
}
