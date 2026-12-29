<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Transport;

use App\Dto\Message\BalanceOperationDto;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\Messenger\Stamp\DeliveryStamp;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use LogicException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Message\AMQPMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Throwable;
use function is_array;
use function is_int;

final readonly class RabbitMqCommandTransport implements TransportInterface, MessageCountAwareInterface
{
    public function __construct(
        private RabbitMqConnection $receiver,
        private MessagePublisherInterface $publisher,
        private BalanceMessageCodec $balanceMessageCodec,
        private CommandEnvelopeFactory $envelopeFactory,
    ) {
    }

    /**
     * @return list<Envelope>
     * @throws TransportException
     */
    public function get(): iterable
    {
        try {
            $delivery = $this->receiver->getOrOpenChannel()->basic_get(RabbitMqTopology::COMMANDS);
        } catch (AMQPExceptionInterface|InfrastructureException $exception) {
            throw new TransportException(ErrorKey::BrokerUnavailable->value, previous: $exception);
        }
        if (!$delivery instanceof AMQPMessage) {
            return [];
        }

        return [$this->envelopeFactory->createFromDelivery($delivery)];
    }

    /** @throws InfrastructureException|TransportException */
    public function send(Envelope $envelope): Envelope
    {
        $command = $envelope->getMessage();
        if (!$command instanceof BalanceOperationDto) {
            throw new InfrastructureException(ErrorKey::InvalidMessage);
        }
        $body = $this->balanceMessageCodec->encodeCommand($command);
        try {
            $this->publisher->publishAndWaitForConfirmation(
                $body,
                RabbitMqTopology::DEFAULT_EXCHANGE,
                RabbitMqTopology::COMMANDS,
            );
        } catch (InfrastructureException $exception) {
            throw new TransportException($exception->error->value, previous: $exception);
        }

        return $envelope;
    }

    /** @throws InfrastructureException|LogicException|TransportException */
    public function ack(Envelope $envelope): void
    {
        try {
            $this->delivery($envelope)->ack();
        } catch (AMQPExceptionInterface $exception) {
            throw new TransportException(ErrorKey::BrokerUnavailable->value, previous: $exception);
        }
    }

    /** @throws InfrastructureException|LogicException|TransportException */
    public function reject(Envelope $envelope): void
    {
        try {
            $this->delivery($envelope)->reject(false);
        } catch (AMQPExceptionInterface $exception) {
            throw new TransportException(ErrorKey::BrokerUnavailable->value, previous: $exception);
        }
    }

    /** @throws InfrastructureException */
    public function getMessageCount(): int
    {
        try {
            $info = $this->receiver->getOrOpenChannel()->queue_declare(RabbitMqTopology::COMMANDS, true);
        } catch (Throwable $exception) {
            throw new InfrastructureException(ErrorKey::BrokerUnavailable, $exception);
        }
        if (!is_array($info) || !is_int($info[1])) {
            throw new InfrastructureException(ErrorKey::BrokerUnavailable);
        }

        return $info[1];
    }

    /** @throws InfrastructureException */
    private function delivery(Envelope $envelope): AMQPMessage
    {
        $stamp = $envelope->last(DeliveryStamp::class);
        if (!$stamp instanceof DeliveryStamp) {
            throw new InfrastructureException(ErrorKey::InvalidState);
        }

        return $stamp->delivery;
    }
}
