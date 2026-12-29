<?php

declare(strict_types=1);

namespace App\Entrypoint\Messenger\Handler;

use App\Dto\Message\BalanceOperationDto;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Service\OperationProcessorService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Throwable;

#[AsMessageHandler(fromTransport: 'commands')]
final readonly class BalanceOperationHandler
{
    public function __construct(private OperationProcessorService $operationProcessorService)
    {
    }

    /** @throws Throwable */
    public function __invoke(BalanceOperationDto $command, bool $canRetry = false): void
    {
        try {
            $this->operationProcessorService->process($command, $canRetry);
        } catch (InfrastructureException $exception) {
            if (ErrorKey::OperationConflict === $exception->error) {
                throw new UnrecoverableMessageHandlingException($exception->error->value, previous: $exception);
            }

            throw $exception;
        }
    }
}
