<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Entrypoint\Command\HealthCommand;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

final class HealthCommandTest extends TestCase
{
    private const string COUNT_MESSAGES = 'getMessageCount';
    private const string FETCH_ONE = 'fetchOne';

    public function testHealthyDatabaseAndEmptyCommandQueueAreReady(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method(self::FETCH_ONE)->willReturn(1);
        $commandQueue = $this->createMock(MessageCountAwareInterface::class);
        $commandQueue->expects($this->once())->method(self::COUNT_MESSAGES)->willReturn(0);

        $tester = new CommandTester(new HealthCommand($connection, $commandQueue));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testHealthFailsWhenCommandQueueIsUnavailable(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method(self::FETCH_ONE)->willReturn(1);
        $commandQueue = $this->createMock(MessageCountAwareInterface::class);
        $commandQueue->expects($this->once())->method(self::COUNT_MESSAGES)
            ->willThrowException(new InfrastructureException(ErrorKey::BrokerUnavailable));

        $tester = new CommandTester(new HealthCommand($connection, $commandQueue));
        self::assertSame(Command::FAILURE, $tester->execute([]));
    }

    public function testUnavailableDatabaseSkipsCommandQueueCheck(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method(self::FETCH_ONE)->willThrowException(new ConnectionException($this->createStub(DriverException::class), null));
        $commandQueue = $this->createMock(MessageCountAwareInterface::class);
        $commandQueue->expects($this->never())->method(self::COUNT_MESSAGES);

        $tester = new CommandTester(new HealthCommand($connection, $commandQueue));
        self::assertSame(Command::FAILURE, $tester->execute([]));
    }
}
