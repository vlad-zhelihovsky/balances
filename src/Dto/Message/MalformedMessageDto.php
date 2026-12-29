<?php

declare(strict_types=1);

namespace App\Dto\Message;

use App\Enum\MessageValidationError;
use function base64_decode;
use function base64_encode;

final readonly class MalformedMessageDto
{
    public function __construct(
        public string $encodedBody,
        public ?MessageValidationError $reason = null,
        public ?string $field = null,
    ) {
    }

    public static function fromBody(string $body, ?MessageValidationError $reason = null, ?string $field = null): self
    {
        return new self(base64_encode($body), $reason, $field);
    }

    // A rejected AMQP body can contain arbitrary bytes, including invalid UTF-8.
    public function body(): string
    {
        return base64_decode($this->encodedBody);
    }
}
