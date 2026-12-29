<?php

declare(strict_types=1);

namespace App\Validator;

use App\ValueObject\Identifier;
use Attribute;
use Symfony\Component\Validator\Constraints as Assert;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class ValidIdentifier extends Assert\Compound
{
    /** @return list<Assert\NotBlank|Assert\Length|Assert\Regex> */
    protected function getConstraints(array $options): array
    {
        return [
            new Assert\NotBlank(allowNull: true),
            new Assert\Length(max: Identifier::MAX_LENGTH, countUnit: Assert\Length::COUNT_BYTES),
            new Assert\Regex(Identifier::PATTERN),
        ];
    }
}
