<?php

declare(strict_types=1);

namespace App\Repository\Contract;

use App\Entity\Account;
use App\ValueObject\CurrencyCode;
use App\ValueObject\Identifier;

interface AccountRepositoryInterface
{
    public function add(Account $account): void;

    public function findForUpdate(Identifier $userId, CurrencyCode $currency): ?Account;

}
