<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

/** B34/B41/B13/B56/B66: política de caixa, prêmio pago e fechamento (decisões de 2026-12-26). */

/** Linhas do GeralCaixaJbList por vendedor (nome): valores em string com 2 casas. */
function df_caixa_jb(array $filtro): array
{
    TSession::setValue('GeralCaixaJbList_filter', $filtro);
    ob_start();
    try {
        $page = new GeralCaixaJbList();
        $page->onReload([]);
        $grid = (fn () => $this->datagrid)->call($page);
    } finally {
        $html = (string) ob_get_clean();
        TSession::setValue('GeralCaixaJbList_filter', null);
    }
    assertTrue(strpos($html, '__adianti_message') === false, 'a tela exibiu erro');
    $linhas = [];
    foreach ($grid->getItems() as $r) {
        $linhas[$r->vendedor] = array_map(fn ($c) => number_format((float) $r->{$c}, 2, '.', ''), ['apurado', 'premio', 'premio_pago', 'diferenca']);
    }
    return $linhas;
}

test('B34/B41: GeralCaixaJbList paga pela data do pagamento ou da venda, na linha de quem pagou, e concilia com os outros três', function () {
    $pdo = fx_pdo();
    [$idExtracao, $sorteioId, $modalidadeId] = rpt_sorteio($pdo);
    try {
        eg_com_fixture(function (array $f) use ($pdo, $sorteioId, $modalidadeId) {
            try {
                foreach ([0, 1] as $i) {
                    $pdo->prepare('UPDATE cad_vendedor SET usuario_id = ? WHERE vendedor_id = ?')->execute([$f['usuarios'][$i], $f['vendedores'][$i]]);
                }
                $nome = fn (int $i) => $pdo->query('SELECT nome FROM cad_vendedor WHERE vendedor_id = ' . (int) $f['vendedores'][$i])->fetchColumn();
                [$a, $b] = [$nome(0), $nome(1)];
                $hoje  = date('Y-m-d');
                $ontem = date('Y-m-d', strtotime('-1 day'));
                $pago = fn (?int $quem, string $valor, ?string $em) => [
                    'sorteado_valor' => $valor, 'sorteado_pago' => 'S', 'sorteado_valor_pago' => $valor,
                    'pago_em' => $em, 'pago_usuario_id' => $quem === null ? null : $f['usuarios'][$quem],
                ];
                // Vendas do vendedor A. Centavos para provar a soma exata.
                $venda = fn (string $dia, string $total, array $p) => rpt_venda($pdo, $f, 0, $sorteioId, $modalidadeId, "{$dia} 09:00:00", $total, $p);
                $venda($ontem, '10.10', $pago(0, '20.01', "{$hoje} 12:00:00"));    // A paga hoje venda de ontem
                $venda($ontem, '1.00', $pago(1, '30.02', "{$hoje} 12:00:00"));     // B paga hoje bilhete de A
                $venda($hoje, '100.00', $pago(null, '4.03', null));                // sem data nem pagador
                $cancelado = $venda($hoje, '6.00', $pago(0, '7.04', "{$hoje} 14:00:00"));
                $pdo->exec("UPDATE mov_jb SET cancelado = 'S' WHERE jb_id = {$cancelado}");

                $filtro = fn (string $dia, string $por) => ['data_ini' => $dia, 'data_fim' => $dia, 'area_id' => $f['areas'][0], 'buscar_por' => $por];

                $porPagamento = [
                    $a      => ['100.00', '4.03', '27.05', '-23.02'],
                    $b      => ['0.00', '0.00', '30.02', '-30.02'],
                    'BANCA' => ['0.00', '0.00', '4.03', '-4.03'],
                ];
                $r = df_caixa_jb($filtro($hoje, 'pagamento'));
                foreach ($porPagamento as $quem => $esperado) assertSameValue($esperado, $r[$quem] ?? null, "{$quem}: " . json_encode($r));
                assertSameValue(3, count($r));
                // Sem o campo (filtro gravado na sessão antes dele existir) vale a data do pagamento.
                assertSameValue($r, df_caixa_jb(array_diff_key($filtro($hoje, ''), ['buscar_por' => 0])));

                $r = df_caixa_jb($filtro($ontem, 'pagamento'));
                assertSameValue([$a => ['11.10', '50.03', '0.00', '50.03']], $r, 'nada foi pago ontem');

                // Data da venda: segue os prêmios dos bilhetes vendidos no período, pagos em qualquer dia.
                $r = df_caixa_jb($filtro($ontem, 'venda'));
                assertSameValue(['11.10', '50.03', '20.01', '30.02'], $r[$a] ?? null);
                assertSameValue(['0.00', '0.00', '30.02', '-30.02'], $r[$b] ?? null);
                $r = df_caixa_jb($filtro($hoje, 'venda'));
                assertSameValue(['100.00', '4.03', '7.04', '-3.01'], $r[$a] ?? null);
                assertSameValue(2, count($r));

                // Os quatro cálculos, por dia e pagador.
                $financeiro = rpt_financeiro(['data_ini' => $hoje, 'data_fim' => $hoje, 'area_id' => $f['areas'][0]]);
                foreach ([0 => $a, 1 => $b, 2 => 'BANCA'] as $i => $quem) {
                    $esperado = $porPagamento[$quem][2];
                    assertSameValue($esperado, bcadd($financeiro[$quem]['pagos'], $financeiro[$quem]['terceiros'], 2), "financeiro {$quem}");
                    if ($i === 2) continue;
                    $v = (object) ['vendedor_id' => $f['vendedores'][$i], 'nome' => $quem, 'exibe_comissao' => 'S'];
                    assertSameValue((float) $esperado, CaixaResumo::calcular($pdo, $v, $hoje, $hoje)['total_premios_pagos'], "caixa {$quem}");
                }
                // B não vendeu: o saldo da coleta é só o prêmio que pagou.
                $c = Coleta::saldos($pdo, [$f['vendedores'][1] => $b], $hoje);
                assertSameValue(-30.02, $c[$f['vendedores'][1]]['saldo_dia']);
                assertSameValue(-30.02, $c[$f['vendedores'][1]]['saldo_atual']);
            } finally {
                rpt_limpar_vendas($pdo, $f);
                $pdo->exec('UPDATE cad_vendedor SET usuario_id = NULL WHERE vendedor_id IN (' . implode(',', array_map('intval', $f['vendedores'])) . ')');
            }
        });
    } finally {
        fx_limpar_extracao($pdo, $idExtracao);
    }
});

test('B34: depois de buscar, a tela continua mostrando o "Prêmio pago por" escolhido', function () {
    eg_com_fixture(function (array $f) {
        eg_como($f['admin'], function () {
            $antes = $_POST;
            $_POST = ['data_ini' => date('d/m/Y'), 'data_fim' => date('d/m/Y'), 'tipo' => '0', 'area_id' => '', 'buscar_por' => 'venda'];
            try {
                $page = new GeralCaixaJbList();
                eg_saida(fn () => $page->onSearch($_POST));
                assertSameValue('venda', (fn () => $this->form->getField('buscar_por')->getValue())->call($page));
            } finally {
                $_POST = $antes;
                TSession::setValue('GeralCaixaJbList_filter', null);
                TSession::setValue('GeralCaixaJbList_filter_data', null);
            }
        });
    });
});

test('B41: prêmio pago pela banca no painel não sai do caixa do vendedor', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        eg_com_fixture(function (array $f) use ($pdo, $sorteioId) {
            $b = pp_vender2($pdo, $sorteioId);
            pp_premiar($pdo, pp_ids($b)[0], 50.00);
            $antes = cx_resumo()['total_premios_pagos'];
            $vid = fx_vendedor($pdo)['vendedor_id'];
            pp_tx($pdo, fn () => PagamentoPremio::pagar($pdo, $b['jb_id'], $vid, $f['admin'], bi_chave(), pp_agora(), false, pp_versao($pdo, $b)));
            try {
                assertSameValue(1, pp_pagos($pdo, $b));
                assertSameValue($antes, cx_resumo()['total_premios_pagos']);
            } finally {
                $pdo->exec("UPDATE mov_jb_sorteio SET pago_usuario_id = NULL WHERE jb_id = {$b['jb_id']}");
            }
        });
    });
});

test('B41: pagamento no caixa de outro vendedor respeita o dia fechado de quem paga', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        eg_com_fixture(function (array $f) use ($pdo, $sorteioId) {
            $b = pp_vender2($pdo, $sorteioId);
            pp_premiar($pdo, pp_ids($b)[0], 50.00);
            $vid = fx_vendedor($pdo)['vendedor_id'];
            $pagador = (int) $f['vendedores'][0];
            $pdo->prepare('UPDATE cad_vendedor SET usuario_id = ? WHERE vendedor_id = ?')->execute([$f['usuarios'][0], $pagador]);
            FechamentoDia::inserir($pdo, $pagador, fx_hoje(), pp_agora());
            try {
                assertThrows(
                    fn () => pp_tx($pdo, fn () => PagamentoPremio::pagar($pdo, $b['jb_id'], $vid, $f['usuarios'][0], bi_chave(), pp_agora(), false, pp_versao($pdo, $b))),
                    PagamentoPremio::DIA_FECHADO
                );
                assertSameValue(0, pp_pagos($pdo, $b));
            } finally {
                $pdo->exec("DELETE FROM mov_fechamento_dia WHERE vendedor_id = {$pagador}");
                $pdo->exec("UPDATE cad_vendedor SET usuario_id = NULL WHERE vendedor_id = {$pagador}");
            }
        });
    });
});

test('B56: sorteio aberto não paga; com sorteios misturados paga só o encerrado', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$i1, $i2] = pp_ids($b);
        pp_premiar($pdo, $i1, 50.00);
        pp_premiar($pdo, $i2, 30.00);
        $pdo->exec("UPDATE mov_sorteio SET situacao = 'A' WHERE sorteio_id = {$sorteioId}");
        $auth = fd_auth();

        $s = PremioRestService::situacao(['_auth' => $auth, 'bilhete_id' => $b['jb_id']]);
        assertSameValue(false, $s['pode_pagar']);
        assertSameValue(PagamentoPremio::AGUARDA_ENCERRAMENTO, $s['motivo']);
        assertSameValue(0.0, $s['total_a_pagar']);
        assertSameValue(null, $s['versao_pagamento']);
        assertSameValue([true, true], array_column($s['itens'], 'aguarda_encerramento'));
        assertThrows(
            fn () => PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => bi_chave(), 'versao_pagamento' => 'x']),
            PagamentoPremio::AGUARDA_ENCERRAMENTO
        );
        assertSameValue(0, pp_pagos($pdo, $b));

        // Um item num segundo sorteio, ainda aberto: só o do encerrado entra no total e no pagamento.
        $pdo->exec("UPDATE mov_sorteio SET situacao = 'F' WHERE sorteio_id = {$sorteioId}");
        $outro = br_outro_sorteio($pdo, $sorteioId);
        $pdo->exec("UPDATE mov_jb_sorteio SET sorteio_id = {$outro} WHERE jb_sorteio_id = {$i2}");
        $pdo->exec("UPDATE mov_jb_sorteio SET sorteado = 'S', sorteado_valor = 30 WHERE jb_sorteio_id = {$i2}");
        $s = PremioRestService::situacao(['_auth' => $auth, 'bilhete_id' => $b['jb_id']]);
        assertSameValue(50.0, $s['total_a_pagar'], json_encode($s));
        // Painel: a linha do sorteio aberto não oferece pagar o outro item; a do encerrado avisa que é parcial.
        eg_com_fixture(function (array $f) use ($i1, $i2) {
            $clicar = fn (int $id) => eg_como($f['admin'], fn () => eg_saida(fn () => (new PremiacaoList())->onPagar(['jb_sorteio_id' => $id])));
            $aberto = $clicar($i2);
            assertContainsText(PagamentoPremio::AGUARDA_ENCERRAMENTO, $aberto);
            assertTrue(strpos($aberto, 'onConfirmPagar') === false);
            assertContainsText('de sorteio ainda aberto', $clicar($i1));
        });
        $r = PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => bi_chave(), 'versao_pagamento' => $s['versao_pagamento']]);
        assertSameValue([$i1], array_column($r['itens'], 'jb_sorteio_id'));
        assertSameValue(PagamentoPremio::AGUARDA_ENCERRAMENTO, PremioRestService::situacao(['_auth' => $auth, 'bilhete_id' => $b['jb_id']])['motivo']);
    });
});

test('B56: instantâneo premiado paga sem encerramento', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $m) {
        $jb = dti_bilhete($pdo, $m, true);
        $pdo->exec("UPDATE mov_sorteio SET situacao = 'A' WHERE sorteio_id IN (SELECT sorteio_id FROM mov_jb_sorteio WHERE jb_id = {$jb})");
        $s = PagamentoPremio::situacao($pdo, $jb, fx_vendedor($pdo)['vendedor_id'], fx_hoje());
        assertSameValue(null, $s['motivo']);
        assertSameValue(true, $s['pode_pagar']);
    });
});

test('B13: reabrir o dia é de Master e Administrador, com motivo, e guarda o resumo anterior no log', function () {
    fd_com_dia_limpo(function () {
        eg_com_fixture(function (array $f) {
            $pdo = fx_pdo();
            $vid = (int) fx_vendedor($pdo)['vendedor_id'];
            $em = fn () => (string) (FechamentoDia::buscar($pdo, $vid, fx_hoje())['fechado_em'] ?? '');
            $reabrir = fn (int $uid, string $motivo) => eg_como($uid, fn () => FechamentoReabertura::reabrir($vid, $motivo, $em()));
            $logs = fn () => (int) $pdo->query("SELECT COUNT(*) FROM system_change_log WHERE tablename = 'mov_fechamento_dia' AND pkvalue = '{$vid}'")->fetchColumn();
            $n = $logs();

            foreach (['admin', 'master'] as $k => $perfil) {
                $fechado = FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
                assertSameValue(false, $fechado['ja_fechado']);
                assertThrows(fn () => $reabrir($f['usuarios'][0], 'fechou sem querer'), FechamentoReabertura::SEM_PERMISSAO);
                assertThrows(fn () => $reabrir($f[$perfil], '  '), 'Informe o motivo');
                assertSameValue(true, FechamentoDia::diaFechado($pdo, $vid));
                assertSameValue($n + $k, $logs(), 'recusa não grava log');

                $reabrir($f[$perfil], 'fechou sem querer');
                assertSameValue(false, FechamentoDiaRestService::situacao(['_auth' => fd_auth()])['fechado']);
                assertSameValue($n + $k + 1, $logs());
                $log = $pdo->query("SELECT oldvalue, newvalue, columnname FROM system_change_log WHERE tablename = 'mov_fechamento_dia' ORDER BY id DESC LIMIT 1")->fetch();
                $anterior = json_decode($log['oldvalue'], true);
                assertSameValue($fechado['fechado_em'], $anterior['fechado_em']);
                assertSameValue($fechado['resumo']['saldo_liquido'], (float) $anterior['resumo']['saldo_liquido']);
                assertContainsText('fechou sem querer', $log['newvalue']);
                assertThrows(fn () => $reabrir($f[$perfil], 'de novo'), 'não está fechado');
                assertSameValue($n + $k + 1, $logs(), 'repetir não grava log');
            }
            $pdo->exec("DELETE FROM system_change_log WHERE tablename = 'mov_fechamento_dia' AND pkvalue = '{$vid}'");
        });
    });
});

test('B13: dia anterior fechado não reabre e a venda volta a passar depois da reabertura', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        fd_com_dia_limpo(function () use ($pdo, $sorteioId) {
            eg_com_fixture(function (array $f) use ($pdo, $sorteioId) {
                $vid = (int) fx_vendedor($pdo)['vendedor_id'];
                $ontem = fx_hoje(-1);
                $novo = FechamentoDia::inserir($pdo, $vid, $ontem, "{$ontem} 20:00:00");
                try {
                    assertThrows(fn () => eg_como($f['admin'], fn () => FechamentoReabertura::reabrir($vid, 'teste', "{$ontem} 20:00:00")), 'não está fechado');
                    assertSameValue(true, FechamentoDia::diaFechado($pdo, $vid, $ontem));
                    FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
                    assertThrows(fn () => pp_vender2($pdo, $sorteioId), 'Dia fechado');
                    // Confirmação de outro fechamento (diálogo antigo, ou de ontem): não reabre o de agora.
                    assertThrows(fn () => eg_como($f['admin'], fn () => FechamentoReabertura::reabrir($vid, 'teste', "{$ontem} 20:00:00")), 'O fechamento mudou');
                    assertSameValue(true, FechamentoDia::diaFechado($pdo, $vid));
                    $em = FechamentoDia::buscar($pdo, $vid, fx_hoje())['fechado_em'];
                    eg_como($f['admin'], fn () => FechamentoReabertura::reabrir($vid, 'teste', $em));
                    assertTrue(pp_vender2($pdo, $sorteioId)['jb_id'] > 0);
                    assertSameValue(true, FechamentoDia::diaFechado($pdo, $vid, $ontem), 'ontem segue fechado');
                } finally {
                    if ($novo) $pdo->exec("DELETE FROM mov_fechamento_dia WHERE vendedor_id = {$vid} AND data_referencia = '{$ontem}'");
                    $pdo->exec("DELETE FROM system_change_log WHERE tablename = 'mov_fechamento_dia' AND pkvalue = '{$vid}'");
                }
            });
        });
    });
});

test('B13: falha ao gravar o log mantém o dia fechado', function () {
    fd_com_dia_limpo(function () {
        eg_com_fixture(function (array $f) {
            $pdo = fx_pdo();
            $vid = (int) fx_vendedor($pdo)['vendedor_id'];
            FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
            $pdo->exec("ALTER TABLE system_change_log ADD CONSTRAINT df_falha CHECK (tablename <> 'mov_fechamento_dia') NOT VALID");
            try {
                $em = FechamentoDia::buscar($pdo, $vid, fx_hoje())['fechado_em'];
                assertThrows(fn () => eg_como($f['admin'], fn () => FechamentoReabertura::reabrir($vid, 'teste', $em)), 'df_falha');
                assertSameValue(true, FechamentoDia::diaFechado($pdo, $vid));
            } finally {
                $pdo->exec('ALTER TABLE system_change_log DROP CONSTRAINT df_falha');
            }
        });
    });
});

test('B13: VendedorList mostra "Reabrir dia" só com o dia fechado e só para Master e Administrador', function () {
    fd_com_dia_limpo(function () {
        eg_com_fixture(function (array $f) {
            $pdo = fx_pdo();
            $vid = (int) fx_vendedor($pdo)['vendedor_id'];
            $lista = fn (int $uid) => eg_como($uid, function () {
                TSession::setValue('VendedorList_limit', 1000);
                try {
                    return eg_saida(function () {
                        $p = new VendedorList();
                        $p->onReload([]);
                        $p->show();
                    });
                } finally {
                    TSession::setValue('VendedorList_limit', null);
                }
            });
            assertTrue(strpos($lista($f['admin']), 'onReabrirDia') === false, 'dia aberto: sem botão');
            FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
            assertContainsText('onReabrirDia', $lista($f['admin']));
            assertTrue(strpos($lista($f['usuarios'][0]), 'onReabrirDia') === false, 'gerente não vê');

            $abrir = fn (int $uid) => eg_como($uid, fn () => eg_saida(fn () => VendedorList::onReabrirDia(['vendedor_id' => $vid])));
            $dialogo = $abrir($f['admin']);
            assertContainsText('onConfirmReabrirDia', $dialogo);
            assertContainsText(FechamentoDia::buscar($pdo, $vid, fx_hoje())['fechado_em'], $dialogo, 'leva o fechamento que o operador viu');
            assertContainsText('Só Master e Administrador', $abrir($f['usuarios'][0]));
        });
    });
});

test('B66: reenvio mantém valor e data pagos; nomes seguem o cadastro atual', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $chave = bi_chave();
        $original = pp_pagar($pdo, $b, $chave);
        $vid = (int) fx_vendedor($pdo)['vendedor_id'];
        $nome = (string) $pdo->query("SELECT nome FROM cad_vendedor WHERE vendedor_id = {$vid}")->fetchColumn();
        try {
            $pdo->exec("UPDATE cad_vendedor SET nome = 'DF RENOMEADO' WHERE vendedor_id = {$vid}");
            $pdo->exec("UPDATE cad_extracao SET descricao = 'DF EXT', descricao_mobile = 'DF EXT'
                        WHERE extracao_id = (SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteioId})");
            $re = pp_pagar($pdo, $b, $chave);
        } finally {
            $pdo->prepare('UPDATE cad_vendedor SET nome = ? WHERE vendedor_id = ?')->execute([$nome, $vid]);
        }
        assertSameValue(['DF RENOMEADO', 'DF EXT', true], [$re['vendedor_nome'], $re['itens'][0]['extracao_descricao'], $re['reenvio']]);
        foreach (['jb_id', 'bilhete_numero', 'string_autorizacao', 'total_pago', 'pago_em'] as $c) assertSameValue($original[$c], $re[$c], $c);
        assertSameValue($original['itens'][0]['sorteado_valor'], $re['itens'][0]['sorteado_valor']);
    });
});
