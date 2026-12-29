<?php

declare(strict_types=1);

namespace App\Entrypoint\Command\Example;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\RabbitMq\DemoEventProbe;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use Random\RandomException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\When;
use function array_keys;
use function implode;
use function in_array;
use function is_string;
use function sprintf;

#[When(env: 'dev')]
#[When(env: 'demo')]
#[AsCommand(name: 'balances:examples', description: 'Publish example scenarios to RabbitMQ.')]
final class RunExamplesCommand extends Command
{
    // Wait for prerequisites only. The retry scenario intentionally sends confirm first.
    private const array PREREQUISITES = [
        'debit' => [0], 'transfer' => [0], 'reserve' => [0],
        'confirm' => [0, 1], 'cancel' => [0, 1], 'conflict' => [0], 'retry' => [1],
    ];
    private const string DESCRIPTION = 'Run a single named scenario.';
    private const string SEPARATOR = ', ';
    private const string SCENARIO = 'scenario';
    private const string UNKNOWN = 'Unknown scenario. Available scenarios: ';
    private const string OUTPUT = '%s [%s] %s';

    public function __construct(
        private readonly MessagePublisherInterface $messagePublisher,
        private readonly ExampleScenarioLoader $loader,
        private readonly DemoEventProbe $probe,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(self::SCENARIO, null, InputOption::VALUE_REQUIRED, self::DESCRIPTION);
    }

    /** @throws InfrastructureException|JsonException|RandomException|RuntimeException|AMQPExceptionInterface */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $scenarios = $this->loader->load();
        $selected = $input->getOption(self::SCENARIO);
        if ($selected !== null && (!is_string($selected) || !isset($scenarios[$selected]))) {
            $output->writeln(self::UNKNOWN . implode(self::SEPARATOR, array_keys($scenarios)));

            return self::INVALID;
        }

        foreach ($scenarios as $name => $scenario) {
            if ($selected !== null && $name !== $selected) {
                continue;
            }
            foreach ($scenario[ExampleScenarioLoader::MESSAGES] as $step => $body) {
                if (in_array($step, self::PREREQUISITES[$name] ?? [], true)) {
                    $this->probe->publishAndWait($body);
                } else {
                    $this->messagePublisher->publishAndWaitForConfirmation($body, RabbitMqTopology::DEFAULT_EXCHANGE, RabbitMqTopology::COMMANDS);
                }
                $output->writeln($body, OutputInterface::OUTPUT_RAW);
            }
            $output->writeln(sprintf(self::OUTPUT, $name, $scenario[ExampleScenarioLoader::ID], $scenario[ExampleScenarioLoader::EXPECTED]));
        }

        return self::SUCCESS;
    }
}
