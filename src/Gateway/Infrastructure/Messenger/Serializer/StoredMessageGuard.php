<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\Messenger\Serializer;

use App\Dto\Message\BalanceEventDto;
use App\Dto\Message\BalanceOperationDto;
use App\Dto\Message\MalformedMessageDto;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use function count;
use function in_array;

#[AsDecorator(decorates: 'messenger.transport.symfony_serializer')]
final readonly class StoredMessageGuard implements SerializerInterface
{
    private const array TYPES = [BalanceOperationDto::class, BalanceEventDto::class, MalformedMessageDto::class];

    public function __construct(
        #[AutowireDecorated]
        private SerializerInterface $serializer,
        private ValidatorInterface $validator,
    ) {
    }

    /** @throws InfrastructureException */
    public function decode(array $encodedEnvelope): Envelope
    {
        if (!in_array($encodedEnvelope['headers']['type'] ?? null, self::TYPES, true)) {
            throw new InfrastructureException(ErrorKey::IncompatibleMessage);
        }
        try {
            $envelope = $this->serializer->decode($encodedEnvelope);
        } catch (MessageDecodingFailedException $exception) {
            // DoctrineReceiver deletes the row on MessageDecodingFailedException, even on find().
            throw new InfrastructureException(ErrorKey::IncompatibleMessage, $exception);
        }

        if (count($this->validator->validate($envelope->getMessage()))) {
            throw new InfrastructureException(ErrorKey::IncompatibleMessage);
        }

        return $envelope;
    }

    /** @throws InfrastructureException */
    public function encode(Envelope $envelope): array
    {
        if (!in_array($envelope->getMessage()::class, self::TYPES, true)) {
            throw new InfrastructureException(ErrorKey::IncompatibleMessage);
        }

        return $this->serializer->encode($envelope);
    }
}
