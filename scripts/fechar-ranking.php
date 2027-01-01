<?php

declare(strict_types=1);

/**
 * Pontua os palpites dos sorteios encerrados, fecha a semana vencida (segunda-feira, 12h), premia e avisa de brinde a vencer. Agendar a
 * cada minuto. Repetível: sem nada novo, não faz nada. Sai com 1 se algo falhar.
 *
 * Uso: php scripts/fechar-ranking.php
 */

if (PHP_SAPI !== 'cli') {
    exit('Access denied');
}
chdir(dirname(__DIR__));
require_once 'init.php';

['apurados' => $apurados, 'falhas' => $falhas] = Pontuacao::rodar();
$fechadas = $esperando = [];
try {
    ['fechadas' => $fechadas, 'esperando' => $esperando] = Ranking::fechar();
} catch (Throwable $e) {
    $falhas++;
    error_log('fechar-ranking: ' . SiteAuditoria::resumir($e));
}
// Esperar algumas horas é normal; um dia inteiro é resultado esquecido no painel.
$atrasadas = array_filter($esperando, fn (string $s) => Ranking::fechaEm($s)->modify('+1 day') < new DateTimeImmutable());
SiteSaude::bater('fechar-ranking', $falhas + count($atrasadas));
$avisos = Brinde::avisar();
echo "Sorteios pontuados: {$apurados}. Semanas fechadas: " . count($fechadas) . '. Esperando resultado: ' . (implode(', ', $esperando) ?: 'nenhuma') . ". Avisos de brinde: {$avisos}. Falhas: {$falhas}.\n";
exit($falhas > 0 ? 1 : 0);
