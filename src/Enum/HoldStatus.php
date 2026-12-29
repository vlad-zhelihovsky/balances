<?php

declare(strict_types=1);

namespace App\Enum;

enum HoldStatus: string
{
    case Active = 'active';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
}
