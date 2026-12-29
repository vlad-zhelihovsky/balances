<?php

declare(strict_types=1);

namespace App\Tests\Load;

use InvalidArgumentException;
use function array_slice;
use function fwrite;
use const PHP_EOL;
use const STDERR;

require __DIR__ . '/Options.php';

try {
    Options::parse(...array_slice($argv, 1));
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
