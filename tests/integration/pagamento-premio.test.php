<?php

declare(strict_types=1);

/**
 * Pagamento de prêmio (PagamentoPremio e PremioRestService) no banco `teste`. A apuração é
 * simulada com UPDATE em mov_jb_sorteio (não dispara a trigger de palpites).
 */

/** Vende um bilhete com dois itens (dois palpites em jogos separados) no sorteio. */
function pp_vender2(PDO $pdo, int $sorteioId): array
{
    $vendedor = fx_vendedor($pdo);
    $jogo = fn (string $palpite) => [
        'sorteio_id' => $sorteioId, 'modalidade_id' => fd_modalidade_mb($pdo), 'palpites' => [$palpite],
        'colocacao_inicial' => 1, 'colocacao_final' => 1, 'valor_palpite' => 1.00,
    ];
    return BilheteRestService::registrar([
        '_auth' => ['id' => $vendedor['usuario_id']],
        'data' => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => [$jogo('1234'), $jogo('5678')]],
    ]);
}

function pp_premiar(PDO $pdo, int $jbSorteioId, float $valor): void
{
    $pdo->prepare("UPDATE mov_jb_sorteio SET sorteado = 'S', sorteado_valor = ?, sorteado_colocacao = '1' WHERE jb_sorteio_id = ?")
        ->execute([$valor, $jbSorteioId]);
}

/** jb_sorteio_id dos itens, em ordem crescente (o detalhe ordena por sorteio e modalidade). */
function pp_ids(array $bilhete): array
{
    $ids = array_column($bilhete['sorteios'], 'jb_sorteio_id');
    sort($ids);
    assertSameValue(2, count($ids), 'pp_vender2 deve gravar dois itens');
    return $ids;
}

function pp_agora(): string
{
    return (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
}

/** PagamentoPremio::pagar exige transação aberta; os chamadores reais (PremioRestService,
 *  PremiacaoList) sempre a abrem antes de chamar. */
function pp_tx(PDO $pdo, callable $fn)
{
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function pp_pagar(PDO $pdo, array $bilhete, string $chave, ?string $agora = null): array
{
    $v = fx_vendedor($pdo);
    return pp_tx($pdo, fn () => PagamentoPremio::pagar($pdo, $bilhete['jb_id'], $v['vendedor_id'], $v['usuario_id'], $chave, $agora ?? pp_agora()));
}

test('pagamento de prêmio: situacao lista os premiados e o total a pagar', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a, $c] = pp_ids($b);
        pp_premiar($pdo, $a, 50.00);
        pp_premiar($pdo, $c, 30.00);

        $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], fx_hoje());
        assertSameValue(true, $s['pode_pagar']);
        assertSameValue(null, $s['motivo']);
        assertSameValue(80.0, $s['total_a_pagar']);
        assertSameValue(2, count($s['itens']));
        assertSameValue('N', $s['itens'][0]['pago']);
        assertSameValue(false, $s['itens'][0]['expirado']);
    });
});

test('pagamento de prêmio: total soma centavos sem erro de float', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a, $c] = pp_ids($b);
        pp_premiar($pdo, $a, 0.10);
        pp_premiar($pdo, $c, 0.20);

        $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], fx_hoje());
        assertSameValue(0.3, $s['total_a_pagar']);

        $r = pp_pagar($pdo, $b, bi_chave());
        assertSameValue(0.3, $r['total_pago']);
    });
});

test('pagamento de prêmio: paga tudo de uma vez e grava data, usuário e chave', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a, $c] = pp_ids($b);
        pp_premiar($pdo, $a, 50.00);
        pp_premiar($pdo, $c, 30.00);
        $chave = bi_chave();

        $r = pp_pagar($pdo, $b, $chave, '2026-12-04 10:05:33');
        assertSameValue(false, $r['reenvio']);
        assertSameValue(80.0, $r['total_pago']);
        assertSameValue('2026-12-04 10:05:33', $r['pago_em']);
        assertSameValue(2, count($r['itens']));

        $linhas = $pdo->query("SELECT sorteado_pago, sorteado_valor_pago::float AS vp, pago_usuario_id, pagamento_chave
                               FROM mov_jb_sorteio WHERE jb_id = {$b['jb_id']} ORDER BY jb_sorteio_id")->fetchAll();
        foreach ($linhas as $l) {
            assertSameValue('S', $l['sorteado_pago']);
            assertSameValue(fx_vendedor($pdo)['usuario_id'], (int) $l['pago_usuario_id']);
            assertSameValue($chave, $l['pagamento_chave']);
        }
        assertSameValue([50.0, 30.0], array_map('floatval', array_column($linhas, 'vp')));
    });
});

test('pagamento de prêmio: reenvio com a mesma chave devolve o mesmo comprovante', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $chave = bi_chave();

        $primeiro = pp_pagar($pdo, $b, $chave, '2026-12-04 10:05:33');
        $reenvio = pp_pagar($pdo, $b, $chave, '2026-12-04 10:09:00');
        assertSameValue(true, $reenvio['reenvio']);
        $reenvio['reenvio'] = false;
        assertSameValue($primeiro, $reenvio);
    });
});

test('pagamento de prêmio: chave nova sobre bilhete pago dá "já pago"', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        pp_pagar($pdo, $b, bi_chave(), '2026-12-04 10:05:33');

        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave()), 'Prêmio já pago em 04/12/2026 10:05');
    });
});

test('pagamento de prêmio: pagamento parcial paga só o item premiado depois', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a, $c] = pp_ids($b);
        pp_premiar($pdo, $a, 50.00);
        pp_pagar($pdo, $b, bi_chave());

        pp_premiar($pdo, $c, 30.00);
        $r = pp_pagar($pdo, $b, bi_chave());
        assertSameValue(30.0, $r['total_pago']);
        assertSameValue([$c], array_column($r['itens'], 'jb_sorteio_id'));
    });
});

test('pagamento de prêmio: não premiado, cancelado e outro vendedor', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave()), 'Bilhete não premiado');

        $v = fx_vendedor($pdo);
        assertThrows(
            fn () => pp_tx($pdo, fn () => PagamentoPremio::pagar($pdo, $b['jb_id'], $v['vendedor_id'] + 999999, $v['usuario_id'], bi_chave(), pp_agora())),
            'Bilhete não encontrado'
        );

        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $pdo->prepare("UPDATE mov_jb SET cancelado = 'S' WHERE jb_id = ?")->execute([$b['jb_id']]);
        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave()), 'Bilhete cancelado');
    });
});

test('pagamento de prêmio: prazo padrão de 6 dias, vencido não paga', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $dataSorteio = (string) $pdo->query("SELECT data_sorteio::text FROM mov_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn();
        $prazo = PagamentoPremio::prazoAte($dataSorteio, PagamentoPremio::prazoDias($pdo));
        $depois = (new DateTimeImmutable($prazo))->modify('+1 day')->format('Y-m-d');

        $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], $prazo);
        assertSameValue(true, $s['pode_pagar'], 'no último dia ainda paga');

        $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], $depois);
        assertSameValue(false, $s['pode_pagar']);
        assertSameValue(true, $s['itens'][0]['expirado']);
        assertSameValue(0.0, $s['total_a_pagar']);
        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave(), $depois . ' 08:00:00'), 'Prazo de pagamento expirado');
    });
});

test('pagamento de prêmio: prazoDias lê cfg_parametros e cai em 6 sem linha', function () {
    $pdo = fx_pdo();
    $id = $pdo->query('SELECT parametros_id FROM cfg_parametros ORDER BY parametros_id LIMIT 1')->fetchColumn();
    $criada = false;
    if ($id === false) {
        assertSameValue(PagamentoPremio::PRAZO_PADRAO, PagamentoPremio::prazoDias($pdo));
        $id = (int) $pdo->query("INSERT INTO cfg_parametros (nome_banca) VALUES ('Teste prazo prêmio') RETURNING parametros_id")->fetchColumn();
        $criada = true;
    }
    $antes = (int) $pdo->query("SELECT dias_prazo_premio FROM cfg_parametros WHERE parametros_id = {$id}")->fetchColumn();
    try {
        $pdo->exec("UPDATE cfg_parametros SET dias_prazo_premio = 7 WHERE parametros_id = {$id}");
        assertSameValue(7, PagamentoPremio::prazoDias($pdo));
    } finally {
        if ($criada) {
            $pdo->exec("DELETE FROM cfg_parametros WHERE parametros_id = {$id}");
        } else {
            $pdo->exec("UPDATE cfg_parametros SET dias_prazo_premio = {$antes} WHERE parametros_id = {$id}");
        }
    }
});

test('pagamento de prêmio: REST situacao, pagar e detalhe com sorteado_pago', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $auth = fd_auth();

        $s = PremioRestService::situacao(['_auth' => $auth, 'bilhete_id' => $b['jb_id']]);
        assertSameValue(50.0, $s['total_a_pagar']);

        $chave = bi_chave();
        $r = PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => $chave]);
        assertSameValue(50.0, $r['total_pago']);
        $r2 = PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => $chave]);
        assertSameValue(true, $r2['reenvio']);

        $d = BilheteRestService::detalhe(['_auth' => $auth, 'bilhete_id' => $b['jb_id']]);
        $pago = array_column($d['sorteios'], 'sorteado_pago', 'jb_sorteio_id');
        assertSameValue('S', $pago[pp_ids($b)[0]]);
        assertSameValue('N', $pago[pp_ids($b)[1]]);
    });
});

test('pagamento de prêmio: comprovante mantém o valor pago mesmo após correção do resultado', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        $id = pp_ids($b)[0];
        pp_premiar($pdo, $id, 50.00);
        $chave = bi_chave();

        $primeiro = pp_pagar($pdo, $b, $chave, '2026-12-04 10:05:33');
        assertSameValue(50.0, $primeiro['total_pago']);

        // Trigger de apuração reprocessa o resultado e zera o item (correção posterior ao pagamento).
        $pdo->prepare("UPDATE mov_jb_sorteio SET sorteado = 'N', sorteado_valor = 0 WHERE jb_sorteio_id = ?")
            ->execute([$id]);

        $reenvio = pp_pagar($pdo, $b, $chave, '2026-12-04 10:09:00');
        assertSameValue(true, $reenvio['reenvio']);
        assertSameValue(50.0, $reenvio['total_pago']);
        assertSameValue(50.0, $reenvio['itens'][0]['sorteado_valor']);
    });
});

test('pagamento de prêmio: pagar fora de transação recusa', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $v = fx_vendedor($pdo);

        assertThrows(
            fn () => PagamentoPremio::pagar($pdo, $b['jb_id'], $v['vendedor_id'], $v['usuario_id'], bi_chave(), pp_agora()),
            'PagamentoPremio::pagar exige transação aberta'
        );
    });
});

test('pagamento de prêmio: ignora item premiado em sorteio sem data_sorteio', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a, $c] = pp_ids($b);
        pp_premiar($pdo, $a, 50.00);
        pp_premiar($pdo, $c, 30.00);
        $pdo->prepare("UPDATE mov_sorteio SET data_sorteio = NULL WHERE sorteio_id = ?")->execute([$sorteioId]);

        try {
            $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], fx_hoje());
            assertSameValue(0, count($s['itens']), 'itens sem data_sorteio não entram na situação');
            assertSameValue(false, $s['pode_pagar']);
            assertSameValue('Bilhete não premiado', $s['motivo']);
        } finally {
            $pdo->prepare("UPDATE mov_sorteio SET data_sorteio = ? WHERE sorteio_id = ?")->execute([fx_hoje(), $sorteioId]);
        }
    });
});

test('pagamento de prêmio: dia fechado recusa pagamento novo, mas reenvio devolve o comprovante', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$id1, $id2] = pp_ids($b);
        pp_premiar($pdo, $id1, 50.00);
        $agora = pp_agora();
        $chave = bi_chave();
        pp_pagar($pdo, $b, $chave, $agora);

        pp_premiar($pdo, $id2, 30.00);
        FechamentoDia::inserir($pdo, fx_vendedor($pdo)['vendedor_id'], substr($agora, 0, 10), $agora);

        $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], substr($agora, 0, 10));
        assertSameValue(false, $s['pode_pagar']);
        assertSameValue(PagamentoPremio::DIA_FECHADO, $s['motivo']);
        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave(), $agora), 'Dia fechado. Pagamentos só a partir do próximo dia.');
        $r = pp_pagar($pdo, $b, $chave, $agora);
        assertSameValue(true, $r['reenvio']);
        assertSameValue(50.0, $r['total_pago']);
    });
});

test('pagamento de prêmio: caixa conta o prêmio no dia do pagamento, não da venda', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $agora = pp_agora();
        $hoje = substr($agora, 0, 10);
        $venda = (new DateTimeImmutable($hoje))->modify('-3 day')->format('Y-m-d');
        $pdo->prepare('UPDATE mov_jb SET data_hora = ? WHERE jb_id = ?')->execute([$venda . ' 10:00:00', $b['jb_id']]);
        pp_pagar($pdo, $b, bi_chave(), $agora);

        $v = fx_vendedor($pdo);
        $vendedor = (object) ['vendedor_id' => $v['vendedor_id'], 'nome' => 'Teste', 'exibe_comissao' => 'N'];
        assertSameValue(50.0, (float) CaixaResumo::calcular($pdo, $vendedor, $hoje, $hoje)['total_premios_pagos']);
        assertSameValue(0.0, (float) CaixaResumo::calcular($pdo, $vendedor, $venda, $venda)['total_premios_pagos']);

        $pdo->exec('UPDATE mov_jb_sorteio SET pago_em = NULL WHERE jb_id = ' . (int) $b['jb_id']);
        assertSameValue(50.0, (float) CaixaResumo::calcular($pdo, $vendedor, $venda, $venda)['total_premios_pagos'], 'sem pago_em conta pela venda');
    });
});

test('pagamento de prêmio: vendedor sem pode_pagar vê o motivo e não consegue pagar pelo app', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a] = pp_ids($b);
        pp_premiar($pdo, $a, 50.00);
        $auth = ['id' => fx_vendedor($pdo)['usuario_id']];

        pv_com_flags(['pode_pagar' => 'N'], function () use ($pdo, $b, $auth) {
            $s = PremioRestService::situacao(['_auth' => $auth, 'bilhete_id' => $b['jb_id']]);
            assertSameValue(false, $s['pode_pagar']);
            assertSameValue('Vendedor sem permissão para pagar prêmios', $s['motivo']);
            assertSameValue(0.0, $s['total_a_pagar']);

            assertThrows(
                fn () => PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => bi_chave()]),
                'Vendedor sem permissão para pagar prêmios'
            );
            $pagos = (int) $pdo->query("SELECT COUNT(*) FROM mov_jb_sorteio WHERE jb_id = {$b['jb_id']} AND sorteado_pago = 'S'")->fetchColumn();
            assertSameValue(0, $pagos);
        });

        $chave = bi_chave();
        pv_com_flags(['pode_pagar' => 'S'], function () use ($b, $auth, $chave) {
            assertSameValue(true, PremioRestService::situacao(['_auth' => $auth, 'bilhete_id' => $b['jb_id']])['pode_pagar']);
            $r = PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => $chave]);
            assertSameValue(50.0, $r['total_pago']);
        });

        // Resposta perdida e permissão revogada antes do reenvio: o comprovante continua vindo.
        pv_com_flags(['pode_pagar' => 'N'], function () use ($b, $auth, $chave) {
            $r = PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => $chave]);
            assertSameValue(true, $r['reenvio']);
            assertSameValue(50.0, $r['total_pago']);
        });
    });
});
