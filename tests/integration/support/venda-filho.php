<?php

declare(strict_types=1);

/**
 * Processo filho dos testes de corrida de venda: roda `BilheteRestService::registrar` com o Adianti
 * real no banco `teste`, numa conexão própria, e imprime uma linha JSON com a resposta ou o erro.
 * `__metodo` (opcional) escolhe a operação: `registrar` (padrão), `cancelar`, `resolverPendencia` (resposta: `{ok, resposta}`) ou
 * `remarcar` (`VendasPorSorteioList::onSalvarData`; resposta: `{ok, saida}` com o JS emitido).
 * Uso: php venda-filho.php <base64(json do $param)>
 */

$root = dirname(__DIR__, 3);
chdir($root);

require_once $root . '/tests/bootstrap.php';
require_once $root . '/init.php';

$param = json_decode((string) base64_decode($argv[1] ?? '', true), true);

$metodo = $param['__metodo'] ?? 'registrar';

try {
    if ($metodo === 'remarcar') {
        ob_start();
        (new VendasPorSorteioList())->onSalvarData($param);
        echo json_encode(['ok' => true, 'saida' => (string) ob_get_clean()]) . PHP_EOL;
        exit(0);
    }
    if ($metodo === 'cancelar') {
        echo json_encode(['ok' => true, 'resposta' => BilheteRestService::cancelar($param)]) . PHP_EOL;
        exit(0);
    }
    if ($metodo === 'resolverPendencia') {
        echo json_encode(['ok' => true, 'resposta' => BilheteRestService::resolverPendencia($param)]) . PHP_EOL;
        exit(0);
    }
    $r = BilheteRestService::registrar($param);
    $saida = ['ok' => true, 'jb_id' => $r['jb_id'], 'bilhete_numero' => $r['bilhete_numero'], 'reenvio' => $r['reenvio'], 'resposta' => $r];
} catch (Throwable $e) {
    $saida = ['ok' => false, 'erro' => $e->getMessage()];
}

echo json_encode($saida) . PHP_EOL;
