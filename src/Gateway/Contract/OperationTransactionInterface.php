<?php

declare(strict_types=1);

namespace App\Gateway\Contract;

use Throwable;

interface OperationTransactionInterface
{
    /**
     * @param callable(): void $processNewOperation
     * @param callable(Throwable): void $onDuplicate Runs in a fresh transaction after rollback.
     * @throws Throwable
     */
    public function execute(callable $processNewOperation, callable $onDuplicate): void;
}
