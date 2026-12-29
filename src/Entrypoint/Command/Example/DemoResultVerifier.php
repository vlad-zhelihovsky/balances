<?php

declare(strict_types=1);

namespace App\Entrypoint\Command\Example;

use App\Dto\Message\BalanceOperationDto;
use App\Enum\HoldStatus;
use App\Enum\OperationStatus;
use App\Exception\ErrorKey;
use App\Repository\Contract\DemoResultRepositoryInterface;
use Doctrine\DBAL\Exception as DatabaseException;
use RuntimeException;
use function json_encode;
use function sprintf;

final readonly class DemoResultVerifier
{
    private const int EVENTS_PER_SERIES = 16;
    private const string MISMATCH = '%s expected %s, got %s';

    public function __construct(private DemoResultRepositoryInterface $results)
    {
    }

    /** @throws RuntimeException */
    public function verifyEventCount(int $seriesCount, int $events): void
    {
        $this->expect('Outbox', self::EVENTS_PER_SERIES * $seriesCount, $events);
    }

    /**
     * @param array<string,list<BalanceOperationDto>> $commands
     * @return iterable<string,string>
     * @throws DatabaseException|RuntimeException
     */
    public function verifySeries(array $commands, string $currency, int $factor): iterable
    {
        [$credit] = $commands['credit'];
        [$fundDebit, $debit] = $commands['debit'];
        [$fundTransfer, $transfer] = $commands['transfer'];
        [$fundReserve, $reserve] = $commands['reserve'];
        [$fundConfirm, $reserveConfirm, $confirm] = $commands['confirm'];
        [$fundCancel, $reserveCancel, $cancel] = $commands['cancel'];
        [$duplicate] = $commands['duplicate'];
        [$overdraft, $self] = $commands['business'];

        $funds = 100 * $factor;
        $payment = 50 * $factor;
        $amount = 30 * $factor;
        $remaining = $funds - $amount;
        $creditAmount = 10050 * $factor;
        $duplicateAmount = 25 * $factor;
        $this->balance($credit->userId, $currency, $creditAmount);
        $this->operation($credit, [$creditAmount]);
        yield $currency . '  Credit' => sprintf('0 → %d', $creditAmount);

        $this->operation($fundDebit, [$funds]);
        $this->operation($debit, [-$payment]);
        yield $currency . '  Debit' => sprintf('funded %d, one posting of -%d', $funds, $payment);

        $this->balance($debit->userId, $currency, $funds - $payment);
        yield $currency . '  Redelivery' => sprintf('replayed debit, balance still %d, one event', $funds - $payment);

        $this->operation($fundTransfer, [$funds]);
        $this->balance($transfer->userId, $currency, $remaining);
        $this->balance($transfer->recipientId, $currency, $amount);
        $this->operation($transfer, [-$amount, $amount]);
        yield $currency . '  Transfer' => sprintf('sender %d → %d, recipient 0 → %d', $funds, $remaining, $amount);

        $this->operation($fundReserve, [$funds]);
        $this->balance($reserve->userId, $currency, $funds, $amount);
        $this->operation($reserve, []);
        $this->hold($reserve, HoldStatus::Active);
        yield $currency . '  Reserve' => sprintf('total %d, reserved %d, available %d', $funds, $amount, $remaining);

        $this->operation($fundConfirm, [$funds]);
        $this->operation($reserveConfirm, []);
        $this->balance($fundConfirm->userId, $currency, $remaining);
        $this->operation($confirm, [-$amount]);
        $this->hold($confirm, HoldStatus::Confirmed);
        yield $currency . '  Confirm' => sprintf('total %d, reserved 0, posting -%d', $remaining, $amount);

        $this->operation($fundCancel, [$funds]);
        $this->operation($reserveCancel, []);
        $this->balance($fundCancel->userId, $currency, $funds);
        $this->operation($cancel, []);
        $this->hold($cancel, HoldStatus::Cancelled);
        yield $currency . '  Cancel' => sprintf('total %d, reserved 0, no posting', $funds);

        $this->balance($duplicate->userId, $currency, $duplicateAmount);
        $this->operation($duplicate, [$duplicateAmount]);
        yield $currency . '  Duplicate' => sprintf('two deliveries, one credit of %d', $duplicateAmount);

        $this->operation($overdraft, [], ErrorKey::InsufficientFunds);
        $this->operation($self, [], ErrorKey::SelfTransfer);
        yield $currency . '  Rejections' => 'insufficient_funds and self_transfer, no postings';
    }

    /** @throws DatabaseException|RuntimeException */
    private function balance(?string $owner, string $currency, int $total, int $reserved = 0): void
    {
        $userId = $owner ?? throw new RuntimeException('Missing userId');
        $this->expect($userId, [$total, $reserved], $this->results->findBalance($userId, $currency));
    }

    /**
     * @param list<int> $postings Signed amounts in ascending order.
     * @throws DatabaseException|RuntimeException
     */
    private function operation(BalanceOperationDto $command, array $postings, ?ErrorKey $error = null): void
    {
        $status = $error === null ? OperationStatus::Succeeded : OperationStatus::Rejected;
        $expected = [$status->value, $error?->value, $postings];
        $this->expect($command->operationId, $expected, $this->results->findOperation($command->operationId));
    }

    /** @throws DatabaseException|RuntimeException */
    private function hold(BalanceOperationDto $command, HoldStatus $status): void
    {
        $id = $command->holdId ?? throw new RuntimeException('Missing holdId');
        $this->expect($id, $status->value, $this->results->findHoldStatus($id));
    }

    /** @throws RuntimeException */
    private function expect(string $id, mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf(self::MISMATCH, $id, json_encode($expected), json_encode($actual)));
        }
    }
}
