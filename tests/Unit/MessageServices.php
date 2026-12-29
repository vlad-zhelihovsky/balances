<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Gateway\Infrastructure\Codec\BalanceMessageCodec;
use App\Gateway\Infrastructure\Messenger\Serializer\StoredMessageGuard;
use Symfony\Component\Messenger\Transport\Serialization\Serializer as MessengerSerializer;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;

final class MessageServices
{
    public static function codec(): BalanceMessageCodec
    {
        return new BalanceMessageCodec(self::serializer(), Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator());
    }

    public static function storage(): StoredMessageGuard
    {
        return new StoredMessageGuard(new MessengerSerializer(self::serializer()), Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator());
    }

    private static function serializer(): Serializer
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer([
            new BackedEnumNormalizer(),
            new DateTimeNormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer($metadata, new MetadataAwareNameConverter($metadata), propertyTypeExtractor: new ReflectionExtractor()),
        ], [new JsonEncoder()]);
    }
}
