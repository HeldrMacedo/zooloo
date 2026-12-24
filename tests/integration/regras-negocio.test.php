<?php

declare(strict_types=1);

/**
 * Regras confirmadas em 2026-12-23 (docs/exec-plans/completed/2026-12-22-dt-regras.md): prioridade da
 * cotação (B46) e da comissão (B47), base do limite por palpite (B63) e jogos sem apuração (B53).
 * Helpers em bilhete-modalidades.test.php, bilhete-idempotencia.test.php e bilhete-validar.test.php.
 */

/** Sorteio aberto + modalidades das siglas; apaga as regras criadas e as modalidades no fim. */
function rn_com_sorteio(array $siglas, callable $fn): void
{
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) use ($siglas, $fn) {
        $m = bm_garantir_modalidades($pdo, $siglas);
        $ids = implode(',', $m['mapa']);
        $area = fx_vendedor($pdo)['area_id'];
        $limpar = function () use ($pdo, $ids, $area) {
            foreach (['cfg_area_cotacao', 'cfg_area_limite', 'cfg_vendedor_mod_comissao'] as $tabela) {
                $pdo->exec("DELETE FROM {$tabela} WHERE area_id = {$area} AND modalidade_id IN ({$ids})");
            }
        };
        $limpar();
        try {
            $fn($pdo, $sorteioId, $m['mapa'], fx_vendedor($pdo));
        } finally {
            $limpar();
            // o bilhete prende a modalidade criada aqui
            $pdo->exec("DELETE FROM mov_jb WHERE jb_id IN (SELECT jb_id FROM mov_jb_sorteio WHERE sorteio_id = {$sorteioId})");
            bm_remover_modalidades($pdo, $m['criadas']);
        }
    });
}

test('regra B46: cotação TODAS vence a da extração; as quatro combinações', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod, array $v) {
        $extracao = (int) $pdo->query("SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteio}")->fetchColumn();
        $base = (float) $pdo->query("SELECT multiplicador FROM cad_modalidade WHERE modalidade_id = {$mod['M']}")->fetchColumn();
        $insere = $pdo->prepare('INSERT INTO cfg_area_cotacao (area_id, extracao_id, modalidade_id, multiplicador) VALUES (?, ?, ?, ?)');

        // [cotação TODAS, cotação da extração, multiplicador esperado]
        foreach ([[null, null, $base], [500, null, 500.0], [null, 600, 600.0], [500, 600, 500.0], [500, 600, 500.0, true]] as $c) {
            [$todas, $especifica, $esperado] = $c;
            $pdo->exec("DELETE FROM cfg_area_cotacao WHERE area_id = {$v['area_id']} AND modalidade_id = {$mod['M']}");
            // a prioridade não pode depender da ordem de cadastro
            $regras = [[$extracao, $especifica], [null, $todas]];
            foreach (isset($c[3]) ? array_reverse($regras) : $regras as [$ext, $valor]) {
                if ($valor) $insere->execute([$v['area_id'], $ext, $mod['M'], $valor]);
            }
            $caso = 'TODAS=' . var_export($todas, true) . ' específica=' . var_export($especifica, true);

            $jb = br_registrar($pdo, [bm_jogo($sorteio, $mod['M'], ['1234'], 1, 1, 1.00, true)])['jb_id'];

            $gravado = (float) $pdo->query("SELECT previsao_premio FROM mov_jb_sorteio WHERE jb_id = {$jb}")->fetchColumn();
            assertSameValue($esperado, $gravado, $caso);
            $detalhe = BilheteRestService::detalhe(['_auth' => ['id' => $v['usuario_id']], 'bilhete_id' => $jb]);
            assertSameValue($esperado, (float) $detalhe['sorteios'][0]['previsao_premio'], "{$caso} (detalhe)");
            $relatorio = VendasJbRestService::getNsu(['nsu' => $jb]);
            assertSameValue($esperado, (float) ($relatorio[0]['previsao_premio'] ?? 0), "{$caso} (relatório)");
        }
    });
});

test('regra B47: comissão da área vence a do vendedor; as quatro combinações', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod, array $v) {
        $base = (float) $pdo->query("SELECT comissao FROM cad_vendedor WHERE vendedor_id = {$v['vendedor_id']}")->fetchColumn();
        $insere = $pdo->prepare('INSERT INTO cfg_vendedor_mod_comissao (area_id, modalidade_id, vendedor_id, comissao) VALUES (?, ?, ?, ?)');
        $resumo = fn () => CaixaResumo::calcular(
            $pdo, (object) ['vendedor_id' => $v['vendedor_id'], 'nome' => 'TESTE', 'exibe_comissao' => 'S'], fx_hoje(), fx_hoje()
        );
        $comissaoDoCaixa = fn () => (float) $resumo()['total_comissao'];
        // uma regra geral da área venceria todos os casos e esconderia o que se testa
        assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM cfg_vendedor_mod_comissao WHERE modalidade_id IS NULL AND area_id = {$v['area_id']}")->fetchColumn(), 'banco teste com comissão geral da área');

        // [comissão da área, comissão do vendedor, percentual esperado]
        foreach ([[null, null, $base], [11, null, 11.0], [null, 12, 12.0], [11, 12, 11.0], [11, 12, 11.0, true]] as $c) {
            [$area, $vendedor, $percentual] = $c;
            $pdo->exec("DELETE FROM cfg_vendedor_mod_comissao WHERE area_id = {$v['area_id']} AND modalidade_id = {$mod['M']}");
            $regras = [[$v['vendedor_id'], $vendedor], [null, $area]];
            foreach (isset($c[3]) ? array_reverse($regras) : $regras as [$dono, $valor]) {
                if ($valor) $insere->execute([$v['area_id'], $mod['M'], $dono, $valor]);
            }
            $caso = 'área=' . var_export($area, true) . ' vendedor=' . var_export($vendedor, true);
            $antes = $comissaoDoCaixa();

            $jb = br_registrar($pdo, [bm_jogo($sorteio, $mod['M'], ['1234'], 1, 1, 100.00, true)])['jb_id'];

            $esperado = round($percentual, 2); // venda de R$ 100: o valor é o próprio percentual
            $gravado = (float) $pdo->query("SELECT comissao_valor FROM mov_jb WHERE jb_id = {$jb}")->fetchColumn();
            assertSameValue($esperado, $gravado, $caso);
            assertSameValue($esperado, round($comissaoDoCaixa() - $antes, 2), "{$caso} (caixa)");
        }
    });
});

test('regra B63: o limite por palpite vale sobre o valor digitado no item', function () {
    rn_com_sorteio(['M', 'C', 'MC'], function (PDO $pdo, int $sorteio, array $mod, array $v) {
        $insere = $pdo->prepare('INSERT INTO cfg_area_limite (area_id, modalidade_id, limite_palpite) VALUES (?, ?, 2.00)');
        $insere->execute([$v['area_id'], $mod['M']]);
        $insere->execute([$v['area_id'], $mod['MC']]);

        // jogo expandido e simples, vários palpites e 1º ao 5º, rateado e "por cada"
        foreach (['M', 'MC'] as $sigla) {
            foreach ([true, false] as $rateado) {
                $jogo = fn (float $valor) => bm_jogo($sorteio, $mod[$sigla], ['1234', '5678'], 1, 5, $valor, $rateado);
                $caso = "{$sigla} rateado=" . var_export($rateado, true);

                $noLimite = bvl_validar($pdo, [$jogo(2.00)]);
                assertSameValue([], $noLimite['erros'], $caso);
                assertTrue(br_registrar($pdo, [$jogo(2.00)])['jb_id'] > 0, $caso);

                $mensagem = 'excede o limite de R$ 2,00';
                assertContainsText($mensagem, bvl_validar($pdo, [$jogo(2.01)])['erros'][0]['mensagem'] ?? '', $caso);
                bvl_recusa($pdo, fn () => br_registrar($pdo, [$jogo(2.01)]), $mensagem);
            }
        }
    });
});

test('regra B53: PS e DDCOMB desativados em int_jogo', function () {
    $inativos = fx_pdo()->query("SELECT COUNT(*) FROM int_jogo WHERE trim(abreviacao) IN ('PS', 'DDCOMB') AND ativo = 'N'")->fetchColumn();
    assertSameValue(2, (int) $inativos); // desativados, não apagados
});
