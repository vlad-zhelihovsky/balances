<?php

declare(strict_types=1);

namespace App\Dto\Message;

use App\Enum\OperationType;
use App\Validator\ValidIdentifier;
use App\ValueObject\CurrencyCode;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class BalanceOperationDto
{
    public const string AMOUNT = 'amountMinor';

    public function __construct(
        #[ValidIdentifier]
        public string $operationId,
        public OperationType $type,
        #[Assert\NotNull]
        #[ValidIdentifier]
        public ?string $userId = null,
        #[Assert\IsNull]
        public ?string $recipientId = null,
        #[Assert\NotBlank]
        #[Assert\Regex(CurrencyCode::PATTERN)]
        public ?string $currency = null,
        #[SerializedName(self::AMOUNT)]
        #[Assert\NotNull]
        #[Assert\Positive]
        public ?int $amountInMinorUnits = null,
        #[Assert\IsNull]
        public ?string $holdId = null,
    ) {
    }
}
