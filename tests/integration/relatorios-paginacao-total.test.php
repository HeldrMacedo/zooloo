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
