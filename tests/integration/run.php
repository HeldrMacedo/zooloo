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

if (!fx_travar_suite(fx_pdo())) {
    fwrite(STDERR, "Outra suíte de integração já está rodando no banco teste (ou a última consulta de uma interrompida ainda não terminou).\n");
    exit(1);
}
fx_sincronizar_sequencias(fx_pdo());
fx_apagar_sobras(fx_pdo());
fx_guardar_originais(fx_pdo());

$codigo = runTests();
if ($codigo === 0) { // com falha, a cópia fica e a próxima execução restaura
    fx_pdo()->exec('DROP SCHEMA suite_originais CASCADE');
}
exit($codigo);
