<?php

declare(strict_types=1);

namespace App\Enum;

enum OperationConflictType
{
    case DuplicateOperation;
    case ConcurrentAccountCreation;
    case ConcurrentHoldCreation;
    case Unknown;
}
