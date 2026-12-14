<?php

declare(strict_types=1);

/**
 * Barreiras do cancelamento pelo app (BilheteRestService::cancelar + PosVenda).
 */

/** Roda `$fn` com as colunas de cad_vendedor alteradas e devolve os valores originais no fim. */
function pv_com_flags(array $flags, callable $fn): void
{
    $pdo = fx_pdo();
    $vid = fx_vendedor($pdo)['vendedor_id'];
    $colunas = implode(', ', array_keys($flags));
    $antes = $pdo->query("SELECT {$colunas} FROM cad_vendedor WHERE vendedor_id = {$vid}")->fetch();
    $set = fn (array $valores) => $pdo->prepare(
        'UPDATE cad_vendedor SET ' . implode(', ', array_map(fn ($c) => "{$c} = :{$c}", array_keys($valores)))
        . " WHERE vendedor_id = {$vid}"
    )->execute($valores);
    $set($flags);
    try {
        $fn();
    } finally {
        $set($antes);
    }
}

function bc_cancelar(int $jbId, ?string $motivo = 'Cliente desistiu'): array
{
    return BilheteRestService::cancelar([
        '_auth'      => ['id' => fx_vendedor(fx_pdo())['usuario_id']],
        'bilhete_id' => $jbId,
        'data'       => ['motivo' => $motivo],
    ]);
}

function bc_cancelado(PDO $pdo, int $jbId): string
{
    return (string) $pdo->query("SELECT cancelado FROM mov_jb WHERE jb_id = {$jbId}")->fetchColumn();
}

/** Bilhete vendido num sorteio aberto, com o vendedor liberado para cancelar sem limite. */
function bc_com_bilhete(callable $fn): void
{
    pv_com_flags(['pode_cancelar' => 'S', 'pode_cancelar_tempo' => '00:00:00', 'pode_cancelar_qtde' => 0], function () use ($fn) {
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) use ($fn) {
            $fn($pdo, $sorteioId, fd_vender($pdo, $sorteioId)['jb_id']);
        });
    });
}

test('cancelar: bilhete aberto do dia cancela e grava o motivo', function () {
    bc_com_bilhete(function (PDO $pdo, int $sorteioId, int $jbId) {
        $r = bc_cancelar($jbId, '  Cliente desistiu ');
        assertSameValue(true, $r['cancelado']);
        $jb = $pdo->query("SELECT cancelado, cancelado_motivo FROM mov_jb WHERE jb_id = {$jbId}")->fetch();
        assertSameValue('S', $jb['cancelado']);
        assertSameValue('Cliente desistiu', $jb['cancelado_motivo']);
        assertThrows(fn () => bc_cancelar($jbId), 'Bilhete já está cancelado');
    });
});

test('cancelar: motivo vazio ou curto é recusado', function () {
    bc_com_bilhete(function (PDO $pdo, int $sorteioId, int $jbId) {
        assertThrows(fn () => bc_cancelar($jbId, null), 'Informe o motivo do cancelamento');
        assertThrows(fn () => bc_cancelar($jbId, ''), 'Informe o motivo do cancelamento');
        assertThrows(fn () => bc_cancelar($jbId, 'ab'), 'Informe o motivo do cancelamento');
        assertSameValue('N', bc_cancelado($pdo, $jbId));
    });
});

test('cancelar: sorteio encerrado é recusado', function () {
    bc_com_bilhete(function (PDO $pdo, int $sorteioId, int $jbId) {
        fx_encerrar($pdo, $sorteioId);
        assertThrows(fn () => bc_cancelar($jbId), 'Bilhete com sorteio encerrado não pode ser cancelado');
        assertSameValue('N', bc_cancelado($pdo, $jbId));
    });
});

test('cancelar: item com prêmio pago é recusado', function () {
    bc_com_bilhete(function (PDO $pdo, int $sorteioId, int $jbId) {
        $pdo->exec("UPDATE mov_jb_sorteio SET sorteado = 'S', sorteado_valor = 10, sorteado_pago = 'S' WHERE jb_id = {$jbId}");
        assertThrows(fn () => bc_cancelar($jbId), 'Bilhete com prêmio pago não pode ser cancelado');
        assertSameValue('N', bc_cancelado($pdo, $jbId));
    });
});

test('cancelar: dia já fechado pelo vendedor é recusado', function () {
    bc_com_bilhete(function (PDO $pdo, int $sorteioId, int $jbId) {
        FechamentoDiaRestService::fechar(['_auth' => fd_auth(), 'data' => fx_hoje()]);
        assertThrows(fn () => bc_cancelar($jbId), 'Dia já fechado: o bilhete não pode ser cancelado');
        assertSameValue('N', bc_cancelado($pdo, $jbId));
    });
});
