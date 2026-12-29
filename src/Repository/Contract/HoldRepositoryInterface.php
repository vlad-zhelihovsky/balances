<?php

declare(strict_types=1);

namespace App\Repository\Contract;

use App\Entity\Hold;
use App\ValueObject\Identifier;

interface HoldRepositoryInterface
{
    public function add(Hold $hold): void;

    public function exists(Identifier $holdId): bool;

    public function findWithAccountForUpdate(Identifier $holdId): ?Hold;
}
