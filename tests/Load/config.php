<?php

declare(strict_types=1);

namespace App\Tests\Load;

use RuntimeException;
use function is_array;
use function is_string;
use function json_decode;
use function str_starts_with;
use function stream_get_contents;
use const JSON_THROW_ON_ERROR;
use const STDIN;

$config = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (!is_array($config) || $config['name'] !== $argv[1] || !is_array($config['services']) || !is_array($config['volumes'])) {
    throw new RuntimeException('Invalid project');
}
$services = $config['services'];
$php = $services['php'] ?? null;
$build = is_array($php) ? $php['build'] ?? null : null;
if (!is_array($build) || $build['target'] !== 'test') {
    throw new RuntimeException('Invalid load build target');
}
foreach (['php', 'worker', 'publisher'] as $name) {
    $service = $services[$name];
    if (!is_array($service) || !empty($service['volumes']) || $service['image'] !== $argv[2]
        || !is_array($service['environment']) || $service['environment']['APP_ENV'] !== 'load') {
        throw new RuntimeException("Invalid $name configuration");
    }
}
foreach (['postgres', 'rabbitmq'] as $name) {
    if (!is_array($services[$name]) || !empty($services[$name]['ports'])) {
        throw new RuntimeException("Unexpected ports $name");
    }
}
foreach ($config['volumes'] as $volume) {
    if (!is_array($volume) || !is_string($volume['name']) || !str_starts_with($volume['name'], $argv[1] . '_') || !empty($volume['external'])) {
        throw new RuntimeException('Unexpected volume');
    }
}
