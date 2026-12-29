<?php

declare(strict_types=1);

namespace App\ValueObject;

use App\Enum\OperationStatus;
use App\Enum\OperationType;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;

final readonly class OperationState
{
    /** @throws BusinessException */
    public function __construct(
        public Identifier $operationId,
        public OperationType $type,
        public ?Identifier $userId = null,
        public ?Money $amount = null,
        public ?Identifier $recipientId = null,
        public ?Identifier $holdId = null,
        public OperationStatus $status = OperationStatus::Pending,
        public ?ErrorKey $error = null,
    ) {
        $this->assertValidFields();
        if (($status === OperationStatus::Rejected) !== ($error !== null)) {
            throw new BusinessException(ErrorKey::InvalidState);
        }
    }

    /** @throws BusinessException */
    public function owner(): Identifier
    {
        return $this->userId ?? throw new BusinessException(ErrorKey::InvalidIdentifier);
    }

    /** @throws BusinessException */
    public function recipient(): Identifier
    {
        return $this->recipientId ?? throw new BusinessException(ErrorKey::InvalidIdentifier);
    }

    /** @throws BusinessException */
    public function amount(): Money
    {
        return $this->amount ?? throw new BusinessException(ErrorKey::InvalidAmount);
    }

    /** @throws BusinessException */
    public function holdId(): Identifier
    {
        return $this->holdId ?? throw new BusinessException(ErrorKey::InvalidIdentifier);
    }

    public function hasSameParametersAs(self $operation): bool
    {
        return $this->operationId->value === $operation->operationId->value
            && $this->type === $operation->type
            && $this->userId?->value === $operation->userId?->value
            && $this->recipientId?->value === $operation->recipientId?->value
            && $this->amount?->currency->value === $operation->amount?->currency->value
            && $this->amount?->amountInMinorUnits === $operation->amount?->amountInMinorUnits
            && $this->holdId?->value === $operation->holdId?->value;
    }

    /** @throws BusinessException */
    public function assertTransferAllowed(): void
    {
        if ($this->type === OperationType::Transfer && $this->userId?->value === $this->recipientId?->value) {
            throw new BusinessException(ErrorKey::SelfTransfer);
        }
    }

    /** @throws BusinessException */
    public function succeeded(): self
    {
        $this->assertPending();

        return new self($this->operationId, $this->type, $this->userId, $this->amount, $this->recipientId, $this->holdId, OperationStatus::Succeeded);
    }

    /** @throws BusinessException */
    public function rejected(ErrorKey $error): self
    {
        $this->assertPending();

        return new self($this->operationId, $this->type, $this->userId, $this->amount, $this->recipientId, $this->holdId, OperationStatus::Rejected, $error);
    }

    /** @throws BusinessException */
    public function assertPending(): void
    {
        if ($this->status !== OperationStatus::Pending) {
            throw new BusinessException(ErrorKey::InvalidState);
        }
    }

    /** @throws BusinessException */
    private function assertValidFields(): void
    {
        $needsAmount = $this->type->requiresAmount();
        $needsRecipient = $this->type === OperationType::Transfer;
        $needsHold = $this->type->requiresHold();
        if ($this->hasWrongPresence($this->userId, $needsAmount)
            || $this->hasWrongPresence($this->recipientId, $needsRecipient)
            || $this->hasWrongPresence($this->holdId, $needsHold)
        ) {
            throw new BusinessException(ErrorKey::InvalidIdentifier);
        }

        if ($this->amount?->amountInMinorUnits === 0 || $this->hasWrongPresence($this->amount, $needsAmount)) {
            throw new BusinessException(ErrorKey::InvalidAmount);
        }
    }

    private function hasWrongPresence(Identifier|Money|null $value, bool $required): bool
    {
        $present = $value !== null;

        return $present !== $required;
    }
}
