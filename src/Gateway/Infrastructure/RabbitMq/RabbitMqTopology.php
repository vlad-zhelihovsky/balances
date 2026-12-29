<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\RabbitMq;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Messenger\Retry\CommandRetryStrategy;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Wire\AMQPTable;

final readonly class RabbitMqTopology
{
    public const string EVENTS = 'balance.events';
    public const string COMMANDS = 'balance.commands';
    public const string RETRY_QUEUE_PREFIX = self::COMMANDS . '.retry.';
    public const string AUDIT = 'balance.audit';
    public const string DEFAULT_EXCHANGE = '';
    public const string FANOUT_KEY = '';

    private const string MESSAGE_TTL = 'x-message-ttl';
    private const array RETRY_QUEUE_ARGUMENTS = [
        'x-queue-type' => 'quorum',
        'x-overflow' => 'reject-publish',
        'x-dead-letter-strategy' => 'at-least-once',
        'x-dead-letter-exchange' => self::DEFAULT_EXCHANGE,
        'x-dead-letter-routing-key' => self::COMMANDS,
    ];

    public function __construct(private RabbitMqConnection $connection)
    {
    }

    /** @throws AMQPExceptionInterface|InfrastructureException */
    public function setup(): void
    {
        $channel = $this->connection->getOrOpenChannel();
        $channel->queue_declare(self::COMMANDS, false, true, false, false);
        foreach (CommandRetryStrategy::DELAYS_MS as $delay) {
            $channel->queue_declare(
                self::RETRY_QUEUE_PREFIX . $delay,
                durable: true,
                auto_delete: false,
                arguments: new AMQPTable(self::RETRY_QUEUE_ARGUMENTS + [self::MESSAGE_TTL => $delay]),
            );
        }
        $channel->exchange_declare(self::EVENTS, AMQPExchangeType::FANOUT, false, true, false);
        $channel->queue_declare(self::AUDIT, false, true, false, false);
        $channel->queue_bind(self::AUDIT, self::EVENTS);
    }
}
