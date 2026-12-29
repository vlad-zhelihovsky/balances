<?php

declare(strict_types=1);

namespace App\Tests\Unit\Gateway;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Dto\Message\MalformedMessageDto;
use App\Enum\MessageValidationError;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Messenger\Stamp\QueuedAtStamp;
use App\Tests\Unit\MessageServices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;

final class WireCodecTest extends TestCase
{
    private const string CREDIT = '{"version":1,"operationId":"course-refund-863","type":"credit","userId":"student-472","currency":"DKK","amountMinor":"9223372036854775807"}';
    private const string ESCAPED_CREDIT = ' { "amount\u004dinor" : "9223372036854775807", "currency":"DKK","userId":"student-472","type":"credit","operationId":"course-refund-863","version":1 } ';
    private const string EVENT = '{"eventId":"course-refund-863","type":"balance.rejected","operationType":"credit","result":"rejected","errorCode":"balance_overflow","version":1,"operationId":"course-refund-863","userId":"student-472","currency":"DKK","amountMinor":"9223372036854775807"}';
    private const string OPERATION = 'course-refund-863';
    private const string USER = 'student-472';
    private const string CURRENCY = 'DKK';
    private const string HEADERS = 'headers';
    private const string BODY = 'body';
    private const string INVALID = 'broken';
    private const string INVALID_UTF8_BYTE_FOR_JSON_ENCODING = "\xff";
    private const string LEGACY_FAILED = __DIR__ . '/fixtures/legacy-failed.txt';
    private const string LEGACY_OUTBOX = __DIR__ . '/fixtures/legacy-outbox.txt';
    private const int TIMESTAMP = 1760000000;
    private const array INVALID_BODIES = [
        '{', 'null', '[]', '{"version":"1"}', '{"version":1,"type":"future"}',
        '{"version":1,"operationId":"attempt-728","type":"confirm","holdId":"slot-318","userId":null}',
        '{"version":1,"operationId":"attempt-728","type":"cancel","holdId":"slot 318"}',
        '{"version":1,"operationId":"attempt-728","type":"reserve","userId":"student-472","currency":"DKK","amountMinor":"1"}',
        '{"version":1,"operationId":"attempt-728","type":"transfer","currency":"DKK","userId":"student-472","amountMinor":"1"}',
        '{"version":1,"operationId":"attempt-728","type":"credit","userId":"student-472","currency":"DKK","amountMinor":"4718","amountMinor":"9236"}',
        '{"version":1,"operationId":"attempt-728","type":"credit","userId":"student-472","currency":"DKK","amountMinor":"4718","amount\u004dinor":"4718"}',
        '{"version":1,"operationId":"attempt-728","type":"confirm","type":"cancel","holdId":"slot-318"}',
        '{"version":2,"version":1,"operationId":"attempt-728","type":"confirm","holdId":"slot-318"}',
        '{"version":1,"operationId":"attempt-728","type":"cancel","holdId":"slot-318","holdId":"slot-319"}',
    ];
    private const string MAX_VALUE = '"9223372036854775807"';
    private const array INVALID_AMOUNTS = ['""', 'null', 'true', '0', '1', '1.2', '"1e3"', '"0"', '"01"', '"-1"', '"+2"', '" 1"', '"9223372036854775808"'];

    /** @throws InfrastructureException */
    public function testExactRoundTripAtBigintLimit(): void
    {
        $codec = MessageServices::codec();
        $command = new BalanceOperationDto(self::OPERATION, OperationType::Credit, self::USER, currency: self::CURRENCY, amountInMinorUnits: PHP_INT_MAX);
        self::assertEquals($command, $codec->decodeCommand(self::CREDIT));
        self::assertEquals($command, $codec->decodeCommand(self::ESCAPED_CREDIT));
        self::assertSame(self::CREDIT, $codec->encodeCommand($command));
        self::assertSame(self::EVENT, $codec->encodeEvent(new BalanceEventDto(self::OPERATION, $command, ErrorKey::BalanceOverflow)));
    }

    /** @throws InfrastructureException */
    public function testStorageEncodingRejectsInvalidMetadata(): void
    {
        $message = MalformedMessageDto::fromBody(self::INVALID, field: self::INVALID_UTF8_BYTE_FOR_JSON_ENCODING);
        $this->expectException(NotEncodableValueException::class);
        MessageServices::storage()->encode(new Envelope($message));
    }

    /** @return iterable<array{string}> */
    public static function invalid(): iterable
    {
        foreach (self::INVALID_BODIES as $body) {
            yield [$body];
        }
        foreach (self::INVALID_AMOUNTS as $amount) {
            yield [str_replace(self::MAX_VALUE, $amount, self::CREDIT)];
        }
    }

    /** @throws InfrastructureException */
    #[DataProvider('invalid')]
    public function testMalformedDataIsNotABusinessRefusal(string $body): void
    {
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage(ErrorKey::InvalidMessage->value);
        MessageServices::codec()->decodeCommand($body);
    }

    /** @throws InfrastructureException */
    public function testLegacyEnvelopesAreRejected(): void
    {
        foreach ([self::LEGACY_FAILED, self::LEGACY_OUTBOX] as $path) {
            $body = file_get_contents($path);
            self::assertIsString($body);
            try {
                MessageServices::storage()->decode([self::BODY => $body]);
                self::fail();
            } catch (InfrastructureException $exception) {
                self::assertSame(ErrorKey::IncompatibleMessage, $exception->error);
            }
        }
    }

    /** @throws InfrastructureException */
    public function testCorruptedStampDoesNotSignalDeletion(): void
    {
        $serializer = MessageServices::storage();
        $command = MessageServices::codec()->decodeCommand(self::CREDIT);
        $stored = $serializer->encode(new Envelope($command));
        $stored[self::HEADERS]['X-Message-Stamp-' . RedeliveryStamp::class] = self::INVALID;

        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage(ErrorKey::IncompatibleMessage->value);
        $serializer->decode($stored);
    }

    /** @throws InfrastructureException */
    public function testRetriesPreserveAge(): void
    {
        $event = new BalanceEventDto(self::OPERATION, MessageServices::codec()->decodeCommand(self::CREDIT), null);
        $serializer = MessageServices::storage();
        $stored = $serializer->encode(new Envelope($event, [new QueuedAtStamp(self::TIMESTAMP)]));
        self::assertSame(BalanceEventDto::class, $stored[self::HEADERS]['type'] ?? null);
        $decoded = $serializer->decode($stored);
        self::assertEquals($event, $decoded->getMessage());
        $retry = $serializer->decode($serializer->encode($decoded->with(new RedeliveryStamp(12))));
        self::assertSame(self::TIMESTAMP, $retry->last(QueuedAtStamp::class)?->timestamp);
        self::assertSame(12, RedeliveryStamp::getRetryCountFromEnvelope($retry));
    }

    /** @throws InfrastructureException */
    public function testIncompatibleBodyDoesNotSignalDeletion(): void
    {
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage(ErrorKey::IncompatibleMessage->value);
        MessageServices::storage()->decode([self::BODY => self::INVALID]);
    }

    /** @throws InfrastructureException */
    public function testFailedCommandPreservesOriginalDeliveryAndError(): void
    {
        $command = MessageServices::codec()->decodeCommand(self::CREDIT);
        $failure = new SentToFailureTransportStamp('commands');
        $details = new ErrorDetailsStamp(InfrastructureException::class, '0', ErrorKey::BrokerUnavailable->value);
        $envelope = new Envelope($command, [new TransportMessageIdStamp(self::OPERATION), $failure, $details, new RedeliveryStamp(3), new RedeliveryStamp(0)]);
        $serializer = MessageServices::storage();
        $decoded = $serializer->decode($serializer->encode($envelope));
        self::assertEquals($command, $decoded->getMessage());
        self::assertEquals($failure, $decoded->last($failure::class));
        self::assertEquals($details, $decoded->last($details::class));
        self::assertSame([3, 0], array_map(static fn (RedeliveryStamp $stamp): int => $stamp->getRetryCount(), $decoded->all(RedeliveryStamp::class)));
        self::assertEquals(new TransportMessageIdStamp(self::OPERATION), $decoded->last(TransportMessageIdStamp::class));
    }

    /** @throws InfrastructureException */
    public function testMalformedBinaryBodyAndReasonSurviveStorage(): void
    {
        $serializer = MessageServices::storage();
        $message = MalformedMessageDto::fromBody(self::INVALID_UTF8_BYTE_FOR_JSON_ENCODING, MessageValidationError::InvalidFieldType, 'amountMinor');
        $stored = $serializer->encode(new Envelope($message));
        self::assertEquals($message, $serializer->decode($stored)->getMessage());
    }

    /** @throws InfrastructureException */
    public function testUnsupportedMessageCannotBeStored(): void
    {
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage(ErrorKey::IncompatibleMessage->value);
        MessageServices::storage()->encode(new Envelope(new stdClass()));
    }

    /** @return iterable<array{string}> */
    public static function invalidStorage(): iterable
    {
        yield [self::INVALID];
        yield ['{"eventId":"wrong","command":{"operationId":"a","type":"cancel","holdId":"h"},"errorCode":null}'];
        yield ['{"eventId":"a","command":{"operationId":"a","type":"transfer"},"errorCode":null}'];
        yield ['{"eventId":"a","command":{"operationId":"a","type":"cancel","holdId":" "},"errorCode":null}'];
    }

    /** @throws InfrastructureException */
    #[DataProvider('invalidStorage')]
    public function testInvalidStoredDataIsPreserved(string $body): void
    {
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage(ErrorKey::IncompatibleMessage->value);
        MessageServices::storage()->decode([self::BODY => $body, self::HEADERS => ['type' => BalanceEventDto::class]]);
    }

    /** @return iterable<array{string,MessageValidationError,?string}> */
    public static function invalidLimits(): iterable
    {
        yield [str_pad(self::CREDIT, 16385), MessageValidationError::MessageTooLarge, null];
        yield ['{"version":1,"type":"cancel","holdId":"a"}', MessageValidationError::MissingField, 'operationId'];
        yield ['{"version":1,"operationId":"0","type":"transfer"}', MessageValidationError::MissingField, 'userId'];
        yield ['{"version":1,"operationId":"0","type":"cancel","holdId":"a","currency":null}', MessageValidationError::UnexpectedField, 'currency'];
        yield ['{"version":1,"operationId":"0","type":"cancel","holdId":"a","userId":"a"}', MessageValidationError::UnexpectedField, 'userId'];
        yield ['{"version":1,"operationId":"0","type":"confirm","holdId":null}', MessageValidationError::InvalidFieldType, 'holdId'];
        yield ['{"version":1,"operationId":"0","type":"confirm","holdId":"a","unknown":true}', MessageValidationError::UnexpectedField, 'unknown'];
        yield ['{"version":1,"operationId":"0","type":"invalid"}', MessageValidationError::InvalidFieldValue, 'type'];
        yield ['{"version":1,"operationId":123,"type":"confirm","holdId":"a"}', MessageValidationError::InvalidFieldType, 'operationId'];
        yield ['{"version":1,"operationId":"0","type":"confirm","holdId":"a","hold\u0049d":"b"}', MessageValidationError::DuplicateField, 'holdId'];
        yield [str_replace('amountMinor', 'amountInMinorUnits', self::CREDIT), MessageValidationError::UnexpectedField, 'amountInMinorUnits'];
        yield [str_replace(self::MAX_VALUE, '1', self::CREDIT), MessageValidationError::InvalidFieldType, 'amountMinor'];
        yield [str_replace(self::MAX_VALUE, '"0"', self::CREDIT), MessageValidationError::InvalidFieldValue, 'amountMinor'];
        yield [str_replace(',"amountMinor":' . self::MAX_VALUE, '', self::CREDIT), MessageValidationError::MissingField, 'amountMinor'];
        yield [str_replace('DKK', 'dkk', self::CREDIT), MessageValidationError::InvalidFieldValue, 'currency'];
        yield ['{}', MessageValidationError::InvalidStructure, null];
        yield ['{"type":"credit"}', MessageValidationError::MissingField, 'version'];
        yield ['{"version":2}', MessageValidationError::InvalidFieldValue, 'version'];
        yield [str_replace(self::OPERATION, str_repeat('a', 513), self::CREDIT), MessageValidationError::IdentifierTooLong, 'operationId'];
    }

    #[DataProvider('invalidLimits')]
    public function testValidationReportsReasonAndField(string $body, MessageValidationError $reason, ?string $field): void
    {
        try {
            MessageServices::codec()->decodeCommand($body);
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame($reason, $exception->reason);
            self::assertSame($field, $exception->field);
        }
    }
}
