<?php

declare(strict_types=1);

namespace App\Exception\Domain;

use App\Exception\ErrorKey;
use DomainException;

final class BusinessException extends DomainException
{
    public function __construct(public readonly ErrorKey $error)
    {
        parent::__construct($error->value);
    }
}
