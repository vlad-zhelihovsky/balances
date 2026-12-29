<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use DomainException;
use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;
use RuntimeException;

final class Boundaries
{
    private const string VALUES = 'App\ValueObject';
    private const string ENTRYPOINT = 'App\Entrypoint';
    private const string MAPPERS = 'App\Mapper';
    private const string SERVICES = 'App\Service';
    private const string ENTITIES = 'App\Entity';
    private const string DTO = 'App\Dto';
    private const string DOMAIN_ERRORS = 'App\Exception\Domain';
    private const string TECHNICAL_ERRORS = 'App\Exception\Infrastructure';
    private const string REPOSITORIES = 'App\Repository\Infrastructure';
    private const string GATEWAYS = 'App\Gateway\Infrastructure';
    private const string DOCTRINE = 'Doctrine';
    private const string SYMFONY = 'Symfony';
    private const string AMQP = 'PhpAmqpLib';

    public function testValues(): Rule
    {
        return PHPat::rule()->classes(Selector::inNamespace(self::VALUES))
            ->shouldNot()->dependOn()->classes(
                Selector::inNamespace(self::MAPPERS),
                Selector::inNamespace(self::DTO),
                Selector::inNamespace('App\Repository'),
                Selector::inNamespace(self::DOCTRINE),
                Selector::inNamespace(self::SYMFONY),
                Selector::inNamespace(self::AMQP),
                Selector::inNamespace(self::ENTRYPOINT),
                Selector::inNamespace(self::ENTITIES),
                Selector::inNamespace(self::SERVICES),
            );
    }

    public function testEntitiesOnlyStoreState(): Rule
    {
        return PHPat::rule()->classes(Selector::inNamespace(self::ENTITIES))
            ->shouldNot()->dependOn()->classes(
                Selector::inNamespace(self::DTO),
                Selector::inNamespace(self::VALUES),
                Selector::inNamespace(self::SERVICES),
                Selector::inNamespace(self::DOMAIN_ERRORS),
            );
    }

    public function testServices(): Rule
    {
        return PHPat::rule()->classes(Selector::inNamespace(self::SERVICES))
            ->shouldNot()->dependOn()->classes(
                Selector::inNamespace(self::ENTRYPOINT),
                Selector::inNamespace(self::REPOSITORIES),
                Selector::inNamespace(self::GATEWAYS),
                Selector::inNamespace(self::AMQP),
            );
    }

    public function testBusinessErrors(): Rule
    {
        return PHPat::rule()->classes(Selector::inNamespace(self::DOMAIN_ERRORS))
            ->should()->extend()->classes(Selector::classname(DomainException::class));
    }

    public function testTechnicalErrors(): Rule
    {
        return PHPat::rule()->classes(Selector::inNamespace(self::TECHNICAL_ERRORS))
            ->should()->extend()->classes(Selector::classname(RuntimeException::class));
    }

    public function testEntrypoints(): Rule
    {
        return PHPat::rule()->classes(Selector::inNamespace(self::ENTRYPOINT))
            ->shouldNot()->dependOn()->classes(Selector::inNamespace(self::ENTITIES), Selector::inNamespace(self::REPOSITORIES));
    }
}
