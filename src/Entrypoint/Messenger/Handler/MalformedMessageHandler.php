<?php

declare(strict_types=1);

namespace App\Entrypoint\Messenger\Handler;

use App\Dto\Message\MalformedMessageDto;
use App\Exception\ErrorKey;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final class MalformedMessageHandler
{
    /** @throws UnrecoverableMessageHandlingException */
    public function __invoke(MalformedMessageDto $command): never
    {
        throw new UnrecoverableMessageHandlingException(ErrorKey::InvalidMessage->value);
    }
}
