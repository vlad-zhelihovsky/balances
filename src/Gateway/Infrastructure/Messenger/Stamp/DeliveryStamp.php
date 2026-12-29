<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Stamp;

use PhpAmqpLib\Message\AMQPMessage;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

final readonly class DeliveryStamp implements NonSendableStampInterface
{
    public function __construct(public AMQPMessage $delivery)
    {
    }
}
