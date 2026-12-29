<?php

declare(strict_types=1);

namespace App\Exception\Infrastructure;

use App\Enum\MessageValidationError;

use App\Exception\ErrorKey;
use RuntimeException;
use Throwable;

final class InfrastructureException extends RuntimeException
{
    public function __construct(
        public readonly ErrorKey $error,
        ?Throwable $previous = null,
        public readonly ?MessageValidationError $reason = null,
        public readonly ?string $field = null,
    ) {
        parent::__construct($error->value, 0, $previous);
    }
}
