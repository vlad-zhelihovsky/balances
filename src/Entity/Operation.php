<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\OperationStatus;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Repository\Infrastructure\OperationRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OperationRepository::class)]
#[ORM\Table(schema: 'business')]
#[ORM\UniqueConstraint(name: self::UNIQUE_ID, columns: ['operation_id'])]
#[ORM\Index(name: 'idx_operation_status', columns: ['status'])]
class Operation
{
    public const string UNIQUE_ID = 'uniq_operation_operation_id';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\Column(
        type: Types::DATETIMETZ_IMMUTABLE,
        insertable: false,
        updatable: false,
        options: ['default' => 'CURRENT_TIMESTAMP'],
        generated: 'INSERT',
    )]
    private ?DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $operationId;

    #[ORM\Column(length: 16)]
    private OperationType $type;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $userId;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $recipientId;

    #[ORM\Column(length: 3, nullable: true)]
    private ?string $currency;

    /** Amount in minor currency units. */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $amount;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $holdId;

    #[ORM\Column(length: 16)]
    private OperationStatus $status = OperationStatus::Pending;

    #[ORM\Column(length: 128, nullable: true)]
    private ?ErrorKey $errorKey = null;

    public function __construct(
        string $operationId,
        OperationType $type,
        ?string $userId,
        ?string $recipientId,
        ?string $currency,
        ?int $amount,
        ?string $holdId,
    ) {
        $this->operationId = $operationId;
        $this->type = $type;
        $this->userId = $userId;
        $this->recipientId = $recipientId;
        $this->currency = $currency;
        $this->amount = $amount;
        $this->holdId = $holdId;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function createdAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function type(): OperationType
    {
        return $this->type;
    }

    public function operationId(): string
    {
        return $this->operationId;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function recipientId(): ?string
    {
        return $this->recipientId;
    }

    public function currency(): ?string
    {
        return $this->currency;
    }

    public function amount(): ?int
    {
        return $this->amount;
    }

    public function holdId(): ?string
    {
        return $this->holdId;
    }

    public function status(): OperationStatus
    {
        return $this->status;
    }

    public function errorKey(): ?ErrorKey
    {
        return $this->errorKey;
    }

    public function updateResult(OperationStatus $status, ?ErrorKey $error): void
    {
        $this->status = $status;
        $this->errorKey = $error;
    }
}
