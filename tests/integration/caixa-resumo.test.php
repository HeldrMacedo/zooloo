<?php

declare(strict_types=1);

function cx_auth(): array
{
    return ['id' => fx_vendedor(fx_pdo())['usuario_id']];
}

function cx_resumo(array $extra = []): array
{
    return CaixaRestService::resumo(['_auth' => cx_auth()] + $extra);
}

/** Cria bilhete de R$ 1 (fx_aposta) e ajusta cancelado/comissão. */
function cx_bilhete(PDO $pdo, int $sorteioId, string $cancelado, float $comissao, ?string $dataHora = null): int
{
    $jbId = fx_aposta($pdo, $sorteioId);
    $pdo->prepare('UPDATE mov_jb SET cancelado = ?, comissao_valor = ?, data_hora = COALESCE(?::timestamp, data_hora) WHERE jb_id = ?')
        ->execute([$cancelado, $comissao, $dataHora, $jbId]);
    return $jbId;
}

test('rest caixa: comissão do resumo ignora bilhetes cancelados', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $antes = cx_resumo();
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
        cx_bilhete($pdo, $sid, 'N', 0.30);
        cx_bilhete($pdo, $sid, 'S', 0.50);
        $depois = cx_resumo();

        assertSameValue(round($antes['total_comissao'] + 0.30, 2), round($depois['total_comissao'], 2));
        assertSameValue($antes['qtde_bilhetes'] + 2, $depois['qtde_bilhetes']);
        assertSameValue($antes['qtde_cancelados'] + 1, $depois['qtde_cancelados']);
    });
});

test('rest caixa: período soma vários dias e `data` isolada continua valendo', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
        $ontem = fx_hoje(-1) . ' 10:00:00';
        $antesHoje  = cx_resumo(['data_inicio' => fx_hoje(), 'data_fim' => fx_hoje()]);
        $antesPer   = cx_resumo(['data_inicio' => fx_hoje(-1), 'data_fim' => fx_hoje()]);
        cx_bilhete($pdo, $sid, 'N', 0, $ontem);
        $depoisHoje = cx_resumo(['data_inicio' => fx_hoje(), 'data_fim' => fx_hoje()]);
        $depoisPer  = cx_resumo(['data_inicio' => fx_hoje(-1), 'data_fim' => fx_hoje()]);
        $legado     = cx_resumo(['data' => fx_hoje(-1)]);

        assertSameValue($antesHoje['qtde_bilhetes'], $depoisHoje['qtde_bilhetes']);
        assertSameValue($antesPer['qtde_bilhetes'] + 1, $depoisPer['qtde_bilhetes']);
        assertSameValue(fx_hoje(-1), $legado['data_inicio']);
        assertSameValue(fx_hoje(-1), $legado['data_fim']);
        assertSameValue(fx_hoje(-1), $legado['data']);
        assertTrue($legado['qtde_bilhetes'] >= 1, 'data legada enxerga o bilhete de ontem');
    });
});

test('rest caixa: por_modalidade agrupa vendas ativas com sigla e apresentação', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
        cx_bilhete($pdo, $sid, 'N', 0);
        cx_bilhete($pdo, $sid, 'S', 0);
        $r = cx_resumo();

        assertTrue(isset($r['por_modalidade']) && is_array($r['por_modalidade']), 'por_modalidade presente');
        $mb = array_values(array_filter($r['por_modalidade'], fn ($m) => in_array($m['sigla'], ['MB', 'MBP'], true)))[0] ?? null;
        assertTrue($mb !== null, 'linha de Milhar Brinde');
        assertTrue($mb['qtde_bilhetes'] >= 1 && $mb['total_vendido'] >= 1.0, 'conta o bilhete ativo');
        foreach (['modalidade', 'sigla', 'qtde_bilhetes', 'total_vendido'] as $campo) {
            assertTrue(array_key_exists($campo, $mb), "campo {$campo}");
        }
    });
});

/** Marca o prêmio do bilhete como pago pelo próprio vendedor (valor em reais). */
function cx_pagar_premio(PDO $pdo, int $jbId, float $valor): void
{
    $pdo->prepare("UPDATE mov_jb_sorteio SET sorteado_pago = 'S', sorteado_valor_pago = ?, pago_usuario_id = ? WHERE jb_id = ?")
        ->execute([$valor, fx_vendedor($pdo)['usuario_id'], $jbId]);
}

test('rest caixa: totais de cancelado, prêmios, líquido e saldo seguem as fórmulas documentadas', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $antes = cx_resumo();
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
        $ativo = cx_bilhete($pdo, $sid, 'N', 0.10);
        cx_bilhete($pdo, $sid, 'N', 0.20);
        cx_bilhete($pdo, $sid, 'S', 0.40);
        cx_pagar_premio($pdo, $ativo, 7.35);
        $r = cx_resumo();

        assertSameValue(round($antes['total_vendido'] + 3, 2), $r['total_vendido']);
        assertSameValue(round($antes['total_cancelado'] + 1, 2), $r['total_cancelado']);
        assertSameValue(round($antes['total_premios_pagos'] + 7.35, 2), $r['total_premios_pagos']);
        assertSameValue(round($antes['total_comissao'] + 0.30, 2), $r['total_comissao']);
        assertSameValue(round($r['total_vendido'] - $r['total_cancelado'], 2), $r['total_liquido']);
        assertSameValue(round($r['total_liquido'] - $r['total_premios_pagos'], 2), $r['saldo_liquido']);
    });
});

test('rest caixa: valores em dinheiro saem arredondados a 2 casas', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
        cx_bilhete($pdo, $sid, 'N', 0.10);
        cx_bilhete($pdo, $sid, 'N', 0.20);
        $r = cx_resumo();
        foreach (['total_vendido', 'total_cancelado', 'total_liquido', 'total_comissao', 'total_premios_pagos', 'saldo_liquido'] as $campo) {
            assertSameValue(round($r[$campo], 2), $r[$campo], "{$campo} arredondado");
        }
    });
});

test('rest caixa: data_fim é inclusiva até 23:59:59 e o dia seguinte fica de fora', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
        $periodo = ['data_inicio' => fx_hoje(-2), 'data_fim' => fx_hoje(-2)];
        $antes = cx_resumo($periodo);
        cx_bilhete($pdo, $sid, 'N', 0, fx_hoje(-2) . ' 23:59:59');
        cx_bilhete($pdo, $sid, 'N', 0, fx_hoje(-1) . ' 00:00:00');
        $depois = cx_resumo($periodo);

        assertSameValue($antes['qtde_bilhetes'] + 1, $depois['qtde_bilhetes']);
    });
});

test('rest caixa: `dias` usa a data do servidor e devolve o período resolvido', function () {
    $r = cx_resumo(['dias' => 7]);
    assertSameValue(fx_hoje(-6), $r['data_inicio']);
    assertSameValue(fx_hoje(), $r['data_fim']);
});

test('rest caixa: linhas por extração e por modalidade trazem o id (chave estável)', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
        cx_bilhete($pdo, $sid, 'N', 0);
        $r = cx_resumo();
        $ext = array_values(array_filter($r['por_extracao'], fn ($e) => $e['extracao_id'] === $id));
        assertSameValue(1, count($ext), 'extração de teste aparece uma vez, pelo id');
        foreach ($r['por_modalidade'] as $m) {
            assertTrue(is_int($m['modalidade_id']) && $m['modalidade_id'] > 0, 'modalidade_id presente');
        }
    });
});

test('rest caixa: total_comissao vem null para quem não pode ver a comissão', function () {
    pv_com_flags(['exibe_comissao' => 'N'], function () {
        $r = cx_resumo();
        assertSameValue(null, $r['total_comissao']);
        assertSameValue('N', $r['exibe_comissao']);
    });
    pv_com_flags(['exibe_comissao' => 'S'], function () {
        assertTrue(is_float(cx_resumo()['total_comissao']), 'com exibe_comissao = S a comissão vem');
    });
});

test('CR-06: trocar a permissão não altera os totais, só a visibilidade da comissão', function () {
    $vid = fx_vendedor(fx_pdo())['vendedor_id'];
    pv_com_flags(['exibe_comissao' => 'S'], function () use ($vid) {
        $visivel = cx_resumo();
        fx_pdo()->exec("UPDATE cad_vendedor SET exibe_comissao = 'N' WHERE vendedor_id = {$vid}");
        $oculto = cx_resumo();
        assertSameValue(null, $oculto['total_comissao']);
        foreach (['total_vendido', 'total_cancelado', 'total_liquido', 'total_premios_pagos', 'saldo_liquido'] as $c) {
            assertSameValue($visivel[$c], $oculto[$c], $c);
        }
    });
});
