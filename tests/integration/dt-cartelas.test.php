<?php

declare(strict_types=1);

/**
 * Edição da modalidade com cartela em aberto (B29, B30) e piso da faixa paga (B31).
 * Usa `bd_*` (bilhete-dezenas), `mf_*` (modalidade-form), `cc_*`/`ct_*` (corrida entre processos).
 * Plano: docs/exec-plans/completed/2026-12-22-dt-cartelas.md
 */

// Contra BD_CARTELA_13: quatro e três dezenas da cartela.
const DC_QUATRO = '01,05,09,13,02';
const DC_TRES   = '01,05,09,02,03';

/** Lança o resultado e devolve [sorteado, colocação, valor] do bilhete. */
function dc_apurar(PDO $pdo, int $sorteioId, int $jbId, string $numeros): array
{
    $pdo->prepare('UPDATE mov_sorteio SET numeros_sorteados = ? WHERE sorteio_id = ?')->execute([$numeros, $sorteioId]);
    $r = $pdo->query("SELECT sorteado, sorteado_colocacao, sorteado_valor FROM mov_jb_sorteio WHERE jb_id = {$jbId}")->fetch(PDO::FETCH_ASSOC);
    return [trim($r['sorteado']), trim((string) $r['sorteado_colocacao']), (float) $r['sorteado_valor']];
}

function dc_post(array $mod, array $campos): array
{
    return $campos + [
        'modalidade_id' => $mod['modalidade_id'], 'apresentacao' => $mod['apresentacao'], 'multiplicador' => '13',
        'qtd_dezenas_grade' => '80', 'limite_palpite' => '0,00', 'multiplicador_colocacao_01' => '4.000,00',
        'multiplicador_colocacao_02' => '120,00', 'multiplicador_colocacao_03' => '15,00', 'ativo' => 'S',
    ];
}

const DC_SEM_FAIXAS = ['multiplicador_colocacao_02' => '0,00', 'multiplicador_colocacao_03' => '0,00'];

/** Quininha 13 (4000/120/15, cartela 80), sorteio aberto e barreira na venda; $fn($pdo, $sorteioId, $mod, $param). */
function dc_cenario(callable $fn): void
{
    mf_com_quininha(fn (PDO $pdo, array $mod) => bd_com_parametros(['ativo_quininha' => 'S'], fn () => bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) use ($fn, $mod) {
        assertContainsText('salva com sucesso', mf_salvar_quininha($mod, []));
        $v = fx_vendedor($pdo) + ['terminal_id' => bm_terminal($pdo, fx_vendedor($pdo))];
        cc_criar_barreira($pdo);
        try {
            $fn($pdo, $sorteioId, $mod, cc_param_venda($v, $sorteioId, (int) $mod['modalidade_id'], cc_chave(), [BD_CARTELA_13]));
        } finally {
            cc_remover_barreira($pdo);
        }
    })));
}

/** Venda parada na gravação, edição pelo formulário esperando a trava da banca; solta e devolve [venda, edição]. */
function dc_venda_antes(PDO $pdo, array $venda, array $post): array
{
    $trava = fd_outra_conexao();
    $trava->exec('SELECT pg_advisory_lock(' . CC_BARREIRA_JB . ')');
    $filhos = [];
    try {
        $filhos[] = cc_iniciar($venda);
        cc_esperar($pdo, $filhos, 0, CC_BARREIRA_JB, 1, 1);
        $filhos[] = cc_iniciar(['__metodo' => 'editarQuininha', 'post' => $post]);
        cc_esperar($pdo, [$filhos[1]], 0, Modalidade::TRAVA_BANCA + 2, 1, 1);
        $trava->exec('SELECT pg_advisory_unlock_all()');
        return array_map('cc_colher', $filhos);
    } finally {
        array_map('cc_encerrar', $filhos);
        $trava->exec('SELECT pg_advisory_unlock_all()');
    }
}

test('B29: venda antes da edição que zera as faixas 2 e 3 continua premiada pelo valor gravado', function () {
    dc_cenario(function (PDO $pdo, int $sorteioId, array $mod, array $param) {
        [$venda, $edicao] = dc_venda_antes($pdo, $param, dc_post($mod, DC_SEM_FAIXAS));
        assertSameValue(true, $venda['ok'], json_encode($venda));
        assertContainsText('salva com sucesso', $edicao['saida'] ?? json_encode($edicao));
        assertSameValue('0.00', mf_campo($pdo, (int) $mod['modalidade_id'], 'multiplicador_colocacao_02'));

        assertSameValue(['S', '02', 120.0], dc_apurar($pdo, $sorteioId, $venda['jb_id'], DC_QUATRO));
        assertSameValue(['S', '03', 15.0], dc_apurar($pdo, $sorteioId, $venda['jb_id'], DC_TRES));
    });
});

test('B29: edição que zera as faixas antes da venda vale para ela, mesmo religadas depois', function () {
    dc_cenario(function (PDO $pdo, int $sorteioId, array $mod, array $param) {
        $id = (int) $mod['modalidade_id'];
        $banca = Modalidade::TRAVA_BANCA + 2;
        $venda = ct_com_trava(
            $pdo,
            "SELECT pg_advisory_xact_lock({$banca})",
            $param,
            fn (array $filho) => cc_esperar($pdo, [$filho], 0, $banca, 1, 1),
            fn (PDO $edicao) => $edicao->exec("UPDATE cad_modalidade SET multiplicador_colocacao_02 = 0, multiplicador_colocacao_03 = 0 WHERE modalidade_id = {$id}")
        );
        assertSameValue(true, $venda['ok'], json_encode($venda));

        // Religar não cria prêmio (nem ganhador de R$ 0,00) para quem comprou sem a faixa.
        assertContainsText('salva com sucesso', mf_salvar_quininha($mod, []));
        assertSameValue(['N', '', 0.0], dc_apurar($pdo, $sorteioId, $venda['jb_id'], DC_QUATRO));
        assertSameValue(['N', '', 0.0], dc_apurar($pdo, $sorteioId, $venda['jb_id'], DC_TRES));
    });
});

test('B30: com aposta em aberto a maior cartela não muda, para menos nem para mais; Qtd Números muda', function () {
    dc_cenario(function (PDO $pdo, int $sorteioId, array $mod, array $param) {
        $id = (int) $mod['modalidade_id'];
        $param['data']['jogos'][0]['palpites'] = array_map(fn (int $n) => sprintf('%02d', $n), range(1, 13));
        // Só esta modalidade sustenta 80; o bilhete só tem dezenas até 13, então a redução não deixa dezena de fora.
        mf_com_grades($pdo, 25, ['*' => 70, $id => 80], function () use ($pdo, $sorteioId, $mod, $param, $id) {
            assertContainsText('salva com sucesso', mf_salvar_quininha($mod, ['qtd_dezenas_grade' => '81']));
            assertContainsText('salva com sucesso', mf_salvar_quininha($mod, []));

            [$venda, $edicao] = dc_venda_antes($pdo, $param, dc_post($mod, ['qtd_dezenas_grade' => '75']));
            assertSameValue(true, $venda['ok'], json_encode($venda));
            assertContainsText('apostas em aberto', $edicao['saida'] ?? json_encode($edicao));
            assertContainsText('apostas em aberto', mf_salvar_quininha($mod, ['qtd_dezenas_grade' => '81']));
            assertContainsText('apostas em aberto', mf_salvar_quininha($mod, ['qtd_dezenas_grade' => '75', 'ativo' => 'N']));
            assertSameValue('80', mf_campo($pdo, $id, 'qtd_dezenas_grade'));

            assertContainsText('salva com sucesso', mf_salvar_quininha($mod, ['multiplicador' => '14']));
            assertSameValue(['S', '02', 120.0], dc_apurar($pdo, $sorteioId, $venda['jb_id'], '01,02,03,04,80'));
            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '' WHERE sorteio_id = {$sorteioId}");

            // Bilhete cancelado não segura a edição.
            $pdo->exec("UPDATE mov_jb SET cancelado = 'S' WHERE jb_id = {$venda['jb_id']}");
            assertContainsText('salva com sucesso', mf_salvar_quininha($mod, ['qtd_dezenas_grade' => '75']));
        });
    });
});

test('B30: cartela menor gravada antes vale para a venda que esperava', function () {
    dc_cenario(function (PDO $pdo, int $sorteioId, array $mod, array $param) {
        $banca = Modalidade::TRAVA_BANCA + 2;
        mf_com_grades($pdo, 25, ['*' => 70, (int) $mod['modalidade_id'] => 80], function () use ($pdo, $mod, $param, $banca) {
            $venda = ct_com_trava(
                $pdo,
                "SELECT pg_advisory_xact_lock({$banca})",
                $param,
                fn (array $filho) => cc_esperar($pdo, [$filho], 0, $banca, 1, 1),
                fn (PDO $edicao) => $edicao->exec("UPDATE cad_modalidade SET qtd_dezenas_grade = 75 WHERE modalidade_id = {$mod['modalidade_id']}")
            );
            assertSameValue(false, $venda['ok'], json_encode($venda));
            assertContainsText('Dezena 80 fora da cartela (01 a 75)', $venda['erro']);
        });
    });
});

test('B30: cadastro de JB não cria, edita nem exclui modalidade de cartela (envio forjado)', function () {
    $pdo = fx_pdo();
    $retrato = fn () => $pdo->query('SELECT md5(string_agg(m::text, chr(10) ORDER BY modalidade_id)) FROM cad_modalidade m')->fetchColumn();
    $antes = $retrato();
    foreach ([25, 27, 37] as $jogo) {
        $id = (int) $pdo->query("SELECT modalidade_id FROM cad_modalidade WHERE jogo_id = {$jogo} ORDER BY modalidade_id LIMIT 1")->fetchColumn();
        foreach (['', (string) $id] as $modalidade) {
            $saida = mf_salvar(['modalidade_id' => $modalidade, 'jogo_id' => (string) $jogo, 'apresentacao' => 'FORJADA', 'multiplicador' => '10,00', 'ativo' => 'S']);
            assertContainsText('não é do Jogo do Bicho', $saida);
        }
        foreach (['onDelete', 'Delete', 'onTurnOnOff', 'onOrderUp', 'onOrderDown'] as $acao) {
            $saida = eg_saida(fn () => (new ModalidadeList())->$acao(['modalidade_id' => $id, 'key' => $id]));
            assertContainsText('não é do Jogo do Bicho', $saida);
        }
        foreach (['deleteCollection' => ['selected' => json_encode([$id])], 'onInlineEdit' => ['key' => $id, 'field' => 'qtd_dezenas_grade', 'value' => 90]] as $acao => $param) {
            assertContainsText('não disponível', eg_saida(fn () => (new ModalidadeList())->$acao($param)));
        }
    }
    assertSameValue($antes, $retrato());
});

test('B31: venda abaixo do valor em que toda faixa ativa paga ao menos R$ 0,01 é recusada', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $id = (int) bd_modalidade($pdo, 25, 13)['modalidade_id'];
        $vender = fn (float $valor) => bd_registrar($sorteioId, $id, BD_CARTELA_13, $valor)['sorteios'][0];

        bd_com_faixas($pdo, $id, [4000, 120, 0.10], function () use ($pdo, $vender) {
            assertThrows(fn () => $vender(0.04), 'Valor mínimo desta cartela: R$ 0,05');
            foreach ([0.05, 0.06] as $valor) {
                assertSameValue('0.01', bd_linha_palpite($pdo, (int) $vender($valor)['jb_sorteio_id'])['premio_colocacao_03']);
            }
        });
        // Faixa inativa não conta.
        bd_com_faixas($pdo, $id, [4000, 120, 0], fn () => assertSameValue('0.00', bd_linha_palpite($pdo, (int) $vender(0.01)['jb_sorteio_id'])['premio_colocacao_03']));

        // `validar` (conferência antes da venda) recusa igual.
        bd_com_faixas($pdo, $id, [12, 0.36, 0], function () use ($pdo, $sorteioId, $id) {
            $v = fx_vendedor($pdo) + ['terminal_id' => bm_terminal($pdo, fx_vendedor($pdo))];
            $param = cc_param_venda($v, $sorteioId, $id, null, [BD_CARTELA_13]);
            $param['data']['jogos'][0]['valor_palpite'] = 0.01;
            $r = BilheteRestService::validar($param);
            assertSameValue(false, $r['valido']);
            assertContainsText('Valor mínimo desta cartela: R$ 0,02', $r['erros'][0]['mensagem']);
        });
    });
});

/** B32 sem amostra real: vendas sintéticas das três modalidades, conferidas no banco e no detalhe da Consulta de Vendas. */
test('B32: ordem, palpites_quantidade, colocações e acumulação nas três cartelas', function () {
    $dezenas = fn (int $n) => array_map(fn (int $d) => sprintf('%02d', $d), range($n, 1));
    $casos = [
        // jogo, banca, qtd, faixas, acertos => [colocação, valor de 1,00]
        [25, 2, 13, [4000, 120, 15], 5, [5 => ['01', 4000.0], 4 => ['02', 120.0], 3 => ['03', 15.0], 2 => null]],
        [null, 3, 14, [6000, 180, 30], 6, [6 => ['01', 6000.0], 5 => ['02', 180.0], 4 => ['03', 30.0], 3 => null]],
        [null, 4, 17, [5000, 0, 0], 15, [15 => ['01', 5000.0], 14 => null]],
    ];
    foreach ($casos as [$jogo, $banca, $qtd, $faixas, $sorteadas, $acertos]) {
        bd_com_sorteio($banca, function (PDO $pdo, int $sorteioId) use ($jogo, $banca, $qtd, $faixas, $sorteadas, $acertos, $dezenas) {
            $jogo ??= (int) $pdo->query("SELECT jogo_id FROM int_jogo WHERE filtro_banca = {$banca} LIMIT 1")->fetchColumn();
            $id = (int) bd_modalidade($pdo, $jogo, $qtd)['modalidade_id'];
            bd_com_faixas($pdo, $id, $faixas, function () use ($pdo, $sorteioId, $id, $qtd, $faixas, $sorteadas, $acertos, $dezenas, $banca) {
                $item = bd_registrar($sorteioId, $id, $dezenas($qtd), 1.00)['sorteios'][0];
                $linha = $pdo->query("SELECT jb_id, palpites_quantidade, colocao_inicial, colocao_final FROM mov_jb_sorteio WHERE jb_sorteio_id = {$item['jb_sorteio_id']}")->fetch(PDO::FETCH_ASSOC);
                assertSameValue([1, 1, $banca === 4 ? 1 : 3], [(int) $linha['palpites_quantidade'], (int) $linha['colocao_inicial'], (int) $linha['colocao_final']]);
                assertSameValue(implode(',', array_reverse($dezenas($qtd))), str_replace(' ', '', bd_linha_palpite($pdo, (int) $item['jb_sorteio_id'])['palpite']));

                $relatorio = eg_saida(fn () => (new ConsultaVendasList())->onView(['jb_sorteio_id' => $item['jb_sorteio_id']]));
                assertContainsText('<strong>Palpites (Qtde):</strong> 1<br>', $relatorio);
                assertContainsText($banca === 4 ? '1ºP ao 1ºP' : '1ºP ao 3ºP', $relatorio);
                assertContainsText(implode(' ', array_reverse($dezenas($qtd))), $relatorio);
                assertContainsText('<strong>Prev. Prêmio:</strong> ' . Dinheiro::de($faixas[0])->formatar(), $relatorio);

                foreach ($acertos as $n => $premio) {
                    // $n dezenas da cartela e o resto logo acima dela: só a faixa maior paga, sem acumular.
                    $numeros = array_merge(range(1, $n), $n < $sorteadas ? range($qtd + 1, $qtd + $sorteadas - $n) : []);
                    $r = dc_apurar($pdo, $sorteioId, (int) $linha['jb_id'], implode(',', array_map(fn (int $d) => sprintf('%02d', $d), $numeros)));
                    assertSameValue($premio ? ['S', ...$premio] : ['N', '', 0.0], $r, "banca {$banca}, {$n} acertos");
                }
            });
        });
    }
});
