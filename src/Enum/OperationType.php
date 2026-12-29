<?php

declare(strict_types=1);

namespace App\Enum;

enum OperationType: string
{
    case Credit = 'credit';
    case Debit = 'debit';
    case Transfer = 'transfer';
}
