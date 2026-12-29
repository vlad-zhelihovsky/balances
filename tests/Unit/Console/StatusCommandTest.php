<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Entrypoint\Command\StatusCommand;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Repository\Contract\OperationStatisticsInterface;
use App\Repository\Contract\QueueStatisticsInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

final class StatusCommandTest extends TestCase
{
    private const string OUTPUT_JSON = '{"outbox":2,"failed":1,"oldest_seconds":3,"commands":4,"rejected":5}';
    private const string OUTPUT_UNAVAILABLE_JSON = '{"outbox":2,"failed":1,"oldest_seconds":3,"commands":null,"rejected":5}';
    private const string REJECTED_COUNT_METHOD = 'countRejected';
    private const string STATISTICS_METHOD = 'findStatistics';
    private const string OUTBOX_KEY = 'outbox';
    private const string FAILED_KEY = 'failed';
    private const string OLDEST_SECONDS_KEY = 'oldest_seconds';
    private const int COMMAND_COUNT = 4;
    private const int REJECTED_COUNT = 5;
    private const int OLDEST_SECONDS = 3;
    private const string COUNT_MESSAGES = 'getMessageCount';

    public function testStatusCommandReportsHealthyState(): void
    {
        [$command, $commandQueue] = $this->statusCommand();
        $commandQueue->expects($this->once())->method(self::COUNT_MESSAGES)
            ->willReturn(self::COMMAND_COUNT);
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(self::OUTPUT_JSON, trim($tester->getDisplay()));
    }

    public function testStatusCommandReturnsFailureWhenBrokerCountCannotBeRead(): void
    {
        [$command, $commandQueue] = $this->statusCommand();
        $commandQueue->expects($this->once())->method(self::COUNT_MESSAGES)
            ->willThrowException(new InfrastructureException(ErrorKey::BrokerUnavailable));
        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame(self::OUTPUT_UNAVAILABLE_JSON, trim($tester->getDisplay()));
    }

    /**
     * @return array{StatusCommand, MessageCountAwareInterface&MockObject}
     */
    private function statusCommand(): array
    {
        $operationStatistics = $this->createMock(OperationStatisticsInterface::class);
        $operationStatistics->expects($this->once())->method(self::REJECTED_COUNT_METHOD)->willReturn(self::REJECTED_COUNT);
        $queueStatistics = $this->createMock(QueueStatisticsInterface::class);
        $queueStatistics->expects($this->once())->method(self::STATISTICS_METHOD)->willReturn([
            self::OUTBOX_KEY => 2,
            self::FAILED_KEY => 1,
            self::OLDEST_SECONDS_KEY => self::OLDEST_SECONDS,
        ]);
        $commandQueue = $this->createMock(MessageCountAwareInterface::class);

        return [new StatusCommand($operationStatistics, $queueStatistics, $commandQueue), $commandQueue];
    }
}
