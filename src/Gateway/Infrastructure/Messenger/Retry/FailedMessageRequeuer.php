<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Retry;

use App\Dto\Message\BalanceOperationDto;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Repository\Contract\FailedMessageReaderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Throwable;

final readonly class FailedMessageRequeuer
{
    public function __construct(
        #[Autowire(service: 'messenger.transport.failed')]
        private ListableReceiverInterface $failed,
        #[Autowire(service: 'messenger.transport.commands')]
        private SenderInterface $commands,
        private FailedMessageReaderInterface $failedMessageReader,
    ) {
    }

    /** @throws InfrastructureException */
    public function requeueOne(string $id): void
    {
        $messageId = (int) $id;
        if ($messageId < 0 || (string) $messageId !== $id) {
            throw new InfrastructureException(ErrorKey::FailedNotFound);
        }
        $envelope = $this->failed->find($id) ?? throw new InfrastructureException(ErrorKey::FailedNotFound);
        $command = $envelope->getMessage();
        if (!$command instanceof BalanceOperationDto) {
            throw new InfrastructureException(ErrorKey::InvalidMessage);
        }

        try {
            $this->resendCommandAndRemoveFromFailed($envelope, $command);
        } catch (Throwable $exception) {
            throw new InfrastructureException(ErrorKey::RetryFailed, $exception);
        }
    }

    /** @throws InfrastructureException */
    public function requeueAllCompatibleCommands(): int
    {
        $count = 0;
        try {
            foreach ($this->failedMessageReader->findFailedIds() as $id) {
                $envelope = $this->findCompatible($id);
                $command = $envelope?->getMessage();
                if (!$command instanceof BalanceOperationDto) {
                    continue;
                }

                $this->resendCommandAndRemoveFromFailed($envelope, $command);
                ++$count;
            }
        } catch (Throwable $exception) {
            throw new InfrastructureException(ErrorKey::RetryFailed, $exception);
        }

        return $count;
    }

    /** @throws InfrastructureException */
    private function findCompatible(int $id): ?Envelope
    {
        try {
            return $this->failed->find($id);
        } catch (InfrastructureException $exception) {
            if ($exception->error !== ErrorKey::IncompatibleMessage) {
                throw $exception;
            }

            return null;
        }
    }

    /** @throws Throwable */
    private function resendCommandAndRemoveFromFailed(Envelope $envelope, BalanceOperationDto $command): void
    {
        $this->commands->send(new Envelope($command));
        $this->failed->ack($envelope);
    }
}
