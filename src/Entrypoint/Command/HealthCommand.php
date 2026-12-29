<?php

declare(strict_types=1);

namespace App\Entrypoint\Command;

use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use PhpAmqpLib\Exception\AMQPExceptionInterface;

#[AsCommand(name: 'balances:health', description: 'Check PostgreSQL and the RabbitMQ command queue.')]
final class HealthCommand extends Command
{
    private const string PROBE = 'SELECT 1';
    private const string DATABASE_FAILURE = 'PostgreSQL unavailable';
    private const string BROKER_FAILURE = 'RabbitMQ command queue unavailable';
    private const string READY = 'PostgreSQL and RabbitMQ ready';

    public function __construct(
        private readonly Connection $connection,
        private readonly RabbitMqConnection $broker,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->connection->fetchOne(self::PROBE);
        } catch (Exception) {
            $output->writeln(self::DATABASE_FAILURE);

            return self::FAILURE;
        }

        try {
            $this->broker->getOrOpenChannel()->queue_declare(RabbitMqTopology::COMMANDS, true);
        } catch (AMQPExceptionInterface|InfrastructureException) {
            $output->writeln(self::BROKER_FAILURE);

            return self::FAILURE;
        }

        $output->writeln(self::READY);

        return self::SUCCESS;
    }
}
