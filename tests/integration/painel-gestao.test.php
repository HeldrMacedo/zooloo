<?php

test('PainelGestao: eventos, escopo, filtros e frequências na WelcomeView', function () {
    $db = fx_pdo();
    [$extracao, $sorteio, $modalidade] = rpt_sorteio($db);
    $antes = $_REQUEST;
    try {
        $db->exec("UPDATE mov_sorteio SET situacao='F', numeros_sorteados='0000,1200,0001,0001,0204'
                   WHERE sorteio_id={$sorteio}");
        $data = $db->query("SELECT data_sorteio FROM mov_sorteio WHERE sorteio_id={$sorteio}")->fetchColumn();
        eg_com_fixture(function ($f) use ($db, $extracao, $sorteio, $modalidade, $data) {
            fx_vincular_area($db, $extracao, $f['areas'][0]);
            try {
                $id = rpt_venda($db, $f, 0, $sorteio, $modalidade, "{$data} 23:59:59", '100.00');
                $db->exec("INSERT INTO mov_jb_sorteio
                    (jb_id, sorteio_id, modalidade_id, palpites, valor_palpites, total_sorteio, comissao_sorteio, sorteado_valor)
                    VALUES ({$id}, {$sorteio}, {$modalidade}, '2345', 20, 20, 2, 0)");
                $cancelado = rpt_venda($db, $f, 0, $sorteio, $modalidade, $data, '90.00', [
                    'sorteado_pago' => 'S', 'sorteado_valor_pago' => '2.00', 'pago_em' => null,
                ]);
                $db->exec("UPDATE mov_jb SET cancelado = 'S' WHERE jb_id = {$cancelado}");
                rpt_venda($db, $f, 1, $sorteio, $modalidade, $data, '600.00');
                rpt_venda($db, $f, 0, $sorteio, $modalidade, '2001-01-01', '7.00', [
                    'sorteado_pago' => 'S', 'sorteado_valor_pago' => '5.00', 'pago_em' => $data,
                ]);
                $_REQUEST = ['inicio' => $data, 'fim' => $data, 'extracao' => $extracao, 'modalidade' => $modalidade];
                eg_como($f['usuarios'][0], function () use ($db) {
                    $bi = PainelGestao::consultar($db, $_REQUEST);
                    $total = $bi['movimento']['total'];
                    assertSameValue('120.00', $total['vendas']);
                    assertSameValue('12.00', $total['comissoes']);
                    assertSameValue('5.00', $total['premios']);
                    assertSameValue('7.00', $total['pagos']);
                    assertSameValue('101.00', $total['saldo']);
                    assertSameValue(1, (int) $total['bilhetes']);
                    assertSameValue(2, (int) $total['apostas']);
                    assertSameValue(1, (int) $bi['historico']['total']['sorteios']);
                    assertSameValue(5, (int) $bi['historico']['total']['quantidade']);
                    assertSameValue(2, (int) $bi['historico']['dezena']['00']);
                    assertSameValue(3, (int) $bi['historico']['grupo']['01']);
                    assertSameValue(2, (int) $bi['historico']['milhar']['0001']);
                    $pos = PainelGestao::consultar($db, ['posicao' => 1] + $_REQUEST);
                    assertSameValue(1, (int) $pos['historico']['grupo'][25]);
                    assertContainsText('R$ 120,00', eg_saida(fn() => (new WelcomeView())->show()));
                    $_REQUEST['inicio'] = '2026-02-30';
                    assertContainsText('datas válidas', eg_saida(fn() => (new WelcomeView())->show()));
                });
                eg_como($f['usuarios'][1], function () use ($db, $extracao, $data) {
                    $bi = PainelGestao::consultar($db, ['inicio' => $data, 'fim' => $data]);
                    assertSameValue('600.00', $bi['movimento']['total']['vendas']);
                    assertTrue(!isset($bi['extracoes'][$extracao]));
                });
                eg_como($f['orfao'], function () use ($db, $extracao) {
                    $_REQUEST = [];
                    $bi = PainelGestao::consultar($db, []);
                    assertSameValue([], $bi['movimento']['dias']);
                    assertSameValue([], $bi['extracoes']);
                    assertContainsText('Sem resultados', eg_saida(fn() => (new WelcomeView())->show()));
                    assertThrows(fn() => PainelGestao::consultar($db, ['extracao' => $extracao]), 'Filtro indisponível');
                    assertThrows(fn() => PainelGestao::consultar($db, ['inicio' => '2026-02-01', 'fim' => '2026-01-01']), '366 dias');
                });
                $_REQUEST = [];
                eg_como($f['admin'], fn() => assertTrue(PainelGestao::consultar($db, []) !== null));
                $db->exec("UPDATE system_user_group SET system_group_id = " . SystemGroup::VENDEDOR_GROUP_ID .
                    " WHERE system_user_id = " . $f['orfao']);
                eg_como($f['orfao'], function () use ($db) {
                    assertSameValue(null, PainelGestao::consultar($db, []));
                    assertTrue(!str_contains(eg_saida(fn() => (new WelcomeView())->show()), 'Visão geral'));
                });
            } finally {
                rpt_limpar_vendas($db, $f);
                $db->exec("DELETE FROM cfg_area_extracao WHERE extracao_id={$extracao}");
            }
        });
    } finally {
        $_REQUEST = $antes;
        fx_limpar_extracao($db, $extracao);
    }
});

test('PainelGestao: gráfico destaca só o primeiro maior dia e a legenda segue o indicador', function () {
    $db = fx_pdo();
    [$extracao, $sorteio, $modalidade] = rpt_sorteio($db);
    $antes = $_REQUEST;
    try {
        eg_com_fixture(function ($f) use ($db, $sorteio, $modalidade) {
            $tela = fn() => eg_saida(fn() => (new WelcomeView())->show());
            try {
                foreach (['2001-03-01' => '10.00', '2001-03-02' => '30.00', '2001-03-03' => '30.00'] as $dia => $valor) {
                    rpt_venda($db, $f, 0, $sorteio, $modalidade, "{$dia} 10:00:00", $valor);
                }
                eg_como($f['usuarios'][0], function () use ($tela, $modalidade) {
                    $_REQUEST = ['inicio' => '2001-03-01', 'fim' => '2001-03-04'];
                    $html = $tela();
                    assertSameValue(1, substr_count($html, 'class="day maior"'));
                    assertContainsText('class="day maior" data-dia="2001-03-02"', $html);
                    assertContainsText('>Maior dia: 02/03, R$ 30,00.</p>', $html);
                    // Cada indicador leva a própria legenda e o próprio dia; quantidade não é dinheiro.
                    assertContainsText('value="bilhetes" data-dia="2001-03-01" data-legenda="Maior dia: 01/03, 1."', $html);
                    assertContainsText('value="pagos" data-dia="" data-legenda="Sem prêmios pagos no período."', $html);
                    foreach (['inicio', 'fim', 'modalidade', 'extracao', 'posicao'] as $campo) {
                        assertSameValue(1, substr_count($html, "name=\"{$campo}\""), $campo);
                    }
                    assertContainsText('<details class="filtros">', $html);
                    $_REQUEST['modalidade'] = $modalidade;
                    assertContainsText('<details class="filtros" open>', $tela());
                    $_REQUEST = ['inicio' => '2001-04-01', 'fim' => '2001-04-04'];
                    assertTrue(!str_contains($tela(), 'day maior'), 'sem vendas não há maior dia');
                });
            } finally {
                rpt_limpar_vendas($db, $f);
            }
        });
    } finally {
        $_REQUEST = $antes;
        fx_limpar_extracao($db, $extracao);
    }
});

test('PainelGestao: sorteio instantâneo só aparece na área de origem', function () {
    ji_com_modalidade(22, function (PDO $db, int $modalidade, int $extracao) {
        eg_com_fixture(function ($f) use ($db, $modalidade, $extracao) {
            $areas = implode(',', $f['areas']);
            try {
                foreach ($f['areas'] as $area) {
                    fx_vincular_area($db, $extracao, $area);
                }
                $sorteio = (int) $db->query("INSERT INTO mov_sorteio
                    (extracao_id, sorteio_numero, data_sorteio, situacao, numeros_sorteados)
                    VALUES ({$extracao}, -999, CURRENT_DATE, 'F', '0042') RETURNING sorteio_id")->fetchColumn();
                rpt_venda($db, $f, 0, $sorteio, $modalidade, date('Y-m-d'), '10.00');
                foreach ($f['usuarios'] as $i => $usuario) {
                    eg_como($usuario, function () use ($db, $extracao, $i) {
                        $bi = PainelGestao::consultar($db, ['extracao' => $extracao]);
                        assertSameValue($i === 0 ? 1 : 0, (int) $bi['historico']['total']['instantaneos']);
                        $regular = PainelGestao::consultar($db, ['extracao' => -1]);
                        assertSameValue(0, (int) $regular['historico']['total']['instantaneos']);
                    });
                }
            } finally {
                rpt_limpar_vendas($db, $f);
                if (isset($sorteio)) {
                    $db->exec("DELETE FROM mov_sorteio WHERE sorteio_id = {$sorteio}");
                }
                $db->exec("DELETE FROM cfg_area_extracao WHERE area_id IN ({$areas})");
            }
        });
    });
});
