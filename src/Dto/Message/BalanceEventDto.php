<?php

declare(strict_types=1);

namespace App\Dto\Message;

use App\Exception\ErrorKey;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class BalanceEventDto
{
    public function __construct(
        #[Assert\EqualTo(propertyPath: 'command.operationId')]
        public string $eventId,
        #[Assert\Valid]
        public BalanceOperationDto $command,
        #[SerializedName('errorCode')]
        public ?ErrorKey $error,
    ) {
    }
}
