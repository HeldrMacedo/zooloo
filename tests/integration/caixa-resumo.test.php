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
