<?php

declare(strict_types=1);

use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;

test('relatorios: todas as listagens atualizadas instanciam e renderizam paginação', function () {
    $classes = [
        'PremiacaoList',
        'DescarregoList',
        'ApuracaoList',
        'BilheteList',
        'ConsultaVendasList',
        'GeralCaixaJbList',
        'GeralComissaoList',
        'GeralFinanceiroList',
        'ColetaList',
        'MapaApostasList',
        'MovimentoExtracaoList',
        'MovimentoVendasExtracaoList',
        'MovimentoVendasModalidadeList',
        'MovimentoVendasVendedorList',
        'VendasPorSorteioList',
        'AreaExtracaoList',
    ];

    foreach ($classes as $cls) {
        TSession::setValue($cls . '_filter', null);
        TSession::setValue($cls . '_filter_data', null);
        ob_start();
        try {
            $page = new $cls();
            $page->show();
        } finally {
            $html = (string) ob_get_clean();
        }
        assertContainsText('tpagenavigation', $html, "{$cls} deve renderizar paginação");
    }
});

function rpt_inserir_jb(PDO $pdo, array $v, int $sorteioId, int $bilheteNumero, string $cancelado = 'N'): int
{
    $terminal = (int) $pdo->query('SELECT terminal_id FROM cad_terminal ORDER BY terminal_id LIMIT 1')->fetchColumn();
    $stmt = $pdo->prepare(
        "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                             bilhete_numero, data_hora, total_bilhete, comissao_valor, cancelado)
         VALUES (?, ?, ?, ?, 1, ?, ?, ?, 0, 0, ?) RETURNING jb_id"
    );
    $stmt->execute([$v['area_id'], $v['coletor_id'], $terminal, (string) $sorteioId, $v['vendedor_id'], $bilheteNumero, date('Y-m-d H:i:s'), $cancelado]);
    return (int) $stmt->fetchColumn();
}

test('PremiacaoList: exibe total nas colunas via DatagridMath (tfoot) e paginação', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $idExtracao = fx_criar_extracao($pdo, [
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S',
        'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
    ]);
    $sorteioId = (int) $pdo->query("SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = {$idExtracao} ORDER BY sorteio_id LIMIT 1")->fetchColumn();

    try {
        $modalidadeId = (int) $pdo->query("SELECT modalidade_id FROM cad_modalidade LIMIT 1")->fetchColumn();
        assertTrue($modalidadeId > 0, 'Precisa de uma modalidade cadastrada no banco de teste');

        $jbId = rpt_inserir_jb($pdo, $vendedor, $sorteioId, 99001, 'N');

        $pdo->exec("
            INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade, colocao_inicial, colocao_final, valor_palpites, total_sorteio, comissao_sorteio, sorteado, sorteado_valor, sorteado_pago, sorteado_colocacao)
            VALUES
                ({$jbId}, {$sorteioId}, {$modalidadeId}, '1234', 1, 1, 1, 15.00, 15.00, 1.50, 'S', 120.00, 'N', '01'),
                ({$jbId}, {$sorteioId}, {$modalidadeId}, '5678', 1, 1, 1, 25.00, 25.00, 2.50, 'S', 80.00, 'N', '01')
        ");

        TSession::setValue('PremiacaoList_filter', [
            'data_ini'    => date('Y-m-d'),
            'data_fim'    => date('Y-m-d'),
            'extracao_id' => $idExtracao,
            'pago'        => 'N',
        ]);

        ob_start();
        try {
            $page = new PremiacaoList();
            $page->onReload([]);
            $page->show();
        } finally {
            $html = (string) ob_get_clean();
        }

        assertContainsText('tdatagrid_footer', $html);
        assertContainsText('R$ 40,00', $html);
        assertContainsText('R$ 200,00', $html);
        assertContainsText('tpagenavigation', $html);
    } finally {
        TSession::setValue('PremiacaoList_filter', null);
        if (!empty($jbId)) {
            $pdo->exec("DELETE FROM mov_jb_sorteio WHERE jb_id = {$jbId}");
            $pdo->exec("DELETE FROM mov_jb WHERE jb_id = {$jbId}");
        }
        fx_limpar_extracao($pdo, $idExtracao);
    }
});

test('ConsultaVendasList: total nas colunas exclui itens CANCELADO no tfoot', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $idExtracao = fx_criar_extracao($pdo, [
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S',
        'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
    ]);
    $sorteioId = (int) $pdo->query("SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = {$idExtracao} ORDER BY sorteio_id LIMIT 1")->fetchColumn();

    try {
        $modalidadeId = (int) $pdo->query("SELECT modalidade_id FROM cad_modalidade LIMIT 1")->fetchColumn();

        $jbAtivo = rpt_inserir_jb($pdo, $vendedor, $sorteioId, 99002, 'N');
        $jbCancelado = rpt_inserir_jb($pdo, $vendedor, $sorteioId, 99003, 'S');

        $pdo->exec("
            INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade, colocao_inicial, colocao_final, valor_palpites, total_sorteio, comissao_sorteio, sorteado_valor, previsao_premio)
            VALUES
                ({$jbAtivo}, {$sorteioId}, {$modalidadeId}, '1111', 1, 1, 1, 30.00, 30.00, 3.00, 0, 100.00),
                ({$jbCancelado}, {$sorteioId}, {$modalidadeId}, '2222', 1, 1, 1, 90.00, 90.00, 9.00, 0, 300.00)
        ");
        $pdo->exec("UPDATE mov_jb_sorteio SET comissao_sorteio = 3.00, previsao_premio = 100.00 WHERE jb_id = {$jbAtivo}");
        $pdo->exec("UPDATE mov_jb_sorteio SET comissao_sorteio = 9.00, previsao_premio = 300.00 WHERE jb_id = {$jbCancelado}");

        TSession::setValue('ConsultaVendasList_filter', [
            'data_ini'    => date('Y-m-d'),
            'data_fim'    => date('Y-m-d'),
            'extracao_id' => $idExtracao,
            'situacao'    => '',
        ]);

        ob_start();
        try {
            $page = new ConsultaVendasList();
            $page->onReload([]);
            $page->show();
        } finally {
            $html = (string) ob_get_clean();
        }

        assertContainsText('tdatagrid_footer', $html);
        // Apenas o ativo deve entrar no tfoot
        assertContainsText('R$ 3,00', $html);
        assertContainsText('R$ 30,00', $html);
        assertContainsText('R$ 100,00', $html);
    } finally {
        TSession::setValue('ConsultaVendasList_filter', null);
        foreach ([$jbAtivo ?? null, $jbCancelado ?? null] as $jid) {
            if ($jid) {
                $pdo->exec("DELETE FROM mov_jb_sorteio WHERE jb_id = {$jid}");
                $pdo->exec("DELETE FROM mov_jb WHERE jb_id = {$jid}");
            }
        }
        fx_limpar_extracao($pdo, $idExtracao);
    }
});

test('relatorios: abertura inicial e consulta vazia não exibem TMessage de resultado vazio', function () {
    $classes = [
        'ApuracaoList',
        'BilheteList',
        'DescarregoList',
        'MovimentoExtracaoList',
        'GeralFinanceiroList',
        'GeralComissaoList',
        'MovimentoVendasModalidadeList',
        'MovimentoVendasExtracaoList',
        'MovimentoVendasVendedorList',
        'MapaApostasList',
        'GeralCaixaJbList',
    ];

    foreach ($classes as $cls) {
        TSession::setValue($cls . '_filter', null);
        TSession::setValue($cls . '_filter_data', null);
        ob_start();
        try {
            $page = new $cls();
            $page->show();
        } finally {
            $html = (string) ob_get_clean();
        }

        assertContainsText('Nenhum registro encontrado', $html, "{$cls} deve mostrar Nenhum registro encontrado na entrada");
        assertTrue(strpos($html, '__adianti_message') === false, "{$cls} não deve exibir TMessage ao entrar");
        assertTrue(strpos($html, 'Não existe resultado') === false, "{$cls} não deve exibir aviso de resultado vazio ao entrar");
        assertTrue(strpos($html, 'Selecione uma extração') === false, "{$cls} não deve exibir aviso de extração ao entrar");
    }

    // Consulta explícita com filtro sem registros também não deve exibir TMessage
    $pdo = fx_pdo();
    $idExtracao = fx_criar_extracao($pdo, [
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S',
        'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
    ]);

    try {
        $filtrosVazios = [
            'ApuracaoList'                 => ['data' => '2099-01-01'],
            'BilheteList'                  => ['data_ini' => '2099-01-01'],
            'DescarregoList'               => ['data' => '2099-01-01', 'extracao_id' => $idExtracao],
            'MovimentoExtracaoList'        => ['data_ini' => '2099-01-01', 'data_fim' => '2099-01-01'],
            'GeralFinanceiroList'          => ['data_ini' => '2099-01-01', 'data_fim' => '2099-01-01'],
            'GeralComissaoList'            => ['data_ini' => '2099-01-01', 'data_fim' => '2099-01-01'],
            'MovimentoVendasModalidadeList'=> ['data_ini' => '2099-01-01', 'data_fim' => '2099-01-01'],
            'MovimentoVendasExtracaoList'  => ['data_ini' => '2099-01-01', 'data_fim' => '2099-01-01'],
            'MovimentoVendasVendedorList'  => ['data_ini' => '2099-01-01', 'data_fim' => '2099-01-01'],
            'MapaApostasList'              => ['data' => '2099-01-01'],
            'GeralCaixaJbList'             => ['data_ini' => '2099-01-01', 'data_fim' => '2099-01-01'],
        ];

        foreach ($filtrosVazios as $cls => $filtro) {
            TSession::setValue($cls . '_filter', $filtro);
            ob_start();
            try {
                $page = new $cls();
                $page->onReload([]);
                $page->show();
            } finally {
                $html = (string) ob_get_clean();
                TSession::setValue($cls . '_filter', null);
                TSession::setValue($cls . '_filter_data', null);
            }

            assertContainsText('Nenhum registro encontrado', $html, "{$cls} deve mostrar Nenhum registro encontrado em busca vazia");
            assertTrue(strpos($html, '__adianti_message') === false, "{$cls} não deve exibir TMessage em busca sem registros");
            assertTrue(strpos($html, 'Não existe resultado') === false, "{$cls} não deve exibir aviso de resultado vazio em busca sem registros");
        }
    } finally {
        fx_limpar_extracao($pdo, $idExtracao);
    }
});

/**
 * Bilhete de um palpite do vendedor $i da fixture eg_criar (área nova, isolada dos dados do banco
 * teste). $extra completa a linha de mov_jb_sorteio (prêmio, pagamento). Devolve o jb_id.
 */
function rpt_venda(PDO $pdo, array $f, int $i, int $sorteioId, int $modalidadeId, string $dataHora, string $total, array $extra = [], ?int $vendedorId = null): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                             bilhete_numero, data_hora, total_bilhete, comissao_valor, cancelado)
         VALUES (?, ?, ?, ?, 1, ?, ?, ?, 0, 0, 'N') RETURNING jb_id"
    );
    $stmt->execute([$f['areas'][$i], $f['gerentes'][$i], $f['terminais'][$i], (string) $sorteioId,
                    $vendedorId ?? $f['vendedores'][$i], random_int(900000, 999999), $dataHora]);
    $jbId = (int) $stmt->fetchColumn();

    $linha = $extra + [
        'jb_id' => $jbId, 'sorteio_id' => $sorteioId, 'modalidade_id' => $modalidadeId,
        'palpites' => '1234', 'palpites_quantidade' => 1, 'colocao_inicial' => 1, 'colocao_final' => 1,
        'valor_palpites' => $total, 'total_sorteio' => $total, 'comissao_sorteio' => bcmul($total, '0.10', 2),
        'sorteado' => 'S', 'sorteado_valor' => '5.00', 'sorteado_pago' => 'N', 'sorteado_colocacao' => '01',
    ];
    $pdo->prepare('INSERT INTO mov_jb_sorteio (' . implode(', ', array_keys($linha)) . ') VALUES ('
        . implode(', ', array_fill(0, count($linha), '?')) . ')')->execute(array_values($linha));
    return $jbId;
}

function rpt_limpar_vendas(PDO $pdo, array $f): void
{
    $vend = implode(',', array_map('intval', $f['vendedores']));
    $pdo->exec("DELETE FROM mov_jb_sorteio WHERE jb_id IN (SELECT jb_id FROM mov_jb WHERE vendedor_id IN ({$vend}))");
    $pdo->exec("DELETE FROM mov_jb WHERE vendedor_id IN ({$vend})");
}

/** HTML do rodapé (tfoot) da listagem depois do onReload com $filtro; falha se a tela der erro. */
function rpt_rodape(string $cls, array $filtro): string
{
    TSession::setValue($cls . '_filter', $filtro);
    ob_start();
    try {
        $page = new $cls();
        method_exists($page, 'onReload') ? $page->onReload([]) : $page->onLoad([]);
        $page->show();
    } finally {
        $html = (string) ob_get_clean();
        TSession::setValue($cls . '_filter', null);
        TSession::setValue($cls . '_filter_data', null);
    }
    // Os controllers trocam exceção de SQL por TMessage: sem isto, rodapé vazio passaria por filtro.
    assertTrue(strpos($html, '__adianti_message') === false, "{$cls}: a tela exibiu mensagem/erro");
    $ini = strpos($html, '<tfoot');
    return $ini === false ? '' : substr($html, $ini, strpos($html, '</tfoot>', $ini) - $ini);
}

/** @return array{0:int,1:int,2:int} extração, sorteio e modalidade para as vendas de teste */
function rpt_sorteio(PDO $pdo): array
{
    $idExtracao = fx_criar_extracao($pdo, [
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S',
        'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
    ]);
    $sorteioId = (int) $pdo->query("SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = {$idExtracao} ORDER BY sorteio_id LIMIT 1")->fetchColumn();
    $modalidadeId = (int) $pdo->query("SELECT modalidade_id FROM cad_modalidade cm JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id
                                       WHERE ij.filtro_banca = 1 AND TRIM(ij.abreviacao) = 'M' ORDER BY modalidade_id LIMIT 1")->fetchColumn();
    return [$idExtracao, $sorteioId, $modalidadeId];
}

test('relatórios: o rodapé soma a consulta inteira, não só a página de 10 linhas', function () {
    $pdo = fx_pdo();
    [$idExtracao, $sorteioId, $modalidadeId] = rpt_sorteio($pdo);
    // Mais 11 extrações (um sorteio cada): os relatórios por extração/sorteio também passam de 10 linhas.
    $extras = [];
    for ($k = 0; $k < 11; $k++) {
        $extras[] = rpt_sorteio($pdo);
    }
    try {
        eg_com_fixture(function (array $f) use ($pdo, $idExtracao, $sorteioId, $modalidadeId, $extras) {
            // Mais 11 vendedores na área A ("EG EXTRA" vem antes de "EG VENDEDOR" na ordem por nome).
            $vendedores = [];
            for ($n = 1; $n <= 11; $n++) {
                $id = eg_id('cad_vendedor', 'vendedor_id');
                $pdo->prepare(
                    "INSERT INTO cad_vendedor (vendedor_id, area_id, coletor_id, nome, comissao, pode_cancelar, limite_venda,
                                               exibe_comissao, exibe_premiacao, treinamento, ativo)
                     VALUES (?, ?, ?, ?, 10, 'N', 100, 'S', 'S', 'N', 'S')"
                )->execute([$id, $f['areas'][0], $f['gerentes'][0], sprintf('EG EXTRA %02d %s', $n, uniqid())]);
                $vendedores[] = $id;
            }
            $vendIn = implode(',', $vendedores);
            try {
                assertTrue($modalidadeId > 0, 'banco teste sem modalidade de milhar');
                $agora = date('Y-m-d H:i:s');
                // 12 vendas de 10,00 na extração principal: 12 vendedores e 12 palpites diferentes.
                foreach (array_merge([$f['vendedores'][0]], $vendedores) as $n => $vend) {
                    rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, $agora, '10.00', ['palpites' => sprintf('%04d', 1000 + $n)], $vend);
                }
                // Mais 11 vendas de 10,00 do vendedor A, uma em cada extração extra.
                foreach ($extras as [, $sorteioExtra]) {
                    rpt_venda($pdo, $f, 0, $sorteioExtra, $modalidadeId, $agora, '10.00');
                }

                $hoje = date('Y-m-d');
                $periodo = ['data_ini' => $hoje, 'data_fim' => $hoje, 'area_id' => $f['areas'][0]];
                $porExtracao = $periodo + ['extracao_id' => $idExtracao];
                // Só a extração principal: R$ 120,00; o período todo: R$ 230,00.
                $filtros = [
                    'ApuracaoList'                  => [['data' => $hoje] + $porExtracao, 'R$ 120,00'],
                    'BilheteList'                   => [$porExtracao, 'R$ 120,00'],
                    'ConsultaVendasList'            => [$porExtracao, 'R$ 120,00'],
                    'GeralComissaoList'             => [$porExtracao, 'R$ 120,00'],
                    'MapaApostasList'               => [$porExtracao + ['modalidade_id' => $modalidadeId], 'R$ 120,00'],
                    'MovimentoExtracaoList'         => [$porExtracao, 'R$ 120,00'],
                    'PremiacaoList'                 => [$porExtracao + ['pago' => 'N'], 'R$ 120,00'],
                    'GeralCaixaJbList'              => [$periodo, 'R$ 230,00'],
                    'GeralFinanceiroList'           => [$periodo, 'R$ 230,00'],
                    'MovimentoVendasExtracaoList'   => [$periodo, 'R$ 230,00'],
                    // shortcut: só existe uma modalidade de milhar no banco teste, então aqui é uma linha só.
                    'MovimentoVendasModalidadeList' => [$periodo, 'R$ 230,00'],
                    'MovimentoVendasVendedorList'   => [$periodo, 'R$ 230,00'],
                    'VendasPorSorteioList'          => [[], 'R$ 230,00'],
                ];
                // Como gerente da área nova: o escopo também isola a VendasPorSorteio, que não tem filtro.
                eg_como($f['usuarios'][0], function () use ($filtros) {
                    foreach ($filtros as $cls => [$filtro, $esperado]) {
                        assertContainsText($esperado, rpt_rodape($cls, $filtro), "{$cls}: rodapé com todas as páginas");
                    }
                });
            } finally {
                rpt_limpar_vendas($pdo, $f);
                $pdo->exec("DELETE FROM mov_jb_sorteio WHERE jb_id IN (SELECT jb_id FROM mov_jb WHERE vendedor_id IN ({$vendIn}))");
                $pdo->exec("DELETE FROM mov_jb WHERE vendedor_id IN ({$vendIn})");
                $pdo->exec("DELETE FROM cad_vendedor WHERE vendedor_id IN ({$vendIn})");
            }
        });
    } finally {
        fx_limpar_extracao($pdo, $idExtracao);
        foreach ($extras as [$extracaoExtra]) {
            fx_limpar_extracao($pdo, $extracaoExtra);
        }
    }
});

test('GeralFinanceiroList: prêmio pago pela data do pagamento, na linha de quem pagou (legado)', function () {
    $pdo = fx_pdo();
    [$idExtracao, $sorteioId, $modalidadeId] = rpt_sorteio($pdo);
    try {
        eg_com_fixture(function (array $f) use ($pdo, $sorteioId, $modalidadeId) {
            try {
                // Usuários de app dos vendedores A e B (os do gerente servem: só precisam existir).
                foreach ([0, 1] as $i) {
                    $pdo->prepare('UPDATE cad_vendedor SET usuario_id = ? WHERE vendedor_id = ?')
                        ->execute([$f['usuarios'][$i], $f['vendedores'][$i]]);
                }
                $hoje  = date('Y-m-d');
                $ontem = date('Y-m-d', strtotime('-1 day'));
                $pago = fn(int $i, string $valor) => [
                    'sorteado_valor' => $valor, 'sorteado_pago' => 'S', 'sorteado_valor_pago' => $valor,
                    'pago_em' => "{$hoje} 12:00:00", 'pago_usuario_id' => $f['usuarios'][$i],
                ];
                // Todas as vendas são de A: 100 hoje (prêmio 50 pago por A); duas de ontem com prêmios
                // pagos hoje, 20 por A e 30 por B.
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$hoje} 09:00:00", '100.00', $pago(0, '50.00'));
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$ontem} 09:00:00", '7.00', $pago(0, '20.00'));
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$ontem} 09:00:00", '9.00', $pago(1, '30.00'));

                TSession::setValue('GeralFinanceiroList_filter', ['data_ini' => $hoje, 'data_fim' => $hoje, 'area_id' => $f['areas'][0]]);
                ob_start();
                try {
                    $page = new GeralFinanceiroList();
                    $page->onReload([]);
                    $grid = (fn() => $this->datagrid)->call($page);
                } finally {
                    ob_end_clean();
                    TSession::setValue('GeralFinanceiroList_filter', null);
                }

                $linhas = [];
                foreach ($grid->getItems() as $row) {
                    $linhas[$row->vendedor] = array_map(fn($k) => number_format((float) $row->{$k}, 2, '.', ''),
                        ['apurado' => 'apurado', 'comissao' => 'comissao', 'liquido' => 'liquido', 'pagos' => 'pagos',
                         'terceiros' => 'terceiros', 'total_pagos' => 'total_pagos', 'diferenca' => 'diferenca']);
                }
                $nomeA = $pdo->query('SELECT nome FROM cad_vendedor WHERE vendedor_id = ' . (int) $f['vendedores'][0])->fetchColumn();
                $nomeB = $pdo->query('SELECT nome FROM cad_vendedor WHERE vendedor_id = ' . (int) $f['vendedores'][1])->fetchColumn();

                assertSameValue(2, count($linhas), 'uma linha por pagador: ' . json_encode($linhas));
                assertSameValue(
                    ['apurado' => '100.00', 'comissao' => '10.00', 'liquido' => '90.00', 'pagos' => '70.00',
                     'terceiros' => '0.00', 'total_pagos' => '70.00', 'diferenca' => '20.00'],
                    $linhas[$nomeA] ?? null
                );
                assertSameValue(
                    ['apurado' => '0.00', 'comissao' => '0.00', 'liquido' => '0.00', 'pagos' => '0.00',
                     'terceiros' => '30.00', 'total_pagos' => '30.00', 'diferenca' => '-30.00'],
                    $linhas[$nomeB] ?? null
                );
            } finally {
                rpt_limpar_vendas($pdo, $f);
                $pdo->exec('UPDATE cad_vendedor SET usuario_id = NULL WHERE vendedor_id IN (' . implode(',', array_map('intval', $f['vendedores'])) . ')');
            }
        });
    } finally {
        fx_limpar_extracao($pdo, $idExtracao);
    }
});

test('relatórios: filtros de tipo (ConsultaVendas, GeralCaixaJb) e de vendedor (Vendas por Modalidade)', function () {
    $pdo = fx_pdo();
    [$idExtracao, $sorteioId, $modalidadeId] = rpt_sorteio($pdo);
    try {
        eg_com_fixture(function (array $f) use ($pdo, $idExtracao, $sorteioId, $modalidadeId) {
            try {
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, date('Y-m-d H:i:s'), '10.00');
                // Venda de 7,00 de outro vendedor na mesma área: o filtro de vendedor tem de separar.
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, date('Y-m-d H:i:s'), '7.00', [], $f['vendedores'][1]);
                $hoje = date('Y-m-d');
                $periodo = ['data_ini' => $hoje, 'data_fim' => $hoje, 'area_id' => $f['areas'][0]];

                foreach (['ConsultaVendasList' => $periodo + ['extracao_id' => $idExtracao], 'GeralCaixaJbList' => $periodo] as $cls => $filtro) {
                    assertContainsText('R$ 17,00', rpt_rodape($cls, $filtro + ['tipo' => 1]), "{$cls}: tipo JOGOS mostra as vendas");
                    assertTrue(strpos(rpt_rodape($cls, $filtro + ['tipo' => 2]), 'R$ ') === false, "{$cls}: tipo QUININHA esconde as vendas");
                }

                $cls = 'MovimentoVendasModalidadeList';
                assertContainsText('R$ 10,00', rpt_rodape($cls, $periodo + ['vendedor_id' => $f['vendedores'][0]]), 'só o vendedor A');
                assertContainsText('R$ 7,00', rpt_rodape($cls, $periodo + ['vendedor_id' => $f['vendedores'][1]]), 'só o vendedor B');
                assertContainsText('R$ 17,00', rpt_rodape($cls, $periodo), 'sem filtro de vendedor');
            } finally {
                rpt_limpar_vendas($pdo, $f);
            }
        });
    } finally {
        fx_limpar_extracao($pdo, $idExtracao);
    }
});

/** Linhas da GeralFinanceiroList (por nome do pagador) no período, com valores formatados. */
function rpt_financeiro(array $filtro): array
{
    TSession::setValue('GeralFinanceiroList_filter', $filtro);
    ob_start();
    try {
        $page = new GeralFinanceiroList();
        $page->onReload([]);
        $grid = (fn() => $this->datagrid)->call($page);
    } finally {
        ob_end_clean();
        TSession::setValue('GeralFinanceiroList_filter', null);
    }
    $linhas = [];
    foreach ($grid->getItems() as $row) {
        $linhas[$row->vendedor] = ['pagos' => number_format((float) $row->pagos, 2, '.', ''),
                                   'terceiros' => number_format((float) $row->terceiros, 2, '.', '')];
    }
    return $linhas;
}

test('CR-12: pagamento sem data, de outro dia, de terceiro e de bilhete cancelado aparecem uma vez e batem com o caixa', function () {
    $pdo = fx_pdo();
    [$idExtracao, $sorteioId, $modalidadeId] = rpt_sorteio($pdo);
    try {
        eg_com_fixture(function (array $f) use ($pdo, $sorteioId, $modalidadeId) {
            try {
                foreach ([0, 1] as $i) {
                    $pdo->prepare('UPDATE cad_vendedor SET usuario_id = ? WHERE vendedor_id = ?')
                        ->execute([$f['usuarios'][$i], $f['vendedores'][$i]]);
                }
                $hoje  = date('Y-m-d');
                $ontem = date('Y-m-d', strtotime('-1 day'));
                $pago = fn(?int $quem, string $valor, ?string $em) => [
                    'sorteado_valor' => $valor, 'sorteado_pago' => 'S', 'sorteado_valor_pago' => $valor,
                    'pago_em' => $em, 'pago_usuario_id' => $quem === null ? null : $f['usuarios'][$quem],
                ];
                // Todas as vendas são do vendedor A. Pagos hoje: 50 (A, hoje), 11 (sem data e sem pagador,
                // venda de hoje), 20 (B, venda de ontem), 7 (A, bilhete cancelado). 5 sem data, venda de ontem.
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$hoje} 09:00:00", '100.00', $pago(0, '50.00', "{$hoje} 12:00:00"));
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$hoje} 09:10:00", '10.00', $pago(null, '11.00', null));
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$ontem} 09:00:00", '9.00', $pago(1, '20.00', "{$hoje} 13:00:00"));
                rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$ontem} 09:10:00", '8.00', $pago(null, '5.00', null));
                $cancelado = rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$hoje} 09:20:00", '6.00', $pago(0, '7.00', "{$hoje} 14:00:00"));
                $pdo->exec("UPDATE mov_jb SET cancelado = 'S' WHERE jb_id = {$cancelado}");

                $nomeA = $pdo->query('SELECT nome FROM cad_vendedor WHERE vendedor_id = ' . (int) $f['vendedores'][0])->fetchColumn();
                $nomeB = $pdo->query('SELECT nome FROM cad_vendedor WHERE vendedor_id = ' . (int) $f['vendedores'][1])->fetchColumn();
                $area = $f['areas'][0];

                // Usuário repetido em dois vendedores (usuario_id não é único): o pagamento ainda conta uma vez.
                $pdo->prepare('UPDATE cad_vendedor SET usuario_id = ? WHERE vendedor_id = ?')->execute([$f['usuarios'][1], $f['vendedores'][0]]);
                $dup = rpt_financeiro(['data_ini' => $hoje, 'data_fim' => $hoje, 'area_id' => $area]);
                $soma = array_sum(array_map(fn ($l) => (float) $l['pagos'] + (float) $l['terceiros'], $dup));
                assertSameValue(88.0, $soma, 'sem duplicar com usuário repetido: ' . json_encode($dup));
                $pdo->prepare('UPDATE cad_vendedor SET usuario_id = ? WHERE vendedor_id = ?')->execute([$f['usuarios'][0], $f['vendedores'][0]]);

                $dia = rpt_financeiro(['data_ini' => $hoje, 'data_fim' => $hoje, 'area_id' => $area]);
                assertSameValue(['pagos' => '57.00', 'terceiros' => '0.00'], $dia[$nomeA] ?? null, 'A: 50 + 7 (cancelado) ' . json_encode($dia));
                assertSameValue(['pagos' => '0.00', 'terceiros' => '20.00'], $dia[$nomeB] ?? null, 'B pagou bilhete de A');
                assertSameValue(['pagos' => '0.00', 'terceiros' => '11.00'], $dia['BANCA'] ?? null, 'sem pagador: BANCA, pelo dia da venda');

                $ontemLinhas = rpt_financeiro(['data_ini' => $ontem, 'data_fim' => $ontem, 'area_id' => $area]);
                assertSameValue(['pagos' => '0.00', 'terceiros' => '5.00'], $ontemLinhas['BANCA'] ?? null, 'sem data cai no dia da venda');
                assertSameValue(['pagos' => '0.00', 'terceiros' => '0.00'], $ontemLinhas[$nomeA] ?? null, 'A só vendeu ontem: ' . json_encode($ontemLinhas));
                assertSameValue(2, count($ontemLinhas), 'o pagamento de B (hoje) não aparece ontem');

                $conn = $pdo;
                $vend = (object) ['vendedor_id' => $f['vendedores'][0], 'nome' => $nomeA, 'exibe_comissao' => 'S'];
                $vendB = (object) ['vendedor_id' => $f['vendedores'][1], 'nome' => $nomeB, 'exibe_comissao' => 'S'];
                assertSameValue(57.0, CaixaResumo::calcular($conn, $vend, $hoje, $hoje)['total_premios_pagos'], 'caixa = linha de A no painel');
                assertSameValue(20.0, CaixaResumo::calcular($conn, $vendB, $hoje, $hoje)['total_premios_pagos'], 'caixa = linha de B no painel');
                assertSameValue(0.0, CaixaResumo::calcular($conn, $vend, $ontem, $ontem)['total_premios_pagos'], 'o que a banca pagou não sai do caixa do vendedor');
                // Fixture: total_bilhete 0 e comissão 11 (trigger) nos ativos de hoje → saldo do dia = -11 - 57.
                $c = Coleta::saldos($conn, [$f['vendedores'][0] => $nomeA], $hoje);
                assertSameValue(-68.0, (float) $c[$f['vendedores'][0]]['saldo_dia'], 'coleta = caixa = painel ' . json_encode($c));
            } finally {
                rpt_limpar_vendas($pdo, $f);
                $pdo->exec('UPDATE cad_vendedor SET usuario_id = NULL WHERE vendedor_id IN (' . implode(',', array_map('intval', $f['vendedores'])) . ')');
            }
        });
    } finally {
        fx_limpar_extracao($pdo, $idExtracao);
    }
});
