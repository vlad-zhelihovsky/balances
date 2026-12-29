<?php

declare(strict_types=1);

namespace App\Entrypoint\Command\Example;

use App\Dto\Message\BalanceOperationDto;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\RabbitMq\DemoEventProbe;
use Doctrine\DBAL\Exception as DatabaseException;
use Generator;
use JsonException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use Random\RandomException;
use RuntimeException;
use function array_map;
use function array_sum;
use function array_values;
use function count;
use function sprintf;

final readonly class DemoScenario
{
    public const array SERIES = ['EUR' => 1, 'USD' => 5, 'GBP' => 10];
    public const int CHECKS_PER_SERIES = 9;
    private const string BUSINESS = 'business';
    private const array SCENARIOS = ['credit', 'debit', 'transfer', 'reserve', 'confirm', 'cancel', 'duplicate', self::BUSINESS];

    public function __construct(
        private ExampleScenarioLoader $loader,
        private BalanceMessageCodec $codec,
        private DemoEventProbe $probe,
        private DemoResultVerifier $verifier,
    ) {
    }

    /**
     * @return Generator<string,string,void,array{deliveries:int, operations:int, rejected:int}>
     * @throws InfrastructureException|JsonException|RandomException|RuntimeException|DatabaseException|AMQPExceptionInterface
     */
    public function runAndVerifyScenarios(string $run): Generator
    {
        $series = [];
        $batches = [[], [], []];
        $rejections = [];
        foreach (self::SERIES as $currency => $factor) {
            $commands = $this->commands($run, $currency, $factor);
            $series[$currency] = $commands;
            // Each batch contains only commands that can be handled concurrently.
            // Replay the debit only after RabbitMQ has delivered its first result.
            $batches[2][] = $commands['debit'][1];
            foreach ($commands as $name => $messages) {
                foreach ($messages as $step => $message) {
                    $phase = match ($name) {
                        'duplicate' => 0,
                        self::BUSINESS => 2,
                        default => $step,
                    };
                    $batches[$phase][] = $message;
                }
            }
            [$overdraft, $self] = $commands[self::BUSINESS];
            $rejections[$overdraft->operationId] = ErrorKey::InsufficientFunds;
            $rejections[$self->operationId] = ErrorKey::SelfTransfer;
        }
        $events = $this->probe->publishBatchesAndVerifyEvents(array_values($batches), $rejections);

        foreach ($series as $currency => $commands) {
            yield from $this->verifier->verifySeries($commands, $currency, self::SERIES[$currency]);
        }
        $this->verifier->verifyEventCount(count($series), $events);
        yield 'Outbox' => sprintf('%d events verified in RabbitMQ', $events);

        return [
            'deliveries' => array_sum(array_map('count', $batches)),
            'operations' => $events,
            'rejected' => count($rejections),
        ];
    }

    /**
     * @return array<string,list<BalanceOperationDto>>
     * @throws InfrastructureException|JsonException|RandomException|RuntimeException
     */
    private function commands(string $run, string $currency, int $factor): array
    {
        $examples = $this->loader->load();
        $commands = [];
        foreach (self::SCENARIOS as $name) {
            foreach ($examples[$name][ExampleScenarioLoader::MESSAGES] as $body) {
                $source = $this->codec->decodeCommand($body);
                $commands[$name][] = new BalanceOperationDto(
                    $run . '-' . $source->operationId,
                    $source->type,
                    $source->userId,
                    $source->recipientId,
                    $source->currency === null ? null : $currency,
                    $source->amountInMinorUnits === null ? null : $source->amountInMinorUnits * $factor,
                    $source->holdId,
                );
            }
        }

        return $commands;
    }
}
