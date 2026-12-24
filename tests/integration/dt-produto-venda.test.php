<?php

declare(strict_types=1);

/**
 * Decisões da banca sobre venda (2026-12-24): mínimo por prêmio e por aposta (A02), rateio entre
 * extrações dividido no servidor (A05) e milhar brinde automática (A08).
 * Plano: ../app-zooloo/docs/exec-plans/completed/2026-12-22-dt-produto-venda.md.
 * Helpers: rn_* em regras-negocio, bm_*, bi_*, bd_*, br_*, bvl_*, bpp_* nos testes de bilhete.
 */

function dpv_minimos(PDO $pdo, int $modalidadeId, ?string $premio, ?string $aposta, callable $fn): void
{
    $upd = $pdo->prepare('UPDATE cad_modalidade SET valor_minimo_premio = ?, valor_minimo_aposta = ? WHERE modalidade_id = ?');
    $upd->execute([$premio, $aposta, $modalidadeId]);
    try {
        $fn();
    } finally {
        $upd->execute([null, null, $modalidadeId]);
    }
}

/** Sorteios abertos da extração de $sorteioId, do mais próximo ao mais distante. */
function dpv_sorteios(PDO $pdo, int $sorteioId, int $qtd): array
{
    $ids = $pdo->query(
        "SELECT s2.sorteio_id FROM mov_sorteio s1
           JOIN mov_sorteio s2 ON s2.extracao_id = s1.extracao_id AND s2.situacao = 'A'
          WHERE s1.sorteio_id = {$sorteioId} ORDER BY s2.data_sorteio LIMIT {$qtd}"
    )->fetchAll(PDO::FETCH_COLUMN);
    assertSameValue($qtd, count($ids), 'extração de teste sem sorteios abertos suficientes');
    return array_map('intval', $ids);
}

/** Jogo no formato novo: valor digitado e as extrações entre as quais o servidor divide. */
function dpv_rateio(array $sorteios, int $modalidadeId, array $palpites, int $ini, int $fim, float $valor, bool $rateado): array
{
    $jogo = bm_jogo(0, $modalidadeId, $palpites, $ini, $fim, $valor, $rateado);
    unset($jogo['sorteio_id']);
    return $jogo + ['ratear_sorteios' => $sorteios];
}

function dpv_brindes(array $bilhete): array
{
    return array_values(array_filter($bilhete['sorteios'], fn ($s) => $s['modalidade_sigla'] === 'MB'));
}

test('venda A02: mínimo por prêmio abaixo, igual e acima, por cada e por todos', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        dpv_minimos($pdo, $mod['M'], '1.00', null, function () use ($pdo, $sorteio, $mod) {
            $vender = fn (float $valor, bool $rateado) => br_registrar(
                $pdo, [bm_jogo($sorteio, $mod['M'], ['1234', '5678'], 1, 5, $valor, $rateado)]
            )['total_bilhete'];
            $erro = 'mínimo por prêmio é R$ 1,00';
            assertThrows(fn () => $vender(0.99, false), $erro);
            assertSameValue(10.0, (float) $vender(1.00, false));
            // Por Todos: R$ 4,99 em 5 prêmios fica abaixo de R$ 1,00 por prêmio, sem arredondar.
            assertThrows(fn () => $vender(4.99, true), $erro);
            assertSameValue(10.0, (float) $vender(5.00, true));
            assertSameValue(12.0, (float) $vender(6.00, true));
        });
    });
});

test('venda A02: mínimo por aposta compara o total do item, na venda e no validar', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        dpv_minimos($pdo, $mod['M'], null, '4.00', function () use ($pdo, $sorteio, $mod) {
            $jogo = fn (float $valor) => bm_jogo($sorteio, $mod['M'], ['1234', '5678'], 1, 1, $valor, true);
            assertThrows(fn () => br_registrar($pdo, [$jogo(1.99)]), 'mínimo por aposta é R$ 4,00. Valor apostado: R$ 3,98');
            assertSameValue(4.0, (float) br_registrar($pdo, [$jogo(2.00)])['total_bilhete']);

            $r = bvl_validar($pdo, [$jogo(5.00), $jogo(1.00)]);
            assertSameValue([1], array_column($r['erros'], 'indice'));
            assertSameValue(10.0, $r['total_bilhete']);
        });
    });
});

test('venda A05: servidor divide entre as extrações e o resto vai para as primeiras', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 3);
        $casos = [
            // [valor, rateado, fim, palpites, extrações] => totais
            [[10.00, true, 1, ['1234'], 3], [3.34, 3.33, 3.33]],
            [[10.00, true, 1, ['1234'], 2], [5.0, 5.0]],
            [[10.00, true, 1, ['1234'], 1], [10.0]],
            [[1.00, false, 5, ['1234'], 3], [1.67, 1.67, 1.66]],
            [[0.05, true, 1, ['1234', '5678'], 3], [0.04, 0.03, 0.03]],
        ];
        foreach ($casos as [[$valor, $rateado, $fim, $palpites, $n], $totais]) {
            $jogo = dpv_rateio(array_slice($ids, 0, $n), $mod['M'], $palpites, 1, $fim, $valor, $rateado);
            $b = br_registrar($pdo, [$jogo]);
            assertSameValue($totais, array_map('floatval', array_column($b['sorteios'], 'total_sorteio')), json_encode($totais));
            assertSameValue(array_slice($ids, 0, $n), array_column($b['sorteios'], 'sorteio_id'));
            assertSameValue(round(array_sum($totais), 2), (float) $b['total_bilhete']);
            assertSameValue(round(array_sum($totais), 2), bvl_validar($pdo, [$jogo])['total_bilhete']);
        }
    });
});

test('venda A05: rateio inválido é recusado, com o índice do jogo enviado', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        [$a, $b, $c] = dpv_sorteios($pdo, $sorteio, 3);
        $jogo = fn ($ids, float $valor = 10) => ['ratear_sorteios' => $ids] + dpv_rateio([], $mod['M'], ['1234'], 1, 1, $valor, true);
        foreach ([[], 'x', [$a, $a], [$a, 0], [$a, [$b]], [$a . 'abc', $b], [$a + 0.5, $b]] as $ids) {
            assertThrows(fn () => br_registrar($pdo, [$jogo($ids)]), 'Extrações do rateio inválidas');
        }
        assertThrows(fn () => br_registrar($pdo, [$jogo([$a, $b, $c], 0.02)]), 'Valor da aposta abaixo de R$ 0,01');
        assertThrows(fn () => br_registrar($pdo, [$jogo([$a, 999999999])]), 'não disponível');
        // R$ 0,08 em 3 extrações, 1º ao 5º por todos: a última cobraria R$ 0,02 com prêmio zero.
        assertThrows(fn () => br_registrar($pdo, [dpv_rateio([$a, $b, $c], $mod['M'], ['1234'], 1, 5, 0.08, true)]), 'Valor da aposta abaixo de R$ 0,01');

        $r = bvl_validar($pdo, [bm_jogo($a, $mod['M'], ['1234'], 1, 1, 1, true), $jogo([$a, 999999999])]);
        assertSameValue([[1, 999999999]], array_map(fn ($e) => [$e['indice'], $e['sorteio_id']], $r['erros']));
        $r = bvl_validar($pdo, [$jogo([$a, $a])]);
        assertSameValue([0], array_column($r['erros'], 'indice'));
    });
});

test('venda A05: limite por palpite vale por extração e o mínimo também', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 2);
        $jogo = fn (float $valor) => dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, $valor, true);
        $limite = $pdo->query("SELECT limite_palpite FROM cad_modalidade WHERE modalidade_id = {$mod['M']}")->fetchColumn();
        $pdo->exec("UPDATE cad_modalidade SET limite_palpite = 5 WHERE modalidade_id = {$mod['M']}");
        try {
            assertSameValue(10.0, (float) br_registrar($pdo, [$jogo(10.00)])['total_bilhete']);
            assertThrows(fn () => br_registrar($pdo, [$jogo(10.01)]), 'excede o limite');
        } finally {
            $pdo->prepare("UPDATE cad_modalidade SET limite_palpite = ? WHERE modalidade_id = ?")->execute([$limite, $mod['M']]);
        }
        dpv_minimos($pdo, $mod['M'], null, '5.00', function () use ($pdo, $jogo) {
            assertSameValue(10.0, (float) br_registrar($pdo, [$jogo(10.00)])['total_bilhete']);
            assertThrows(fn () => br_registrar($pdo, [$jogo(9.99)]), 'mínimo por aposta');
        });
    });
});

test('venda A05: cartela e instantâneo não rateiam entre extrações', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $m) {
        bd_com_parametros(['ativo_instantaneo' => 'S'], function () use ($m) {
            assertThrows(fn () => bji_registrar([['ratear_sorteios' => [1, 2]] + bji_item($m)]), 'não pode ser dividida entre extrações');
        });
    });
});

test('venda A05 e A08: cartela não rateia e não tem brinde nem texto no pule', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteio) {
        $mod = (int) bd_modalidade($pdo, 25, 13)['modalidade_id'];
        $rateio = dpv_rateio([$sorteio], $mod, BD_CARTELA_13, 1, 1, 1, true);
        assertThrows(fn () => br_registrar($pdo, [$rateio]), 'não pode ser dividida entre extrações');
        bd_com_parametros(bpp_parametros(['valor_milhar_brinde' => '1', 'ativo_quininha' => 'S']), function () use ($pdo, $sorteio, $mod) {
            $b = br_registrar($pdo, [bm_jogo($sorteio, $mod, BD_CARTELA_13, 1, 1, 1, true)]);
            assertSameValue([1, null], [count($b['sorteios']), $b['pule']['milhar_brinde']]);
        });
    });
});

test('venda A05: repetir bilhete com centavo residual volta um item só, com aviso', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 3);
        $repetir = fn (array $jogos) => BilheteRestService::repetir(
            ['_auth' => fd_auth(), 'bilhete_id' => br_registrar($pdo, $jogos)['jb_id']]
        );
        $r = $repetir([dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, 10.00, true)]);
        assertSameValue([3.33], array_column($r['itens'], 'valor_palpite'));
        assertSameValue(1, count($r['avisos']));
        assertTrue(str_contains($r['avisos'][0], 'centavo'), json_encode($r['avisos'], JSON_UNESCAPED_UNICODE));

        // Mesmo palpite em itens com valores diferentes, todos rateados: cada um volta uma vez.
        foreach ([[10.00, 12.00, [3.33, 4.0]], [10.00, 10.01, [3.33, 3.33]], [10.00, 10.00, [3.33, 3.33]]] as [$v1, $v2, $esperado]) {
            $r = $repetir([
                dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, $v1, true), dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, $v2, true),
            ]);
            $valores = array_column($r['itens'], 'valor_palpite');
            sort($valores);
            assertSameValue([$esperado, 1], [$valores, count($r['avisos'])], "{$v1} e {$v2}");
        }

        // Dois itens independentes que diferem em um centavo, ambos em todas as extrações: não se fundem.
        $jogos = [];
        foreach ($ids as $id) {
            $jogos[] = bm_jogo($id, $mod['M'], ['1234'], 1, 1, 3.34, true);
            $jogos[] = bm_jogo($id, $mod['M'], ['1234'], 1, 1, 3.33, true);
        }
        $r = $repetir($jogos);
        assertSameValue([3.34, 3.33], array_column($r['itens'], 'valor_palpite'));
        assertSameValue([], $r['avisos']);
    });
});

test('venda A08: brinde só com a configuração ligada e a partir do valor mínimo', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $vender = fn (float $valor) => br_registrar($pdo, [bm_jogo($sorteio, $mod['M'], ['1234'], 1, 1, $valor, true)]);
        bd_com_parametros(bpp_parametros(['ativo_milharpremiada' => 'N']), function () use ($vender) {
            assertSameValue([], dpv_brindes($vender(50)));
        });
        bd_com_parametros(bpp_parametros(), function () use ($vender) {
            assertSameValue([], dpv_brindes($vender(4.99)));
            foreach ([5.00, 5.01] as $valor) {
                $b = $vender($valor);
                $brindes = dpv_brindes($b);
                assertSameValue(1, count($brindes));
                assertSameValue(1, preg_match('/^\d{4}$/', $brindes[0]['palpites'][0]));
                assertSameValue([1, 1], [$brindes[0]['colocao_inicial'], $brindes[0]['colocao_final']]);
                assertSameValue([0.0, 300.0], [(float) $brindes[0]['total_sorteio'], (float) $brindes[0]['previsao_premio']]);
                assertSameValue($valor, (float) $b['total_bilhete']);
            }
        });
    });
});

test('venda A08: um brinde por bilhete, na extração que corre primeiro; reenvio devolve o mesmo', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        bd_com_parametros(bpp_parametros(), function () use ($pdo, $sorteio, $mod) {
            [$a, $b] = dpv_sorteios($pdo, $sorteio, 2);
            $v = fx_vendedor($pdo);
            $param = ['_auth' => ['id' => $v['usuario_id']], 'data' => [
                'terminal_id' => bm_terminal($pdo, $v), 'chave_idempotencia' => bi_chave(),
                'jogos' => [bm_jogo($b, $mod['M'], ['1234'], 1, 1, 3, true), bm_jogo($a, $mod['M'], ['1234'], 1, 1, 3, true)],
            ]];
            $venda = BilheteRestService::registrar($param);
            assertSameValue([$a], array_column(dpv_brindes($venda), 'sorteio_id'));

            $reenvio = BilheteRestService::registrar($param);
            assertSameValue(true, $reenvio['reenvio']);
            assertSameValue(dpv_brindes($venda), dpv_brindes($reenvio));

            // O brinde não volta ao carrinho.
            $r = BilheteRestService::repetir(['_auth' => fd_auth(), 'bilhete_id' => $venda['jb_id']]);
            assertSameValue([[$mod['M']], []], [array_column($r['itens'], 'modalidade_id'), $r['avisos']]);
        });
    });
});

test('venda A08: brinde premiado paga o valor da época da venda e só no 1º prêmio', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 2);
        $vendas = [];
        bd_com_parametros(bpp_parametros(), function () use ($pdo, $ids, $mod, &$vendas) {
            foreach ($ids as $id) {
                $vendas[$id] = br_registrar($pdo, [bm_jogo($id, $mod['M'], ['0001'], 1, 1, 5, true)]);
            }
        });
        bd_com_parametros(bpp_parametros(['valor_milharpremiada' => '900']), function () use ($pdo, $ids, $vendas) {
            foreach ($ids as $i => $id) {
                $milhar = dpv_brindes($vendas[$id])[0]['palpites'][0];
                $outro  = $milhar === '9999' ? '9998' : '9999';
                $numeros = $i === 0 ? "{$milhar},{$outro},{$outro},{$outro},{$outro}" : "{$outro},{$milhar},{$outro},{$outro},{$outro}";
                $pdo->prepare("UPDATE mov_sorteio SET situacao = 'F', numeros_sorteados = ? WHERE sorteio_id = ?")->execute([$numeros, $id]);
                $b = bpp_detalhe($vendas[$id]['jb_id']);
                $item = dpv_brindes($b)[0];
                assertSameValue($i === 0 ? ['S', 300.0] : ['N', 0.0], [$item['sorteado'], (float) $item['sorteado_valor']]);
                // O texto do pule mostra o prêmio concedido, não o parâmetro que mudou depois.
                assertSameValue('300.00', $b['pule']['milhar_brinde']['valor_premio']);
            }
        });
    });
});

test('venda A08: sem a modalidade Milhar Brinde não há brinde nem texto no pule', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        bd_com_parametros(bpp_parametros(), function () use ($pdo, $sorteio, $mod) {
            $mb = (int) $pdo->query('SELECT modalidade_id FROM cad_modalidade WHERE jogo_id = 20')->fetchColumn();
            $pdo->exec("UPDATE cad_modalidade SET jogo_id = 2 WHERE modalidade_id = {$mb}");
            try {
                $b = br_registrar($pdo, [bm_jogo($sorteio, $mod['M'], ['1234'], 1, 1, 10, true)]);
                assertSameValue([1, null], [count($b['sorteios']), $b['pule']['milhar_brinde']]);
            } finally {
                $pdo->exec("UPDATE cad_modalidade SET jogo_id = 20 WHERE modalidade_id = {$mb}");
            }
        });
    });
});

test('venda A02: os formulários do painel gravam os mínimos, vazio vira sem mínimo e negativo é recusado', function () {
    $pdo = fx_pdo();
    $casos = [
        [ModalidadeForm::class, 2, null], [QuininhaModalidadeForm::class, 25, 'ativo_quininha'],
        [SeninhaModalidadeForm::class, 27, 'ativo_seninha'], [LotinhaModalidadeForm::class, 37, 'ativo_lotinha'],
    ];
    foreach ($casos as [$classe, $jogo, $parametro]) {
        // Modalidade que o próprio formulário aceita salvar sem mudanças.
        $linha = $pdo->query("SELECT * FROM cad_modalidade WHERE jogo_id = {$jogo} ORDER BY modalidade_id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $id = $linha['modalidade_id'];
        $numero = fn ($v) => $v === null ? '' : number_format((float) $v, 2, ',', '.');
        $base = ['multiplicador' => $parametro ? (string) (int) $linha['multiplicador'] : $numero($linha['multiplicador'])] + $linha;
        foreach (['limite_palpite', 'limite_descarga', 'multiplicador_colocacao_01', 'multiplicador_colocacao_02', 'multiplicador_colocacao_03'] as $c) {
            $base[$c] = $numero($linha[$c]);
        }
        $salvar = function (string $premio, string $aposta) use ($pdo, $classe, $base, $id): array {
            $post = array_map('strval', ['valor_minimo_premio' => $premio, 'valor_minimo_aposta' => $aposta] + $base);
            $antes = $_POST;
            $_POST = $post;
            ob_start();
            try {
                (new $classe())->onSave($post);
            } finally {
                $saida = (string) ob_get_clean();
                $_POST = $antes;
            }
            $gravado = $pdo->query("SELECT valor_minimo_premio, valor_minimo_aposta FROM cad_modalidade WHERE modalidade_id = {$id}")->fetch(PDO::FETCH_NUM);
            return [$gravado, $saida];
        };
        $executar = function () use ($salvar, $classe, $parametro) {
            $premio = $parametro === null ? '1.50' : null; // cartela só tem o mínimo por aposta
            [$gravado, $saida] = $salvar('1,50', '1.234,50');
            assertSameValue([$premio, '1234.50'], $gravado, $classe . ' ' . substr(strip_tags($saida), 0, 300));
            [$gravado, $saida] = $salvar('1,50', '-1,00');
            assertSameValue([$premio, '1234.50'], $gravado, $classe);
            assertContainsText('não pode ser negativo', $saida, $classe);
            assertSameValue([null, null], $salvar('', '0,00')[0], $classe);
        };
        try {
            $parametro === null ? $executar() : bd_com_parametros([$parametro => 'S'], $executar);
        } finally {
            unset($linha['modalidade_id']);
            $pdo->prepare('UPDATE cad_modalidade SET ' . implode(', ', array_map(fn ($c) => "{$c} = :{$c}", array_keys($linha))) . " WHERE modalidade_id = {$id}")
                ->execute($linha);
        }
    }
});

test('venda A02: modalidade instantânea grava os mínimos e a venda respeita', function () {
    imf_limpo(function (PDO $pdo) {
        imf_salvar(imf_post(22, ['valor_minimo_premio' => '0,50', 'valor_minimo_aposta' => '2,00']));
        assertSameValue(
            ['0.50', '2.00'],
            $pdo->query('SELECT valor_minimo_premio, valor_minimo_aposta FROM cad_modalidade WHERE jogo_id = 22 ORDER BY modalidade_id DESC LIMIT 1')->fetch(PDO::FETCH_NUM)
        );
    });
    ji_com_modalidade(22, function (PDO $pdo, int $m) {
        bd_com_parametros(['ativo_instantaneo' => 'S'], function () use ($pdo, $m) {
            dpv_minimos($pdo, $m, null, '2.00', fn () => assertThrows(fn () => bji_registrar([bji_item($m)]), 'mínimo por aposta'));
        });
    });
});
