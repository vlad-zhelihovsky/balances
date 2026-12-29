<?php

declare(strict_types=1);

namespace App\ValueObject;

use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use function preg_match;
use function strlen;

final readonly class Identifier
{
    public const int MAX_LENGTH = 512;
    public const string PATTERN = '/\A[A-Za-z0-9_-]+\z/';

    /** @throws BusinessException */
    public function __construct(public string $value)
    {
        if (strlen($value) > self::MAX_LENGTH || preg_match(self::PATTERN, $value) !== 1) {
            throw new BusinessException(ErrorKey::InvalidIdentifier);
        }
    }
}
