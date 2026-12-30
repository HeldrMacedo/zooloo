<?php

declare(strict_types=1);

/**
 * Roda as suítes unitária e de integração com pcov e aplica o gate de cobertura
 * (>= 90% de linhas) nos arquivos de tests/coverage-targets.php. Mostra também quanto falta aos de
 * tests/coverage-fora-do-alvo.php. Só PHP: o corpo das triggers e funções SQL não é medido aqui.
 *
 * Uso: php scripts/coverage.php   (ou composer coverage)
 */

const MINIMO = 90.0;

if (!extension_loaded('pcov')) {
    fwrite(STDERR, "pcov não instalado (veja Dockerfile).\n");
    exit(1);
}

$root = dirname(__DIR__);
$alvos = require $root . '/tests/coverage-targets.php';
$foraDoAlvo = require $root . '/tests/coverage-fora-do-alvo.php';

// Antes das suítes, para não esperar minutos por um erro de lista.
$semClassificacao = array_diff(arquivosDoEscopo($root), $alvos, array_keys($foraDoAlvo));
$foraSemArquivo = array_filter(array_keys($foraDoAlvo), fn (string $f) => !is_file("{$root}/{$f}"));
$repetidos = array_intersect($alvos, array_keys($foraDoAlvo));
if ($semClassificacao || $foraSemArquivo || $repetidos) {
    fwrite(STDERR, "Ajuste tests/coverage-targets.php ou tests/coverage-fora-do-alvo.php:\n");
    foreach (['sem classificação' => $semClassificacao, 'não existe mais' => $foraSemArquivo, 'nas duas listas' => $repetidos] as $motivo => $arquivos) {
        foreach ($arquivos as $arquivo) {
            fwrite(STDERR, "  {$arquivo}: {$motivo}\n");
        }
    }
    exit(1);
}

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
foreach ($alvos as $alvo) {
    [$pct, $descobertas] = medir($coletas, "{$root}/{$alvo}");
    $ok = $pct >= MINIMO; // sem arredondar: 89,99% reprova
    $falhou = $falhou || !$ok;
    $detalhe = is_file("{$root}/{$alvo}") ? 'linhas sem cobertura: ' . implode(',', $descobertas) : '(arquivo inexistente)';
    printf("%s %6.2f%%  %s%s\n", $ok ? '[OK]  ' : '[FAIL]', $pct, $alvo, $ok ? '' : '  ' . $detalhe);
}

echo PHP_EOL . '== fora do gate (tests/coverage-fora-do-alvo.php)' . PHP_EOL;
foreach ($foraDoAlvo as $arquivo => $motivo) {
    [$pct] = medir($coletas, "{$root}/{$arquivo}");
    printf("[--]   %6.2f%%  %s  %s\n", $pct, $arquivo, $pct >= MINIMO ? 'já passa do mínimo: mova para os alvos' : $motivo);
}

exit($falhou ? 1 : 0);

/** Telas e serviços próprios. As pastas do template (admin, communication, log, public) não entram. */
function arquivosDoEscopo(string $root): array
{
    $arquivos = [];
    foreach (['app/control', 'app/service/auth', 'app/service/jb', 'app/service/rest', 'app/service/site'] as $pasta) {
        $itens = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$pasta}", FilesystemIterator::SKIP_DOTS));
        foreach ($itens as $item) {
            $arquivo = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
            if ($item->getExtension() === 'php' && !preg_match('#^app/control/(admin|communication|log|public)/#', $arquivo)) {
                $arquivos[] = $arquivo;
            }
        }
    }
    sort($arquivos);
    return $arquivos;
}

/** @return array{float, int[]} percentual de linhas cobertas e as linhas descobertas, somando as suítes */
function medir(array $coletas, string $caminho): array
{
    $linhas = [];
    foreach ($coletas as $coleta) {
        foreach ($coleta[$caminho] ?? [] as $linha => $hits) {
            $linhas[$linha] = max($linhas[$linha] ?? -1, (int) $hits);
        }
    }
    $descobertas = array_keys(array_filter($linhas, fn (int $hits) => $hits <= 0));
    $total = count($linhas);
    return [$total > 0 ? ($total - count($descobertas)) * 100 / $total : 0.0, $descobertas];
}
