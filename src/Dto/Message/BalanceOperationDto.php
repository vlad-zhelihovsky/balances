<?php

declare(strict_types=1);

namespace App\Dto\Message;

use App\Enum\OperationType;
use App\Validator\ValidIdentifier;
use App\ValueObject\CurrencyCode;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\GroupSequenceProviderInterface;

#[Assert\GroupSequenceProvider]
final readonly class BalanceOperationDto implements GroupSequenceProviderInterface
{
    public const string AMOUNT = 'amountMinor';
    private const string TRANSFER = 'transfer';
    private const string NO_RECIPIENT = 'noRecipient';

    public function __construct(
        #[ValidIdentifier]
        public string $operationId,
        public OperationType $type,
        #[Assert\NotNull]
        #[ValidIdentifier]
        public ?string $userId = null,
        #[Assert\NotNull(groups: [self::TRANSFER])]
        #[Assert\IsNull(groups: [self::NO_RECIPIENT])]
        #[ValidIdentifier]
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

    /** @return list<string> */
    #[Ignore]
    public function getGroupSequence(): array
    {
        return [
            $this->type === OperationType::Transfer ? self::TRANSFER : self::NO_RECIPIENT,
            'BalanceOperationDto',
        ];
    }
}
