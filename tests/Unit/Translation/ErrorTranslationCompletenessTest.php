<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation;

use App\Exception\ErrorKey;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ErrorTranslationCompletenessTest extends TestCase
{
    private const string EMPTY = '';
    private const string CATALOGUE = __DIR__ . '/../../../translations/errors.en.yaml';

    public function testEveryErrorKeyHasOneNonemptyEnglishTranslation(): void
    {
        $translations = Yaml::parseFile(self::CATALOGUE);
        self::assertIsArray($translations);

        $expectedKeys = array_map(static fn (ErrorKey $errorKey): string => $errorKey->value, ErrorKey::cases());
        $actualKeys = array_keys($translations);
        sort($expectedKeys);
        sort($actualKeys);

        self::assertSame($expectedKeys, $actualKeys);
        foreach ($translations as $translation) {
            self::assertIsString($translation);
            self::assertNotSame(self::EMPTY, trim($translation));
        }
    }
}
