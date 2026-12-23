<?php

declare(strict_types=1);

/**
 * Roda um runner de testes coletando cobertura com pcov.
 * Uso: php tests/coverage-wrap.php <runner.php> <saida.json>
 */

[$_, $runner, $saida] = $argv + [null, null, null];
if (!$runner || !$saida) {
    fwrite(STDERR, "uso: php tests/coverage-wrap.php <runner.php> <saida.json>\n");
    exit(2);
}

$alvos = array_map(
    fn (string $f) => dirname(__DIR__) . '/' . $f,
    array_merge(require __DIR__ . '/coverage-targets.php', array_keys(require __DIR__ . '/coverage-fora-do-alvo.php'))
);

register_shutdown_function(function () use ($saida, $alvos) {
    \pcov\stop();
    $dados = \pcov\collect(\pcov\inclusive, array_values(array_filter($alvos, 'file_exists')));
    file_put_contents($saida, json_encode($dados));
});

\pcov\start();
require $runner;
