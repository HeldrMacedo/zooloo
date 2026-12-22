<?php

declare(strict_types=1);

/**
 * Venda dos jogos instantâneos (MINST, CINST, DINST, GINST) pelo BilheteRestService contra o
 * banco `teste`: sem sorteio_id, resultado no ato, carrinho próprio e sem cancelamento pelo app.
 * Usa ji_com_modalidade (jogos-instantaneos-banco), bd_* (bilhete-dezenas) e bm_terminal.
 */

/** $chave null = gera uma (o bilhete instantâneo exige); false = manda sem chave. */
function bji_param(array $jogos, string|false|null $chave = null): array
{
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $data = ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => $jogos];
    if ($chave !== false) {
        $data['chave_idempotencia'] = $chave ?? 'inst-' . bin2hex(random_bytes(8));
    }
    return ['_auth' => ['id' => $vendedor['usuario_id']], 'data' => $data];
}

function bji_registrar(array $jogos, string|false|null $chave = null): array
{
    return BilheteRestService::registrar(bji_param($jogos, $chave));
}

function bji_item(int $modalidadeId, array $palpites = ['1234'], int $colFim = 1): array
{
    return ['modalidade_id' => $modalidadeId, 'palpites' => $palpites, 'colocacao_inicial' => 1,
            'colocacao_final' => $colFim, 'valor_palpite' => 1.00, 'rateado' => true];
}

/** Apaga o bilhete e os sorteios instantâneos dele (para vendas com mais de uma modalidade). */
function bji_apagar(PDO $pdo, int $jbId): void
{
    $ids = $pdo->query("SELECT sorteio_id FROM mov_jb_sorteio WHERE jb_id = {$jbId}")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec("DELETE FROM mov_jb WHERE jb_id = {$jbId}");
    if ($ids) {
        $pdo->exec('DELETE FROM mov_sorteio WHERE sorteio_id IN (' . implode(',', array_map('intval', $ids)) . ')');
    }
}

test('bilhete instantâneo: Milhar vende sem sorteio_id e já devolve os 5 números', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        $r = bji_registrar([bji_item($modalidadeId)]);
        assertSameValue(false, $r['reenvio']);
        $s = $r['sorteios'][0];
        assertTrue($s['instantanea']);
        assertTrue($s['sorteio_id'] > 0);
        assertSameValue(5, count($s['numeros_sorteados']));
        $n = $s['numeros_sorteados'][0];
        assertSameValue(1, $n['posicao']);
        assertTrue((bool) preg_match('/^\d{4}$/', $n['numero']), $n['numero']);
        assertSameValue(ResultadoSorteio::grupo($n['numero']), $n['grupo']);
        assertSameValue('MINST', $s['modalidade_sigla']);
        assertTrue(in_array($s['sorteado'], ['S', 'N'], true));
        assertSameValue($s['sorteado_valor'], $r['premio_total']);
        assertSameValue(1.0, $r['total_bilhete']);
    });
});

test('bilhete instantâneo: Centena, Dezena e Grupo vendem com os palpites das pules', function () {
    foreach ([38 => ['667', '498', '846'], 39 => ['85', '94'], 40 => ['15']] as $jogoId => $palpites) {
        ji_com_modalidade($jogoId, function (PDO $pdo, int $modalidadeId) use ($palpites) {
            $r = bji_registrar([bji_item($modalidadeId, $palpites, 5)]);
            $s = $r['sorteios'][0];
            assertTrue($s['instantanea']);
            assertSameValue(5, count($s['numeros_sorteados']));
            assertSameValue($palpites, $s['palpites']);
            assertSameValue(5, $s['colocao_final']);
        });
    }
});

test('bilhete instantâneo: Milhar e Grupo no mesmo bilhete, um sorteio cada, sorteios_ids com os dois', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $milhar) {
        ji_com_modalidade(40, function (PDO $pdo, int $grupo) use ($milhar) {
            $r = bji_registrar([bji_item($milhar, ['1111']), bji_item($grupo, ['15'])]);
            try {
                $ids = array_map(fn ($s) => $s['sorteio_id'], $r['sorteios']);
                assertSameValue(2, count(array_unique($ids)));
                $jb = $pdo->query("SELECT sorteios_ids, sorteios_quantidade FROM mov_jb WHERE jb_id = {$r['jb_id']}")->fetch(PDO::FETCH_ASSOC);
                sort($ids);
                assertSameValue(implode(',', $ids), $jb['sorteios_ids']);
                assertSameValue(2, (int) $jb['sorteios_quantidade']);
                $soma = round(array_sum(array_column($r['sorteios'], 'sorteado_valor')), 2);
                assertSameValue($soma, $r['premio_total']);
            } finally {
                bji_apagar($pdo, (int) $r['jb_id']);
            }
        });
    });
});

test('bilhete instantâneo: reenvio com a mesma chave não sorteia de novo', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        $chave = 'inst-' . bin2hex(random_bytes(6));
        $a = bji_registrar([bji_item($modalidadeId)], $chave);
        $b = bji_registrar([bji_item($modalidadeId)], $chave);
        assertTrue($b['reenvio']);
        assertSameValue($a['jb_id'], $b['jb_id']);
        assertSameValue($a['sorteios'][0]['numeros_sorteados'], $b['sorteios'][0]['numeros_sorteados']);
        $qtd = (int) $pdo->query("SELECT COUNT(*) FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId}")->fetchColumn();
        assertSameValue(1, $qtd);
    });
});

test('bilhete instantâneo: desligado em cfg_parametros não vende nenhum dos quatro', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $modalidadeId) {
        bd_com_parametros(['ativo_instantaneo' => 'N'], function () use ($modalidadeId) {
            assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['85'])]), 'Jogo instantâneo não está liberado para venda.');
        });
    });
});

test('bilhete instantâneo: sem extração instantânea a venda é recusada com mensagem clara', function () {
    $pdo = fx_pdo();
    $ext = $pdo->query("SELECT extracao_id FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchAll(PDO::FETCH_COLUMN);
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        $pdo->exec("UPDATE cad_extracao SET extracao_instantanea = 'N' WHERE extracao_id = {$extracaoId}");
        try {
            assertThrows(fn () => bji_registrar([bji_item($modalidadeId)]), 'Jogos instantâneos não estão configurados.');
        } finally {
            $pdo->exec("UPDATE cad_extracao SET extracao_instantanea = 'S' WHERE extracao_id = {$extracaoId}");
        }
    });
    assertSameValue($ext, $pdo->query("SELECT extracao_id FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchAll(PDO::FETCH_COLUMN));
});

test('bilhete instantâneo: misturar com Jogo do Bicho é recusado', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        bd_com_sorteio(1, function (PDO $pdo, int $sorteioId) use ($modalidadeId) {
            $milhar = bm_garantir_modalidades($pdo, ['M']);
            try {
                $jb = bji_item($milhar['mapa']['M']) + ['sorteio_id' => $sorteioId];
                assertThrows(fn () => bji_registrar([$jb, bji_item($modalidadeId)]), 'Jogo instantâneo é vendido em bilhete separado.');
                $v = BilheteRestService::validar(bji_param([$jb, bji_item($modalidadeId)]));
                assertSameValue(false, $v['valido']);
                assertSameValue('Jogo instantâneo é vendido em bilhete separado.', $v['erro_geral']);
            } finally {
                bm_remover_modalidades($pdo, $milhar['criadas']);
            }
        });
    });
});

test('bilhete instantâneo: validar aceita o item sem sorteio_id', function () {
    ji_com_modalidade(40, function (PDO $pdo, int $modalidadeId) {
        $v = BilheteRestService::validar(bji_param([bji_item($modalidadeId, ['05', '15'])]));
        assertSameValue(true, $v['valido'], json_encode($v));
        assertSameValue(2.0, $v['total_bilhete']);
        $qtd = (int) $pdo->query("SELECT COUNT(*) FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId}")->fetchColumn();
        assertSameValue(0, $qtd, 'validar não grava nem sorteia');
    });
});

test('bilhete instantâneo: palpite fora do formato e colocação acima da modalidade são recusados', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['123'])]), 'Milhar inválida: 123');
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['1234', '1234'])]), 'Milhar repetida: 1234');
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['1234'], 6)]), 'Colocação inválida: escolha do 1º ao 5º prêmio.');
    });
    ji_com_modalidade(40, function (PDO $pdo, int $modalidadeId) {
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['5'])]), 'Grupo inválido: 5');
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['15'], 2)]), 'Colocação inválida: escolha só o 1º prêmio.');
    }, ['qtd_premios' => 1]);
});

test('bilhete instantâneo: quantidade máxima de palpites da modalidade', function () {
    ji_com_modalidade(40, function (PDO $pdo, int $modalidadeId) {
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['05', '15'])]), 'Esta modalidade aceita no máximo 1 palpite por aposta.');
        $r = bji_registrar([bji_item($modalidadeId, ['15'])]);
        assertSameValue(['15'], $r['sorteios'][0]['palpites']);
    }, ['qtd_max_palpites' => 1]);
});

test('bilhete instantâneo: palpite com cotação 0 é recusado no registrar e no validar', function () {
    // [jogo, palpite a 0%, palpite a 50%, palpite a 0% com cadastro inativo]
    foreach ([[22, '1234', '5555', '6666'], [38, '123', '555', '666'], [39, '12', '55', '66'], [40, '05', '15', '25']] as [$jogoId, $zero, $metade, $inativo]) {
        ji_com_modalidade($jogoId, function (PDO $pdo, int $modalidadeId) use ($zero, $metade, $inativo) {
            $ids = [];
            try {
                $ids[] = bm_inserir_cotado($pdo, $modalidadeId, $zero, 0.00);
                $ids[] = bm_inserir_cotado($pdo, $modalidadeId, $metade, 50.00);
                $ids[] = bm_inserir_cotado($pdo, $modalidadeId, $inativo, 0.00, 'N');

                assertThrows(fn () => bji_registrar([bji_item($modalidadeId, [$metade, $zero])]), "Número {$zero} indisponível");
                $v = BilheteRestService::validar(bji_param([bji_item($modalidadeId, [$zero])]));
                assertSameValue(false, $v['valido']);
                assertSameValue("Número {$zero} indisponível", $v['erros'][0]['mensagem']);
                $qtd = (int) $pdo->query("SELECT COUNT(*) FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId}")->fetchColumn();
                assertSameValue(0, $qtd, 'a recusa não grava nem sorteia');

                $r = bji_registrar([bji_item($modalidadeId, [$metade, $inativo])]);
                assertSameValue([$metade, $inativo], $r['sorteios'][0]['palpites']);
            } finally {
                bm_remover_cotados($pdo, $ids);
            }
        });
    }
});

test('bilhete instantâneo: trava sem saída vira mensagem para o vendedor e nada é gravado', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $modalidadeId) {
        // 99 dezenas do 1º ao 5º premiam quase sempre (só perde se as 5 milhares terminarem em
        // 00) acima do limite por poule: o sorteio esgota as tentativas. As 100 dezenas o PHP já
        // recusa antes de sortear.
        assertThrows(
            fn () => bji_registrar([bji_item($modalidadeId, array_slice(ji_numeros(2, 100), 1), 5)]),
            'Não foi possível fazer o sorteio desta aposta dentro do limite da banca.'
        );
        $qtd = (int) $pdo->query("SELECT COUNT(*) FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId}")->fetchColumn();
        assertSameValue(0, $qtd);
    }, ['limite_min_sorteio_colocacao_diario' => 10]);
});

test('bilhete instantâneo: vendedor não cancela pelo app', function () {
    ji_com_modalidade(38, function (PDO $pdo, int $modalidadeId) {
        $r = bji_registrar([bji_item($modalidadeId, ['667'])]);
        $vendedor = fx_vendedor($pdo);
        $antes = $pdo->query("SELECT pode_cancelar FROM cad_vendedor WHERE vendedor_id = {$vendedor['vendedor_id']}")->fetchColumn();
        $pdo->exec("UPDATE cad_vendedor SET pode_cancelar = 'S' WHERE vendedor_id = {$vendedor['vendedor_id']}");
        try {
            assertThrows(
                fn () => BilheteRestService::cancelar(['_auth' => ['id' => $vendedor['usuario_id']], 'bilhete_id' => $r['jb_id'], 'data' => ['motivo' => 'Cliente desistiu']]),
                'Bilhete instantâneo não pode ser cancelado: o sorteio já foi feito.'
            );
            $cancelado = $pdo->query("SELECT cancelado FROM mov_jb WHERE jb_id = {$r['jb_id']}")->fetchColumn();
            assertSameValue('N', $cancelado);
        } finally {
            $pdo->exec('UPDATE cad_vendedor SET pode_cancelar = ' . $pdo->quote((string) $antes) . " WHERE vendedor_id = {$vendedor['vendedor_id']}");
        }
    });
});

test('bilhete instantâneo: detalhe de bilhete de Jogo do Bicho ganha os campos novos', function () {
    bd_com_sorteio(1, function (PDO $pdo, int $sorteioId) {
        $milhar = bm_garantir_modalidades($pdo, ['M']);
        try {
            $r = bji_registrar([bji_item($milhar['mapa']['M']) + ['sorteio_id' => $sorteioId]]);
            $s = $r['sorteios'][0];
            assertSameValue(false, $s['instantanea']);
            assertSameValue([], $s['numeros_sorteados']);
            assertSameValue('0', $s['sorteado_colocacao']);
            assertSameValue(0.0, $r['premio_total']);
            $pdo->exec("DELETE FROM mov_jb WHERE jb_id = {$r['jb_id']}");
        } finally {
            bm_remover_modalidades($pdo, $milhar['criadas']);
        }
    });
});

test('modalidades: instantâneos não aparecem no Jogo do Bicho, só no tipo 5', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $milhar) {
        ji_com_modalidade(40, function (PDO $pdo, int $grupo) use ($milhar) {
            $ids = fn (int $filtro) => array_column(ModalidadeRestService::listar(['filtro_banca' => $filtro]), 'modalidade_id');
            assertTrue(!in_array($milhar, $ids(1), true));
            assertTrue(!in_array($grupo, $ids(1), true));
            assertSameValue([$milhar, $grupo], array_values(array_intersect($ids(5), [$milhar, $grupo])));
            $mod = array_values(array_filter(ModalidadeRestService::listar(['filtro_banca' => 5]),
                fn ($m) => $m['modalidade_id'] === $grupo))[0];
            assertSameValue(5, $mod['qtd_premios']);
            assertSameValue(1, $mod['qtd_max_palpites']);
            assertSameValue('GINST', $mod['sigla']);
            $mil = array_values(array_filter(ModalidadeRestService::listar(['filtro_banca' => 5]),
                fn ($m) => $m['modalidade_id'] === $milhar))[0];
            assertSameValue(null, $mil['qtd_max_palpites']);
        }, ['qtd_max_palpites' => 1]);
    });
});

test('jogos: Mod. Instantânea aparece com modalidade ativa e some quando desligada', function () {
    $outras = (int) fx_pdo()->query(
        "SELECT COUNT(*) FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
          WHERE j.filtro_banca = 5 AND m.ativo = 'S' AND j.ativo = 'S'"
    )->fetchColumn();
    $instantaneo = fn () => array_values(array_filter(ModalidadeRestService::jogos([]), fn ($j) => $j['filtro_banca'] === 5));
    if ($outras === 0) {
        assertSameValue([], $instantaneo());
    }
    ji_com_modalidade(39, function () use ($instantaneo) {
        bd_com_parametros(['ativo_instantaneo' => 'S'], function () use ($instantaneo) {
            assertSameValue([['filtro_banca' => 5, 'sigla' => 'INST', 'nome' => 'Mod. Instantânea', 'modo_resultado' => 'N']], $instantaneo());
            $siglas = array_column(ModalidadeRestService::jogos([]), 'sigla');
            assertSameValue('INST', end($siglas));
        });
        bd_com_parametros(['ativo_instantaneo' => 'N'], fn () => assertSameValue([], $instantaneo()));
    });
});

test('jogos: Mod. Instantânea traz o modo do resultado da banca', function () {
    $instantaneo = fn () => array_values(array_filter(ModalidadeRestService::jogos([]), fn ($j) => $j['filtro_banca'] === 5));
    ji_com_modalidade(39, function () use ($instantaneo) {
        foreach (['C', 'A', 'N'] as $modo) {
            bd_com_parametros(['ativo_instantaneo' => 'S', 'modo_resultado_instantaneo' => $modo], function () use ($instantaneo, $modo) {
                assertSameValue($modo, $instantaneo()[0]['modo_resultado']);
            });
        }
        // Os outros jogos não ganham o campo.
        foreach (ModalidadeRestService::jogos([]) as $jogo) {
            if ($jogo['filtro_banca'] !== 5) {
                assertTrue(!array_key_exists('modo_resultado', $jogo));
            }
        }
    });
});

test('resultados: sorteio instantâneo aparece nos recentes do Jogo do Bicho, marcado como instantâneo', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        // Sem vínculo em cfg_area_extracao: a venda instantânea vale em toda área, o resultado também.
        $vendedor = fx_vendedor($pdo);
        $pdo->exec("DELETE FROM cfg_area_extracao WHERE extracao_id = {$extracaoId}");
        $bilhete = bji_registrar([bji_item($modalidadeId)]);
        $sorteio = $bilhete['sorteios'][0];
        $r = ResultadoRestService::recentes(['_auth' => ['id' => $vendedor['usuario_id']], 'extracao_id' => $extracaoId]);
        $achou = array_values(array_filter($r['resultados'], fn ($x) => $x['sorteio_id'] === (int) $sorteio['sorteio_id']));
        assertSameValue(1, count($achou));
        assertTrue($achou[0]['instantanea']);
        assertSameValue($sorteio['numeros_sorteados'], $achou[0]['numeros']);
    });
});

test('bilhete instantâneo: sem chave_idempotencia é recusado (o reenvio sortearia de novo)', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId)], false), 'Bilhete instantâneo precisa da chave_idempotencia.');
        $qtd = (int) $pdo->query("SELECT COUNT(*) FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId}")->fetchColumn();
        assertSameValue(0, $qtd);
    });
});

test('bilhete instantâneo: extração instantânea inativa não vende', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        $ativo = $pdo->query("SELECT ativo FROM cad_extracao WHERE extracao_id = {$extracaoId}")->fetchColumn();
        $pdo->exec("UPDATE cad_extracao SET ativo = 'N' WHERE extracao_id = {$extracaoId}");
        try {
            assertThrows(fn () => bji_registrar([bji_item($modalidadeId)]), 'Jogo instantâneo não está liberado para venda.');
        } finally {
            $pdo->prepare('UPDATE cad_extracao SET ativo = ? WHERE extracao_id = ?')->execute([$ativo, $extracaoId]);
        }
    });
});

test('bilhete instantâneo: milhar 0000 é vendida', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        $r = bji_registrar([bji_item($modalidadeId, ['0000'])]);
        assertSameValue(['0000'], $r['sorteios'][0]['palpites']);
    });
});

test('bilhete instantâneo: 25 itens no mesmo bilhete gravam todos os sorteios em sorteios_ids', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        $itens = array_map(fn ($i) => bji_item($modalidadeId, [str_pad((string) (1000 + $i), 4, '0', STR_PAD_LEFT)]), range(1, 25));
        $r = bji_registrar($itens);
        $ids = array_map(fn ($s) => $s['sorteio_id'], $r['sorteios']);
        sort($ids);
        $jb = $pdo->query("SELECT sorteios_ids, sorteios_quantidade FROM mov_jb WHERE jb_id = {$r['jb_id']}")->fetch(PDO::FETCH_ASSOC);
        assertSameValue(implode(',', $ids), $jb['sorteios_ids']);
        assertSameValue(25, (int) $jb['sorteios_quantidade']);
    });
});

test('bilhete instantâneo: Dezena com as 100 dezenas é recusada (sempre ganharia)', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $modalidadeId) {
        $todas = array_map(fn ($i) => str_pad((string) $i, 2, '0', STR_PAD_LEFT), range(0, 99));
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, $todas)]), 'todos os palpites possíveis');
    });
});

test('bilhete instantâneo: repetir devolve os dois instantâneos iguais', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        $r = bji_registrar([bji_item($modalidadeId), bji_item($modalidadeId)]);
        try {
            $repetido = br_repetir($r['jb_id']);
            assertSameValue(2, count($repetido['itens']));
            assertSameValue([], $repetido['avisos']);
        } finally {
            bji_apagar($pdo, (int) $r['jb_id']);
        }
    });
});
