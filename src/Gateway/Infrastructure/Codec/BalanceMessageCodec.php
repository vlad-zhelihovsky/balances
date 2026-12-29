<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Codec;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Enum\MessageValidationError as Reason;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use JsonException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Throwable;
use function array_is_list;
use function array_key_exists;
use function array_search;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match_all;
use function strlen;
use function substr_count;
use const JSON_THROW_ON_ERROR;

final readonly class BalanceMessageCodec
{
    private const int MAX_BYTES = 16384;
    private const int JSON_DEPTH = 8;
    private const int VERSION = 1;
    private const string VERSION_FIELD = 'version';
    private const string AMOUNT_PROPERTY = 'amountInMinorUnits';
    private const string AMOUNT = BalanceOperationDto::AMOUNT;
    private const string FIELD_PATTERN = '~("(?:[^"\\\\]++|\\\\.)*+")\s*:~';
    private const string EVENT_ID = 'eventId';
    private const string TYPE = 'type';
    private const string OPERATION_TYPE = 'operationType';
    private const string RESULT = 'result';
    private const string ERROR_CODE = 'errorCode';
    private const string EVENT_PREFIX = 'balance.';
    private const string APPLIED = 'applied';
    private const string REJECTED = 'rejected';

    public function __construct(
        #[Autowire(service: 'serializer')]
        private NormalizerInterface&DenormalizerInterface $serializer,
        private ValidatorInterface $validator,
    ) {
    }

    /** @throws InfrastructureException */
    public function decodeCommand(string $body): BalanceOperationDto
    {
        $data = $this->decodeFields($body);
        $command = $this->createCommand($data);
        $this->validateCommand($command, $data);

        return $command;
    }

    /**
     * @return array<mixed>
     * @throws InfrastructureException
     */
    private function decodeFields(string $body): array
    {
        if (strlen($body) > self::MAX_BYTES) {
            $this->fail(Reason::MessageTooLarge);
        }
        try {
            $data = json_decode($body, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->fail(Reason::InvalidJson, previous: $exception);
        }
        if (!is_array($data) || array_is_list($data)) {
            $this->fail(Reason::InvalidStructure);
        }
        $this->checkDuplicateFields($body, count($data));
        if (!array_key_exists(self::VERSION_FIELD, $data)) {
            $this->fail(Reason::MissingField, self::VERSION_FIELD);
        }
        if ($data[self::VERSION_FIELD] !== self::VERSION) {
            $reason = is_int($data[self::VERSION_FIELD]) ? Reason::InvalidFieldValue : Reason::InvalidFieldType;
            $this->fail($reason, self::VERSION_FIELD);
        }
        unset($data[self::VERSION_FIELD]);

        // Only the wire name is valid. The DTO stores the exact integer, JSON carries digits.
        if (array_key_exists(self::AMOUNT_PROPERTY, $data)) {
            $this->fail(Reason::UnexpectedField, self::AMOUNT_PROPERTY);
        }
        if (array_key_exists(self::AMOUNT, $data)) {
            $amount = $data[self::AMOUNT];
            if (!is_string($amount)) {
                $this->fail(Reason::InvalidFieldType, self::AMOUNT);
            }
            if ((string) (int) $amount !== $amount) {
                $this->fail(Reason::InvalidFieldValue, self::AMOUNT);
            }
            $data[self::AMOUNT] = (int) $amount;
        }

        return $data;
    }

    /**
     * @param array<mixed> $data
     * @throws InfrastructureException
     */
    private function createCommand(array $data): BalanceOperationDto
    {
        try {
            return $this->serializer->denormalize($data, BalanceOperationDto::class, context: [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
            ]);
        } catch (MissingConstructorArgumentsException $exception) {
            $this->fail(Reason::MissingField, $exception->getMissingConstructorArguments()[0], $exception);
        } catch (ExtraAttributesException $exception) {
            $this->fail(Reason::UnexpectedField, (string) $exception->getExtraAttributes()[0], $exception);
        } catch (NotNormalizableValueException $exception) {
            $field = $exception->getPath();
            $reason = is_string($data[$field] ?? null) ? Reason::InvalidFieldValue : Reason::InvalidFieldType;
            $this->fail($reason, $field, $exception);
        }
    }

    /**
     * @param array<mixed> $data
     * @throws InfrastructureException
     */
    private function validateCommand(BalanceOperationDto $command, array $data): void
    {
        $violations = $this->validator->validate($command);
        if ($violations->has(0)) {
            $violation = $violations->get(0);
            $field = $violation->getPropertyPath();
            $field = $field === self::AMOUNT_PROPERTY ? self::AMOUNT : $field;
            $reason = match (true) {
                !array_key_exists($field, $data) => Reason::MissingField,
                $data[$field] === null => Reason::InvalidFieldType,
                $violation->getCode() === Assert\IsNull::NOT_NULL_ERROR => Reason::UnexpectedField,
                $violation->getCode() === Assert\Length::TOO_LONG_ERROR => Reason::IdentifierTooLong,
                default => Reason::InvalidFieldValue,
            };
            $this->fail($reason, $field);
        }
        // A forbidden field must be absent, even when explicitly set to null.
        $nullField = array_search(null, $data, true);
        if ($nullField !== false) {
            $this->fail(Reason::UnexpectedField, (string) $nullField);
        }
    }

    /** @throws InfrastructureException */
    private function checkDuplicateFields(string $body, int $count): void
    {
        // json_decode collapses repeated keys, including escaped spellings of the same key.
        if (substr_count($body, ':') === $count) {
            return;
        }
        preg_match_all(self::FIELD_PATTERN, $body, $matches);
        $seen = [];
        foreach ($matches[1] as $key) {
            /** @var string $field The body is valid JSON and FIELD_PATTERN captures a quoted key. */
            $field = json_decode($key);
            if (isset($seen[$field])) {
                $this->fail(Reason::DuplicateField, $field);
            }
            $seen[$field] = true;
        }
    }

    /** @throws InfrastructureException */
    private function fail(Reason $reason, ?string $field = null, ?Throwable $previous = null): never
    {
        throw new InfrastructureException(ErrorKey::InvalidMessage, $previous, $reason, $field);
    }

    /** @throws InfrastructureException */
    public function encodeCommand(BalanceOperationDto $command): string
    {
        return $this->encode($this->commandFields($command));
    }

    /** @throws InfrastructureException */
    public function encodeEvent(BalanceEventDto $event): string
    {
        $result = $event->error === null ? self::APPLIED : self::REJECTED;

        return $this->encode([
            self::EVENT_ID => $event->eventId,
            self::TYPE => self::EVENT_PREFIX . $result,
            self::OPERATION_TYPE => $event->command->type->value,
            self::RESULT => $result,
            self::ERROR_CODE => $event->error?->value,
        ] + $this->commandFields($event->command));
    }

    /** @return array<string, string|int> */
    private function commandFields(BalanceOperationDto $command): array
    {
        /** @var array<string, string|int> $fields */
        $fields = $this->serializer->normalize($command, context: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
        if (isset($fields[self::AMOUNT])) {
            $fields[self::AMOUNT] = (string) $fields[self::AMOUNT];
        }

        return [self::VERSION_FIELD => self::VERSION] + $fields;
    }

    /**
     * @param array<string, string|int|null> $fields
     * @throws InfrastructureException
     */
    private function encode(array $fields): string
    {
        try {
            return json_encode($fields, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InfrastructureException(ErrorKey::MessageEncodingFailed, $exception);
        }
    }
}
