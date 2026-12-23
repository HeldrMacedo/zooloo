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

test('cancelar: vendedor sem permissão é recusado', function () {
    bc_com_bilhete(function (PDO $pdo, int $sorteioId, int $jbId) {
        pv_com_flags(['pode_cancelar' => 'N'], fn () => assertThrows(fn () => bc_cancelar($jbId), 'não tem permissão para cancelar'));
        assertSameValue('N', bc_cancelado($pdo, $jbId));
    });
});

test('cancelar: bilhete inexistente ou de outro vendedor é recusado', function () {
    bc_com_bilhete(function (PDO $pdo, int $sorteioId, int $jbId) {
        assertThrows(fn () => bc_cancelar(999999999), 'Bilhete não pertence a este vendedor');
        eg_com_fixture(function (array $f) use ($pdo, $jbId) {
            $dono = $pdo->query("SELECT vendedor_id FROM mov_jb WHERE jb_id = {$jbId}")->fetchColumn();
            $pdo->exec("UPDATE mov_jb SET vendedor_id = {$f['vendedores'][0]} WHERE jb_id = {$jbId}");
            try {
                assertThrows(fn () => bc_cancelar($jbId), 'Bilhete não pertence a este vendedor');
            } finally {
                $pdo->exec("UPDATE mov_jb SET vendedor_id = {$dono} WHERE jb_id = {$jbId}");
            }
        });
        assertSameValue('N', bc_cancelado($pdo, $jbId));
    });
});

test('cancelar: depois do tempo limite é recusado', function () {
    bc_com_bilhete(function (PDO $pdo, int $sorteioId, int $jbId) {
        pv_com_flags(['pode_cancelar_tempo' => '00:10:00'], function () use ($pdo, $jbId) {
            $pdo->prepare('UPDATE mov_jb SET data_hora = ? WHERE jb_id = ?')->execute([date('Y-m-d H:i:s', time() - 660), $jbId]);
            assertThrows(fn () => bc_cancelar($jbId), 'Tempo limite para cancelamento esgotado');
        });
        assertSameValue('N', bc_cancelado($pdo, $jbId));
    });
});

test('cancelar: cota do dia usada recusa o próximo', function () {
    bc_com_dois_bilhetes(1, function (PDO $pdo, int $a, int $b) {
        assertSameValue(true, bc_cancelar($a)['cancelado']);
        assertThrows(fn () => bc_cancelar($b), 'Limite diário de cancelamentos atingido');
        assertSameValue('N', bc_cancelado($pdo, $b));
    });
});

// ─── CR-14: cota diária de cancelamento sob concorrência ───

/** Cancelamentos de hoje (data local, como a gravação) do vendedor de teste. */
function bc_cancelados_hoje(PDO $pdo): int
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM mov_jb WHERE vendedor_id = ? AND cancelado = 'S' AND data_cancelamento >= ? AND data_cancelamento < ?");
    $stmt->execute([fx_vendedor($pdo)['vendedor_id'], fx_hoje(), fx_hoje(1)]);
    return (int) $stmt->fetchColumn();
}

/** Dois bilhetes do vendedor de teste, com $vagas cancelamentos sobrando hoje (0 = sem limite). */
function bc_com_dois_bilhetes(int $vagas, callable $fn): void
{
    $qtde = $vagas > 0 ? bc_cancelados_hoje(fx_pdo()) + $vagas : 0;
    pv_com_flags(['pode_cancelar' => 'S', 'pode_cancelar_tempo' => '00:00:00', 'pode_cancelar_qtde' => $qtde], function () use ($fn) {
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) use ($fn) {
            $fn($pdo, fd_vender($pdo, $sorteioId)['jb_id'], fd_vender($pdo, $sorteioId)['jb_id']);
        });
    });
}

/**
 * Segura o lock exclusivo do fechamento, dispara os cancelamentos em processos à parte, espera todos
 * bloquearem e solta junto: é o momento em que contar e gravar corre em paralelo. Devolve as respostas.
 */
function bc_cancelar_juntos(PDO $pdo, array $jbIds): array
{
    $v = fx_vendedor($pdo);
    $c = fd_outra_conexao();
    $filhos = [];
    $c->beginTransaction();
    try {
        FechamentoDia::travarFechamento($c, $v['vendedor_id']);
        foreach ($jbIds as $jbId) {
            $filhos[] = cc_iniciar([
                '__metodo' => 'cancelar', '_auth' => ['id' => $v['usuario_id']],
                'bilhete_id' => $jbId, 'data' => ['motivo' => 'Cliente desistiu'],
            ]);
        }
        cc_esperar($pdo, $filhos, 70001, $v['vendedor_id'], 2, count($jbIds));
        $c->commit();
    } catch (Throwable $e) {
        foreach ($filhos as $f) cc_encerrar($f);
        $c->rollBack();
        throw $e;
    }
    return array_map('cc_colher', $filhos);
}

test('CR-14: com uma vaga, dois cancelamentos simultâneos de bilhetes distintos efetivam só um', function () {
    bc_com_dois_bilhetes(1, function (PDO $pdo, int $a, int $b) {
        $antes = bc_cancelados_hoje($pdo);
        $r = bc_cancelar_juntos($pdo, [$a, $b]);
        $ok = array_values(array_filter($r, fn ($x) => $x['ok']));
        $erro = array_values(array_filter($r, fn ($x) => !$x['ok']));
        assertSameValue(1, count($ok), 'exatamente um efetiva: ' . json_encode($r));
        assertContainsText('Limite diário de cancelamentos atingido', $erro[0]['erro']);
        assertSameValue(1, (int) $pdo->query("SELECT COUNT(*) FROM mov_jb WHERE jb_id IN ({$a}, {$b}) AND cancelado = 'S'")->fetchColumn());
        assertSameValue(1, bc_cancelados_hoje($pdo) - $antes, 'só uma vaga consumida');
    });
});

test('CR-14: cota ilimitada (0) cancela os dois simultâneos', function () {
    bc_com_dois_bilhetes(0, function (PDO $pdo, int $a, int $b) {
        $r = bc_cancelar_juntos($pdo, [$a, $b]);
        assertSameValue([true, true], array_column($r, 'ok'), json_encode($r));
    });
});

test('CR-14: falha de negócio não consome a vaga e cancelamento de ontem não conta hoje', function () {
    bc_com_dois_bilhetes(1, function (PDO $pdo, int $a, int $b) {
        $antes = bc_cancelados_hoje($pdo);
        $pdo->exec("UPDATE mov_jb_sorteio SET sorteado = 'S', sorteado_valor = 10, sorteado_pago = 'S' WHERE jb_id = {$a}");
        assertThrows(fn () => bc_cancelar($a), 'prêmio pago');
        assertSameValue($antes, bc_cancelados_hoje($pdo), 'recusa não consome a vaga');
        // Cancelamento de ontem do mesmo vendedor: outra data, não ocupa a vaga de hoje.
        $pdo->prepare("UPDATE mov_jb SET cancelado = 'S', data_cancelamento = ? WHERE jb_id = ?")->execute([fx_hoje(-1) . ' 12:00:00', $a]);
        assertSameValue($antes, bc_cancelados_hoje($pdo), 'cancelamento de ontem não conta hoje');
        assertSameValue(true, bc_cancelar($b)['cancelado'], 'a vaga de hoje estava livre');
        assertSameValue($antes + 1, bc_cancelados_hoje($pdo));
    });
});

test('CR-14: a trava da cota é por vendedor e não bloqueia a venda', function () {
    $v = fx_vendedor(fx_pdo())['vendedor_id'];
    $a = fd_outra_conexao();
    $b = fd_outra_conexao();
    $a->beginTransaction();
    $b->beginTransaction();
    try {
        FechamentoDia::travarCotaCancelamento($a, $v);
        assertSameValue(false, (bool) $b->query('SELECT pg_try_advisory_xact_lock(70004, ' . $v . ')')->fetchColumn(), 'mesmo vendedor espera');
        assertSameValue(true, (bool) $b->query('SELECT pg_try_advisory_xact_lock(70004, ' . ($v + 1) . ')')->fetchColumn(), 'outro vendedor segue');
        assertSameValue(true, (bool) $b->query("SELECT pg_try_advisory_xact_lock_shared(70001, {$v})")->fetchColumn(), 'venda segue');
    } finally {
        $a->rollBack();
        $b->rollBack();
    }
});
