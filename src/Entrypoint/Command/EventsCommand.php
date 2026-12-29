<?php

declare(strict_types=1);

namespace App\Entrypoint\Command;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Message\AMQPMessage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'balances:events', description: 'Inspect up to 20 audit events and requeue them.')]
final class EventsCommand extends Command
{
    private const int LIMIT = 20;

    public function __construct(private readonly RabbitMqConnection $connection)
    {
        parent::__construct();
    }

    /** @throws AMQPExceptionInterface|InfrastructureException */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $channel = $this->connection->getOrOpenChannel();
        $messages = [];
        try {
            for ($i = 0; $i < self::LIMIT; ++$i) {
                $message = $channel->basic_get(RabbitMqTopology::AUDIT);
                if (!$message instanceof AMQPMessage) {
                    break;
                }
                $messages[] = $message;
                $output->writeln($message->getBody(), OutputInterface::OUTPUT_RAW);
            }
        } finally {
            foreach ($messages as $message) {
                $message->reject(true);
            }
        }

        return self::SUCCESS;
    }
}
