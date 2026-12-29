<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\RabbitMq;

use App\Exception\Infrastructure\InfrastructureException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Exchange\AMQPExchangeType;

final readonly class RabbitMqTopology
{
    public const string EVENTS = 'balance.events';
    public const string COMMANDS = 'balance.commands';
    public const string AUDIT = 'balance.audit';
    public const string DEFAULT_EXCHANGE = '';
    public const string FANOUT_KEY = '';

    public function __construct(private RabbitMqConnection $connection)
    {
    }

    /** @throws AMQPExceptionInterface|InfrastructureException */
    public function setup(): void
    {
        $channel = $this->connection->getOrOpenChannel();
        $channel->queue_declare(self::COMMANDS, false, true, false, false);
        $channel->exchange_declare(self::EVENTS, AMQPExchangeType::FANOUT, false, true, false);
        $channel->queue_declare(self::AUDIT, false, true, false, false);
        $channel->queue_bind(self::AUDIT, self::EVENTS);
    }
}
