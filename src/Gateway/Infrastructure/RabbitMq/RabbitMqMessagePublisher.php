<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\RabbitMq;

use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

final readonly class RabbitMqMessagePublisher implements MessagePublisherInterface
{
    public const string HEADERS = 'application_headers';
    private const string CONTENT_TYPE = 'content_type';
    private const string JSON = 'application/json';
    private const string DELIVERY_MODE = 'delivery_mode';

    public function __construct(private RabbitMqConnection $connection)
    {
    }

    /**
     * @param array<string,int> $headers
     * @throws InfrastructureException
     */
    public function publishAndWaitForConfirmation(string $body, string $exchange, string $routingKey, array $headers = []): void
    {
        try {
            $channel = $this->connection->getOrOpenChannel();
            $confirmed = false;
            $returned = false;
            $channel->set_ack_handler(static function () use (&$confirmed): void {
                $confirmed = true;
            });
            $channel->set_nack_handler(static function () use (&$confirmed): void {
                $confirmed = false;
            });
            $channel->set_return_listener(static function () use (&$returned): void {
                $returned = true;
            });
            $message = $this->createPersistentMessage($body, $headers);
            $channel->basic_publish($message, $exchange, $routingKey, true);
            $channel->wait_for_pending_acks_returns(5);
        } catch (Throwable $exception) {
            $this->connection->disconnect();
            throw new InfrastructureException(ErrorKey::PublishFailed, $exception);
        }

        if (!$confirmed || $returned) {
            throw new InfrastructureException(ErrorKey::PublishFailed);
        }
    }

    /** @param array<string,int> $headers */
    private function createPersistentMessage(string $body, array $headers): AMQPMessage
    {
        return new AMQPMessage($body, [
            self::CONTENT_TYPE => self::JSON,
            self::DELIVERY_MODE => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            self::HEADERS => new AMQPTable($headers),
        ]);
    }
}
