<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\OperationType;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use Doctrine\DBAL\Exception;
use PhpAmqpLib\Exception\AMQPExceptionInterface;

final class FailedMessageRetryTest extends WorkerTestCase
{
    private const string DUPLICATE_AMOUNT = '{"version":1,"operationId":"credit","type":"credit","userId":"alice","currency":"EUR","amountMinor":"25","amountMinor":"999"}';
    private const string BLOCK_RECEIVER = 'ALTER TABLE business.account ADD CONSTRAINT simulate_failure CHECK (total_balance <> 50) NOT VALID';
    private const string FIRST_ID = '1';
    private const string CORRUPT_FAILED = "UPDATE messaging.failed SET body = 'incompatible'";
    private const string CORRUPT_OUTBOX = "UPDATE messaging.outbox SET body = 'incompatible'";
    private const string FORCE = '--force';
    private const string FAILED_RETRY = 'messenger:failed:retry';

    /** @throws Exception|InfrastructureException */
    private function failTransferOnRecipientUpdate(): int
    {
        $this->receive($this->money(self::CREDIT, 100), $this->money(self::SECOND, 20, user: self::BOB));
        $transfer = $this->money(self::TRANSFER, 30, OperationType::Transfer);
        $this->connection->executeStatement(self::BLOCK_RECEIVER);
        try {
            $this->send($transfer);
            $this->worker(4)->mustRun();
        } finally {
            $this->connection->executeStatement(self::RESTORE_RECEIVER);
        }
        $id = $this->connection->fetchOne(self::FAILED_ID);
        self::assertIsInt($id);

        return $id;
    }

    /** @throws Exception|InfrastructureException */
    public function testFailedTransferRollsBackBothAccountsAndBlocksDirectReplay(): void
    {
        $id = $this->failTransferOnRecipientUpdate();
        self::assertSame([100, 20], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([20, 100], $this->connection->fetchFirstColumn(self::MOVEMENTS));
        self::assertSame(2, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_FAILED));
        self::assertNotSame(0, $this->worker(1, self::FAILED)->run());
        self::assertNotSame(0, $this->console(self::FAILED_RETRY, (string) $id, self::FORCE)->run());
        self::assertSame($id, $this->connection->fetchOne(self::FAILED_ID));
        self::assertSame([100, 20], $this->connection->fetchFirstColumn(self::BALANCES));
    }

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testRetryKeepsFailedTransferUntilBrokerConfirms(): void
    {
        $id = $this->failTransferOnRecipientUpdate();
        $retry = $this->console(self::RETRY, (string) $id);
        self::assertNotSame(0, $retry->run(null, [self::AMQP => self::BAD_DSN]));
        self::assertSame($id, $this->connection->fetchOne(self::FAILED_ID));
        $this->console(self::RETRY, (string) $id)->mustRun();
        self::assertSame([100, 20], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
        self::assertSame(1, $this->rabbitConnection->getOrOpenChannel()->queue_declare(RabbitMqTopology::COMMANDS, true)[1] ?? null);
        $this->worker(1)->mustRun();
        self::assertSame([70, 50], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([-30, 20, 30, 100], $this->connection->fetchFirstColumn(self::MOVEMENTS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
    }

    /** @throws Exception|InfrastructureException */
    public function testDuplicateAmountGoesStraightToFailedWithoutRegisteringOperation(): void
    {
        $this->messagePublisher->publishAndWaitForConfirmation(self::DUPLICATE_AMOUNT, RabbitMqTopology::DEFAULT_EXCHANGE, RabbitMqTopology::COMMANDS);
        $this->worker(1)->mustRun();
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_FAILED));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_OPERATIONS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame([], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame([], $this->connection->fetchFirstColumn(self::MOVEMENTS));
    }

    /** @throws Exception|InfrastructureException */
    public function testBatchRetrySkipsIncompatibleAndMalformedMessages(): void
    {
        $this->messagePublisher->publishAndWaitForConfirmation(self::BAD_JSON, RabbitMqTopology::DEFAULT_EXCHANGE, RabbitMqTopology::COMMANDS);
        $this->worker(1)->mustRun();
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_FAILED));
        $this->connection->executeStatement(self::CORRUPT_FAILED);
        $this->messagePublisher->publishAndWaitForConfirmation(self::BAD_JSON, RabbitMqTopology::DEFAULT_EXCHANGE, RabbitMqTopology::COMMANDS);
        $this->worker(1)->mustRun();
        $this->failCreditDuringOutboxWrite();
        self::assertSame(3, $this->connection->fetchOne(self::TOTAL_FAILED));
        $this->console(self::RETRY)->mustRun();
        self::assertSame(2, $this->connection->fetchOne(self::TOTAL_FAILED));
        self::assertSame(2, $this->connection->fetchOne(self::FAILED_ID));
        $this->worker(1)->mustRun();
        self::assertSame([50], $this->connection->fetchFirstColumn(self::BALANCES));
    }

    /** @throws Exception|InfrastructureException */
    public function testIncompatibleEnvelopesAreNotDeletedByReaders(): void
    {
        $this->receive($this->money(self::CREDIT, 100));
        $this->messagePublisher->publishAndWaitForConfirmation(self::BAD_JSON, RabbitMqTopology::DEFAULT_EXCHANGE, RabbitMqTopology::COMMANDS);
        $this->worker(1)->mustRun();
        $this->connection->executeStatement(self::CORRUPT_FAILED);
        $this->connection->executeStatement(self::CORRUPT_OUTBOX);
        self::assertNotSame(0, $this->console(self::RETRY, self::FIRST_ID)->run());
        self::assertNotSame(0, $this->worker(1, self::OUTBOX)->run());
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_FAILED));
    }
}
