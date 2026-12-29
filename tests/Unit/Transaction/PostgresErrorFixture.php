<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transaction;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class PostgresErrorFixture
{
    private const string DIAGNOSTIC = 'duplicate key value violates unique constraint "%s"';

    public static function uniqueViolation(string $constraint, string $detail = ''): UniqueConstraintViolationException
    {
        $message = sprintf(self::DIAGNOSTIC, $constraint) . $detail;
        $error = new class($message) extends AbstractException {};

        return new UniqueConstraintViolationException($error, null);
    }
}
