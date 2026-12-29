<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use Doctrine\DBAL\Exception;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Message\AMQPMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;

final class WorkerRecoveryTest extends WorkerTestCase
{
    /** @throws AMQPExceptionInterface|Exception|InfrastructureException|MessengerException */
    public function testRedeliveryAfterCommitBeforeAckDoesNotCreditTwice(): void
    {
        $this->send($this->money(self::CREDIT, 25));
        $delivery = $this->rabbitConnection->getOrOpenChannel()->basic_get(RabbitMqTopology::COMMANDS);
        self::assertInstanceOf(AMQPMessage::class, $delivery);
        $this->dispatch(new Envelope($this->codec->decodeCommand($delivery->getBody())), self::COMMANDS);
        $this->rabbitConnection->getOrOpenChannel()->close();
        $this->worker(1)->mustRun();
        self::assertSame([25], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame(1, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertIsString($_SERVER[self::AMQP]);
        $this->rabbitConnection = new RabbitMqConnection($_SERVER[self::AMQP]);
    }

    /** @throws Exception|InfrastructureException */
    public function testLongBatchKeepsAllOperations(): void
    {
        for ($i = 1; $i <= 200; ++$i) {
            $this->send($this->money(self::PREFIX . $i, 1));
        }
        $this->worker(200)->mustRun();
        self::assertSame([200], $this->connection->fetchFirstColumn(self::BALANCES));
        self::assertSame(200, $this->connection->fetchOne(self::TOTAL_OPERATIONS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
    }
}
