<?php

declare(strict_types=1);

namespace App\Tests\Load;

use App\Exception\Infrastructure\InfrastructureException;
use Doctrine\DBAL\Exception;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use function getenv;
use function is_string;
use function parse_url;
use function rawurldecode;
use const PHP_URL_HOST;
use const PHP_URL_PATH;

#[AsCommand(name: 'balances:load')]
final class LoadCommand extends Command
{
    public function __construct(
        private readonly Coordinator $coordinator,
        private readonly Ledger $ledger,
        private readonly Sender $sender,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        foreach (['id', 'scenario', 'count', 'rate', 'workers', 'publishers'] as $name) {
            $this->addArgument($name, InputArgument::REQUIRED);
        }
        $this->addOption('final', description: 'Check the database after consumers stop');
        $this->addOption('send', mode: InputOption::VALUE_REQUIRED, description: 'Internal sender phase');
        $this->addOption('rejected', mode: InputOption::VALUE_REQUIRED, description: 'Debit ID for replay');
    }

    /** @throws Exception|InfrastructureException */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $database = getenv('DATABASE_URL') ?: '';
        $broker = getenv('AMQP_URL') ?: '';
        if (getenv('APP_ENV') !== 'load'
            || parse_url($database, PHP_URL_HOST) !== 'load-postgres'
            || parse_url($database, PHP_URL_PATH) !== '/balances_load'
            || parse_url($broker, PHP_URL_HOST) !== 'load-rabbitmq'
            || rawurldecode((string)parse_url($broker, PHP_URL_PATH)) !== '//balances_test'
        ) {
            throw new RuntimeException('Unsafe load environment');
        }

        $argument = static function (string $name) use ($input): string {
            $value = $input->getArgument($name);
            return is_string($value) ? $value : throw new RuntimeException("Invalid argument $name");
        };
        $options = Options::parse(
            $argument('scenario'),
            $argument('count'),
            $argument('rate'),
            $argument('workers'),
            $argument('publishers'),
        );
        $plan = new Scenario($argument('id'), $options);
        $send = $input->getOption('send');
        if (is_string($send)) {
            $journal = getenv('LOAD_JOURNAL') ?: throw new RuntimeException('Missing coordinator journal');
            $rejected = $input->getOption('rejected');
            $this->sender->send($plan, Phase::from($send), $journal, is_string($rejected) ? $rejected : '');
        } elseif ($input->getOption('final')) {
            $this->ledger->assertEmptyQueues();
            $output->writeln('final outbox=0 failed=0');
        } else {
            $this->ledger->assertFreshDatabase();
            $this->coordinator->run($plan);
        }
        return self::SUCCESS;
    }
}
