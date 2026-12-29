<?php

declare(strict_types=1);

namespace App\Entrypoint\Command\Example;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\When;
use Throwable;
use function bin2hex;
use function count;
use function hrtime;
use function random_bytes;
use function sprintf;

#[When(env: 'demo')]
#[When(env: 'test')]
#[AsCommand(name: 'balances:demo', description: 'Verify example operations through RabbitMQ and PostgreSQL.')]
final class DemoCommand extends Command
{
    private const string START = 'Balances demo · amounts in minor currency units';
    private const string PASS = '<info>[PASS]</info> %-18s %s';
    private const string FAIL = '<error>[FAIL]</error> %s';
    private const string SUMMARY = '%d/%d checks passed';

    public function __construct(
        private readonly DemoScenario $scenario,
        private readonly ?DemoActivity $activity = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $start = hrtime(true);
        $total = DemoScenario::CHECKS_PER_SERIES * count(DemoScenario::SERIES) + 1;
        $passed = 0;
        try {
            $output->writeln(self::START);
            $run = 'demo-' . bin2hex(random_bytes(6));
            $output->writeln('Run ' . $run);
            $offset = $this->activity?->logOffset() ?? 0;
            $checks = $this->scenario->runAndVerifyScenarios($run);
            foreach ($checks as $name => $detail) {
                if ($passed % DemoScenario::CHECKS_PER_SERIES === 0) {
                    $output->writeln('');
                }
                $output->writeln(sprintf(self::PASS, $name, $detail));
                ++$passed;
            }
            $stats = $checks->getReturn();
        } catch (Throwable $exception) {
            $output->writeln(sprintf(self::FAIL, $exception->getMessage()));
        }

        $output->writeln(sprintf(self::SUMMARY, $passed, $total));

        if (!isset($stats, $run, $offset) || $passed !== $total) {
            return self::FAILURE;
        }
        $output->writeln(sprintf(
            '%d deliveries · %d operations · %d applied · %d rejected · %.2f s',
            $stats['deliveries'],
            $stats['operations'],
            $stats['operations'] - $stats['rejected'],
            $stats['rejected'],
            (hrtime(true) - $start) / 1e9,
        ));
        if ($this->activity !== null) {
            $output->writeln($this->activity->report($run, $offset, $stats['deliveries'], $stats['operations']));
        }

        return self::SUCCESS;
    }
}
