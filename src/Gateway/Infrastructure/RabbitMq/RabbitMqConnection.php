<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\RabbitMq;

use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use SensitiveParameter;
use Throwable;
use function microtime;

final class RabbitMqConnection
{
    private ?AMQPChannel $channel = null;
    private ?AMQPStreamConnection $connection = null;

    public function __construct(
        #[SensitiveParameter]
        private readonly string $url,
        private readonly AmqpConnectionFactory $amqpConnectionFactory = new AmqpConnectionFactory(),
    ) {
    }

    /** @throws InfrastructureException */
    public function getOrOpenChannel(): AMQPChannel
    {
        if ($this->channel !== null && $this->connection !== null) {
            if ($this->isConnectionAlive($this->connection, $this->channel)) {
                return $this->channel;
            }
            $this->disconnect();
        }
        try {
            $this->connection = $this->amqpConnectionFactory->open($this->url);
            $channel = $this->connection->channel();
            $channel->confirm_select();

            return $this->channel = $channel;
        } catch (Throwable $exception) {
            $this->disconnect();
            throw new InfrastructureException(ErrorKey::BrokerUnavailable, $exception);
        }
    }

    private function isConnectionAlive(AMQPStreamConnection $connection, AMQPChannel $channel): bool
    {
        // Idle Outbox workers can miss heartbeats while polling PostgreSQL.
        $heartbeat = $connection->getHeartbeat();

        return $channel->is_open()
            && ($heartbeat <= 0 || microtime(true) - $connection->getLastActivity() < $heartbeat);
    }

    public function disconnect(): void
    {
        try {
            $this->connection?->close();
        } catch (Throwable) {
            // The connection may already have been closed by RabbitMQ.
        }
        $this->channel = null;
        $this->connection = null;
    }
}
