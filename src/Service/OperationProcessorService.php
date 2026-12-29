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
use App\Gateway\Contract\EventPublisherInterface;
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
        private EventPublisherInterface $eventPublisher,
        private OperationFactory $operationFactory,
        private OperationMapper $operationMapper,
    ) {
    }

    /** @throws Throwable */
    public function process(BalanceOperationDto $command): void
    {
        $initial = $this->operationFactory->createFromCommand($command);
        $event = null;
        $this->operationTransaction->execute(
            processNewOperation: function () use ($command, $initial, &$event): void {
                $event = $this->processNewOperation($command, $initial);
            },
            onDuplicate: function (Throwable $exception) use ($initial, &$event): void {
                $event = null;
                $this->assertDuplicateMatchesCommand($initial, $exception);
            },
        );
        if ($event !== null) {
            $this->eventPublisher->publishOperationResult($event);
        }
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
    private function processNewOperation(BalanceOperationDto $command, OperationState $initial): BalanceEventDto
    {
        $operation = $this->operationMapper->toEntity($initial);
        $this->operationRepository->register($operation);

        try {
            $this->balanceOperationService->updateAccountBalances($operation, $initial);
            $result = $initial->succeeded();
        } catch (BusinessException $exception) {
            $result = $initial->rejected($exception->error);
        }

        $this->operationMapper->toEntity($result, $operation);

        return new BalanceEventDto(
            $command->operationId,
            $command,
            $result->error,
        );
    }
}
