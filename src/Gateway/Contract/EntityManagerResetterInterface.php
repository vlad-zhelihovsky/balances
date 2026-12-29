<?php

declare(strict_types=1);

namespace App\Gateway\Contract;

interface EntityManagerResetterInterface
{
    public function resetManager(): void;
}
