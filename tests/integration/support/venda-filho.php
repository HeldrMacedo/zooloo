<?php

declare(strict_types=1);

/**
 * Processo filho dos testes de corrida de venda: roda `BilheteRestService::registrar` com o Adianti
 * real no banco `teste`, numa conexão própria, e imprime uma linha JSON com a resposta ou o erro.
 * Uso: php venda-filho.php <base64(json do $param)>
 */

$root = dirname(__DIR__, 3);
chdir($root);

require_once $root . '/tests/bootstrap.php';
require_once $root . '/init.php';

$param = json_decode((string) base64_decode($argv[1] ?? '', true), true);

try {
    $r = BilheteRestService::registrar($param);
    $saida = ['ok' => true, 'jb_id' => $r['jb_id'], 'bilhete_numero' => $r['bilhete_numero'], 'reenvio' => $r['reenvio'], 'resposta' => $r];
} catch (Throwable $e) {
    $saida = ['ok' => false, 'erro' => $e->getMessage()];
}

echo json_encode($saida) . PHP_EOL;
