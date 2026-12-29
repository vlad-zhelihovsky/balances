<?php

declare(strict_types=1);

namespace App\Tests\Load;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use RuntimeException;
use function is_array;
use function is_string;
use function json_decode;
use function ksort;
use const JSON_THROW_ON_ERROR;

final readonly class EventValidator
{
    public function __construct(private BalanceMessageCodec $codec)
    {
    }

    /**
     * @param array<string, BalanceOperationDto> $commands
     * @throws InfrastructureException
     */
    public function validate(string $body, Options $options, array $commands): BalanceEventDto
    {
        $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !is_string($payload['operationId'] ?? null)) {
            throw new RuntimeException('Invalid event');
        }
        $id = $payload['operationId'];
        $command = $commands[$id] ?? throw new RuntimeException("Unexpected event $id");

        // For competing debits the winning IDs depend on worker scheduling.
        $error = match ($options->scenario) {
            'retry' => ErrorKey::HoldNotFound,
            'hot-account' => $command->type === OperationType::Debit
                && ($payload['errorCode'] ?? null) === ErrorKey::InsufficientFunds->value
                ? ErrorKey::InsufficientFunds : null,
            default => null,
        };
        $event = new BalanceEventDto($id, $command, $error);
        $expected = json_decode($this->codec->encodeEvent($event), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($expected)) {
            throw new RuntimeException('Invalid expected event');
        }
        ksort($expected);
        ksort($payload);
        Ledger::check($id, $expected, $payload);
        return $event;
    }
}
