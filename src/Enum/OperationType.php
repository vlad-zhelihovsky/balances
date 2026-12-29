<?php

declare(strict_types=1);

namespace App\Enum;

enum OperationType: string
{
    case Credit = 'credit';
    case Debit = 'debit';
    case Transfer = 'transfer';
    case Reserve = 'reserve';
    case Confirm = 'confirm';
    case Cancel = 'cancel';

    public function requiresAmount(): bool
    {
        return match ($this) {
            self::Credit, self::Debit, self::Transfer, self::Reserve => true,
            self::Confirm, self::Cancel => false,
        };
    }

    public function requiresHold(): bool
    {
        return $this === self::Reserve || !$this->requiresAmount();
    }
}
