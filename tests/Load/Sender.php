<?php

declare(strict_types=1);

namespace App\Tests\Load;

use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqConnection;
use App\Gateway\Infrastructure\RabbitMq\RabbitMqTopology;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;
use function fclose;
use function file_put_contents;
use function fopen;
use function fwrite;
use function hrtime;
use function intdiv;
use function max;
use function min;
use function usleep;

final readonly class Sender
{
    private const int WINDOW = 100;
    private const int CONFIRM_TIMEOUT = 10;

    public function __construct(private RabbitMqConnection $connection, private BalanceMessageCodec $codec)
    {
    }

    /** @throws InfrastructureException */
    public function send(Scenario $plan, Phase $phase, string $path, string $rejectedId): void
    {
        $rate = $phase->measured() ? $plan->options->rate : 0;
        // At low rates cap a batch at roughly a quarter second of traffic.
        $window = $rate ? min(self::WINDOW, max(1, intdiv($rate, 4))) : self::WINDOW;
        $sent = $ack = $first = $end = 0;
        $journal = fopen($path, 'x');
        if (!$journal) {
            throw new RuntimeException('Journal unavailable');
        }
        try {
            $channel = $this->connection->getOrOpenChannel();
            $channel->set_ack_handler(static function () use (&$ack): void {
                ++$ack;
            });
            $channel->set_nack_handler(static function (): never {
                throw new RuntimeException('Broker NACK');
            });
            $channel->set_return_listener(static function (): never {
                throw new RuntimeException('Unroutable command');
            });

            foreach ($plan->commands($phase, $rejectedId) as $command) {
                $message = new AMQPMessage($this->codec->encodeCommand($command), [
                    'content_type' => 'application/json',
                    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    'message_id' => $command->operationId,
                ]);
                if ($rate && $sent) {
                    $this->pace($first, $sent, $rate);
                }
                $now = hrtime(true);
                $channel->basic_publish($message, RabbitMqTopology::DEFAULT_EXCHANGE, RabbitMqTopology::COMMANDS, true);
                $first = $first ?: $now;
                ++$sent;
                fwrite($journal, "$command->operationId $now\n");
                if ($sent % $window === 0) {
                    $end = $this->confirm($channel, $sent, $ack, $path);
                }
            }
            if ($sent % $window !== 0) {
                $end = $this->confirm($channel, $sent, $ack, $path);
            }
            fwrite($journal, "! $sent $ack $end\n");
        } finally {
            fclose($journal);
            $this->connection->disconnect();
        }
    }

    private function pace(int $first, int $sent, int $rate): void
    {
        $due = $first + intdiv($sent * 1_000_000_000, $rate);
        $wait = $due - hrtime(true);
        if ($wait > 0) {
            usleep(intdiv($wait, 1000));
        }
    }

    private function confirm(AMQPChannel $channel, int $sent, int &$ack, string $path): int
    {
        $channel->wait_for_pending_acks_returns(self::CONFIRM_TIMEOUT);
        $end = hrtime(true);
        if (file_put_contents($path . '.ack', (string)$ack) === false || $sent !== $ack) {
            throw new RuntimeException("sent=$sent ack=$ack");
        }
        return $end;
    }
}
