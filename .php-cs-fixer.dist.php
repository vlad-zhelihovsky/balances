<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return new Config()
    ->setRules([
        '@PSR2' => true,
        'global_namespace_import' => ['import_classes' => true, 'import_functions' => true, 'import_constants' => true],
        'declare_strict_types' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const']],
        'no_unused_imports' => true,
        'new_expression_parentheses' => true,
    ])
    ->setRiskyAllowed(true)
    ->setFinder(new Finder()->in(['src', 'config', 'migrations', 'tests'])->append(['bin/console']));
