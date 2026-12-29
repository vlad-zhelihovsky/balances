<?php

declare(strict_types=1);

namespace App\ValueObject;

use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use function preg_match;

final readonly class CurrencyCode
{
    public const string PATTERN = '/\A[A-Z]{3}\z/';

    /** @throws BusinessException */
    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new BusinessException(ErrorKey::InvalidCurrency);
        }
    }
}
