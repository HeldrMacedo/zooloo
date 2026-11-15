<?php

declare(strict_types=1);

/**
 * Suíte de integração: Adianti real + banco `teste` (nunca `applications`).
 * Uso: php tests/integration/run.php   (ou composer test:integration)
 */

$root = dirname(__DIR__, 2);
chdir($root);

require_once $root . '/tests/bootstrap.php';
require_once $root . '/init.php';
require_once __DIR__ . '/fixtures.php';

$testFiles = glob(__DIR__ . '/*.test.php') ?: [];
sort($testFiles);

foreach ($testFiles as $file) {
    require_once $file;
}

exit(runTests());
