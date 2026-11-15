<?php

declare(strict_types=1);

/**
 * Roda as suítes unitária e de integração com pcov e aplica o gate de cobertura
 * (>= 90% de linhas) nos arquivos de tests/coverage-targets.php.
 *
 * Uso: php scripts/coverage.php   (ou composer coverage)
 */

const MINIMO = 90.0;

if (!extension_loaded('pcov')) {
    fwrite(STDERR, "pcov não instalado (veja Dockerfile).\n");
    exit(1);
}

$root = dirname(__DIR__);
$tmp = $root . '/tmp';
$suites = [
    'unit'        => $root . '/tests/run.php',
    'integration' => $root . '/tests/integration/run.php',
];

$falhou = false;
$coletas = [];
foreach ($suites as $nome => $runner) {
    $json = "{$tmp}/coverage-{$nome}.json";
    @unlink($json);
    echo "== suíte {$nome}" . PHP_EOL;
    passthru(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/coverage-wrap.php')
        . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($json),
        $code
    );
    if ($code !== 0) {
        $falhou = true;
        echo "suíte {$nome} falhou (exit {$code})" . PHP_EOL;
    }
    $coletas[] = is_file($json) ? (json_decode((string) file_get_contents($json), true) ?: []) : [];
}

echo PHP_EOL . "== cobertura (mínimo " . MINIMO . "% de linhas)" . PHP_EOL;
foreach (require $root . '/tests/coverage-targets.php' as $alvo) {
    $caminho = $root . '/' . $alvo;
    $linhas = [];
    foreach ($coletas as $coleta) {
        foreach ($coleta[$caminho] ?? [] as $linha => $hits) {
            $linhas[$linha] = max($linhas[$linha] ?? -1, (int) $hits);
        }
    }
    $total = count($linhas);
    $cobertas = count(array_filter($linhas, fn ($h) => $h > 0));
    $pct = $total > 0 ? round($cobertas * 100 / $total, 1) : 0.0;
    $ok = $pct >= MINIMO;
    $falhou = $falhou || !$ok;
    $descobertas = array_keys(array_filter($linhas, fn ($h) => $h <= 0));
    printf(
        "%s %6.1f%%  %s%s\n",
        $ok ? '[OK]  ' : '[FAIL]',
        $pct,
        $alvo,
        is_file($caminho) ? ($ok || !$descobertas ? '' : '  linhas sem cobertura: ' . implode(',', $descobertas)) : '  (arquivo inexistente)'
    );
}

exit($falhou ? 1 : 0);
