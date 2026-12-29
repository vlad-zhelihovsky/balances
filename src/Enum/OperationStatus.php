<?php

declare(strict_types=1);

namespace App\Enum;

enum OperationStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Rejected = 'rejected';
}
