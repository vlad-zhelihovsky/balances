<?php

declare(strict_types=1);

namespace App\Entrypoint\Command;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'balances:setup', description: 'Declare the durable command queue, event exchange and audit subscription.')]
final class SetupCommand extends Command
{
    public function __construct(private readonly RabbitMqTopology $topology)
    {
        parent::__construct();
    }

    /** @throws AMQPExceptionInterface|InfrastructureException */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->topology->setup();

        return self::SUCCESS;
    }
}
