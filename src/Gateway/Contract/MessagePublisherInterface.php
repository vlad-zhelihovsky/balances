<?php

declare(strict_types=1);

namespace App\Gateway\Contract;

use App\Exception\Infrastructure\InfrastructureException;

interface MessagePublisherInterface
{
    /**
     * @param array<string,int> $headers
     * @throws InfrastructureException
     */
    public function publishAndWaitForConfirmation(string $body, string $exchange, string $routingKey, array $headers = []): void;
}
