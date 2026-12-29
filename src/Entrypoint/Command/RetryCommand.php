<?php

declare(strict_types=1);

namespace App\Entrypoint\Command;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Messenger\Retry\FailedMessageRequeuer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use function is_string;
use function sprintf;

#[AsCommand(name: 'balances:retry', description: 'Requeue one failed command by ID or all valid failed commands to RabbitMQ.')]
final class RetryCommand extends Command
{
    private const string ID = 'id';
    private const string CATALOGUE = 'errors';
    private const string REQUEUED = 'Requeued %d command(s).';

    public function __construct(
        private readonly FailedMessageRequeuer $failedMessageRequeuer,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(self::ID, InputArgument::OPTIONAL);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getArgument(self::ID);
        try {
            if (is_string($id)) {
                $this->failedMessageRequeuer->requeueOne($id);
            } else {
                $output->writeln(sprintf(self::REQUEUED, $this->failedMessageRequeuer->requeueAllCompatibleCommands()));
            }
        } catch (InfrastructureException $exception) {
            $output->writeln($this->translator->trans($exception->error->value, domain: self::CATALOGUE));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
