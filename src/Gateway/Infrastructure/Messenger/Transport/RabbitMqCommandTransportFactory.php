<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Transport;

use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;

/** @implements TransportFactoryInterface<RabbitMqCommandTransport> */
final readonly class RabbitMqCommandTransportFactory implements TransportFactoryInterface
{
    private const string DSN = 'balances://commands';

    public function __construct(private RabbitMqCommandTransport $commandTransport)
    {
    }

    /** @param array<string,mixed> $options */
    public function supports(string $dsn, array $options): bool
    {
        return $dsn === self::DSN;
    }

    /** @param array<string,mixed> $options */
    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): RabbitMqCommandTransport
    {
        return $this->commandTransport;
    }
}
