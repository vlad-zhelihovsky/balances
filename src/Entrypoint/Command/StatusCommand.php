<?php

declare(strict_types=1);

namespace App\Entrypoint\Command;

use App\Exception\Infrastructure\InfrastructureException;
use App\Repository\Contract\OperationStatisticsInterface;
use App\Repository\Contract\QueueStatisticsInterface;
use Doctrine\DBAL\Exception;
use JsonException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use function json_encode;
use const JSON_THROW_ON_ERROR;

#[AsCommand(name: 'balances:status', description: 'Show queue statistics.')]
final class StatusCommand extends Command
{
    private const string COMMANDS = 'commands';
    private const string REJECTED = 'rejected';

    public function __construct(
        private readonly OperationStatisticsInterface $operationStatistics,
        private readonly QueueStatisticsInterface $queueStatistics,
        private readonly MessageCountAwareInterface $commandQueue,
    ) {
        parent::__construct();
    }

    /** @throws Exception|InfrastructureException|JsonException */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $pending = $this->commandQueue->getMessageCount();
        } catch (InfrastructureException) {
            $pending = null;
        }
        $output->writeln(json_encode($this->queueStatistics->findStatistics() + [
            self::COMMANDS => $pending,
            self::REJECTED => $this->operationStatistics->countRejected(),
        ], JSON_THROW_ON_ERROR));

        return $pending !== null ? self::SUCCESS : self::FAILURE;
    }
}
