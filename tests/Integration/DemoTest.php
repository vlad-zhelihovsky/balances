<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use Doctrine\DBAL\Exception;
use PhpAmqpLib\Exception\AMQPExceptionInterface;

final class DemoTest extends WorkerTestCase
{
    private const string DEMO = 'balances:demo';

    /** @throws AMQPExceptionInterface|Exception|InfrastructureException */
    public function testDemoChecksOnlyItsOwnEventsAndLeavesAuditIntact(): void
    {
        $this->messagePublisher->publishAndWaitForConfirmation(self::BAD_JSON, RabbitMqTopology::EVENTS, RabbitMqTopology::FANOUT_KEY);
        $workers = [];
        try {
            for ($i = 0; $i < 3; ++$i) {
                $workers[] = $this->worker(18);
                $workers[] = $this->worker(16, self::OUTBOX);
            }
            foreach ($workers as $worker) {
                $worker->start();
            }
            $demo = $this->console(self::DEMO)->setTimeout(30)->mustRun();
            self::assertStringContainsString('28/28 checks passed', $demo->getOutput());
            self::assertStringContainsString('54 deliveries · 48 operations · 42 applied · 6 rejected', $demo->getOutput());
            $this->waitForWorkers($workers);
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
            }
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
        }

        $this->assertBalancesConsistent();
        self::assertSame(48, $this->connection->fetchOne(self::TOTAL_OPERATIONS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_EVENTS));
        self::assertSame(0, $this->connection->fetchOne(self::TOTAL_FAILED));
        self::assertSame(49, $this->rabbitConnection->getOrOpenChannel()->queue_declare(RabbitMqTopology::AUDIT, true)[1] ?? null);
    }
}
