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
    private const string MONEY = 'money';
    private const string COMPLETION = 'completion';
    private const string TRANSFER = 'transfer';
    private const string NO_RECIPIENT = 'noRecipient';
    private const string HOLD = 'hold';
    private const string NO_HOLD = 'noHold';

    public function __construct(
        #[ValidIdentifier]
        public string $operationId,
        public OperationType $type,
        #[Assert\NotNull(groups: [self::MONEY])]
        #[Assert\IsNull(groups: [self::COMPLETION])]
        #[ValidIdentifier]
        public ?string $userId = null,
        #[Assert\NotNull(groups: [self::TRANSFER])]
        #[Assert\IsNull(groups: [self::NO_RECIPIENT])]
        #[ValidIdentifier]
        public ?string $recipientId = null,
        #[Assert\NotBlank(groups: [self::MONEY])]
        #[Assert\IsNull(groups: [self::COMPLETION])]
        #[Assert\Regex(CurrencyCode::PATTERN)]
        public ?string $currency = null,
        #[SerializedName(self::AMOUNT)]
        #[Assert\NotNull(groups: [self::MONEY])]
        #[Assert\IsNull(groups: [self::COMPLETION])]
        #[Assert\Positive]
        public ?int $amountInMinorUnits = null,
        #[Assert\NotNull(groups: [self::HOLD])]
        #[Assert\IsNull(groups: [self::NO_HOLD])]
        #[ValidIdentifier]
        public ?string $holdId = null,
    ) {
    }

    /** @return list<string> */
    #[Ignore]
    public function getGroupSequence(): array
    {
        return [
            $this->type->requiresAmount() ? self::MONEY : self::COMPLETION,
            $this->type === OperationType::Transfer ? self::TRANSFER : self::NO_RECIPIENT,
            $this->type->requiresHold() ? self::HOLD : self::NO_HOLD,
            'BalanceOperationDto',
        ];
    }
}
