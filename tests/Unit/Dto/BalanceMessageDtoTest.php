<?php

declare(strict_types=1);

namespace App\Tests\Unit\Dto;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class BalanceMessageDtoTest extends TestCase
{
    private const string OPERATION_ID = 'workshop-payout-482';
    private const string USER_ID = 'host-674';
    private const string RECIPIENT_ID = 'instructor-913';
    private const string CURRENCY = 'NOK';
    private const int AMOUNT = 46875;
    private const string HOLD_ID = 'studio-slot-742';
    private const string EVENT_ID = 'settlement-event-869';
    private const array EXPECTED_PROPERTIES = ['operationId', 'type', 'userId', 'recipientId', 'currency', 'amountInMinorUnits', 'holdId'];
    private const string CREDIT = 'credit';
    private const string DEBIT = 'debit';
    private const string TRANSFER = 'transfer';
    private const string RESERVE = 'reserve';
    private const string CONFIRM = 'confirm';
    private const string CANCEL = 'cancel';

    public function testCommandIsReadonlyWithOrderedPublicPropertiesAndNullDefaults(): void
    {
        $command = new BalanceOperationDto(self::OPERATION_ID, OperationType::Credit);

        self::assertTrue(new ReflectionClass($command)->isReadOnly());
        self::assertSame(
            self::EXPECTED_PROPERTIES,
            array_keys(get_object_vars($command)),
        );
        self::assertSame(self::OPERATION_ID, $command->operationId);
        self::assertSame(OperationType::Credit, $command->type);
        self::assertNull($command->userId);
        self::assertNull($command->recipientId);
        self::assertNull($command->currency);
        self::assertNull($command->amountInMinorUnits);
        self::assertNull($command->holdId);
    }

    public function testCommandRetainsAllProvidedFields(): void
    {
        $command = new BalanceOperationDto(
            self::OPERATION_ID,
            OperationType::Transfer,
            self::USER_ID,
            self::RECIPIENT_ID,
            self::CURRENCY,
            self::AMOUNT,
            self::HOLD_ID,
        );

        self::assertSame(self::USER_ID, $command->userId);
        self::assertSame(self::RECIPIENT_ID, $command->recipientId);
        self::assertSame(self::CURRENCY, $command->currency);
        self::assertSame(self::AMOUNT, $command->amountInMinorUnits);
        self::assertSame(self::HOLD_ID, $command->holdId);
    }

    public function testOperationTypesUseThePublicLowercaseValues(): void
    {
        self::assertSame(
            [self::CREDIT, self::DEBIT, self::TRANSFER, self::RESERVE, self::CONFIRM, self::CANCEL],
            array_map(static fn (OperationType $type): string => $type->value, OperationType::cases()),
        );
    }

    public function testEventKeepsItsCommandAndOptionalError(): void
    {
        $command = new BalanceOperationDto(self::OPERATION_ID, OperationType::Debit, self::USER_ID);
        $event = new BalanceEventDto(self::EVENT_ID, $command, ErrorKey::InsufficientFunds);

        self::assertTrue(new ReflectionClass($event)->isReadOnly());
        self::assertSame(self::EVENT_ID, $event->eventId);
        self::assertSame($command, $event->command);
        self::assertSame(ErrorKey::InsufficientFunds, $event->error);
    }
}
