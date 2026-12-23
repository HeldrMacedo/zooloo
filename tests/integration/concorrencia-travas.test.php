<?php

declare(strict_types=1);

/**
 * Ordem das travas entre venda, resultado, pagamento e cadastro (B70, B67, B71), com processos e
 * conexões reais. Usa o harness de bilhete-idempotencia.test.php (`cc_*`, `bi_*`).
 * Plano: docs/exec-plans/completed/2026-12-22-dt-concorrencia.md
 */

/** Espera um filho ficar bloqueado numa trava de linha; falha se ele termina sem esperar. */
function ct_esperar_linha(PDO $pdo, array $filho, float $prazo = 30.0): void
{
    $limite = microtime(true) + $prazo;
    $sql = "SELECT COUNT(*) FROM pg_stat_activity
             WHERE datname = current_database() AND wait_event_type = 'Lock' AND wait_event IN ('transactionid', 'tuple')";
    while ((int) $pdo->query($sql)->fetchColumn() < 1) {
        if (!proc_get_status($filho['proc'])['running']) {
            throw new RuntimeException('o filho terminou sem esperar a trava de linha: ' . json_encode(cc_colher($filho)));
        }
        if (microtime(true) > $limite) {
            throw new RuntimeException("nenhuma sessão bloqueada em linha em {$prazo}s");
        }
        usleep(50_000);
    }
}

/**
 * Abre uma transação em outra conexão, trava com $sql, dispara o filho, espera por $esperar, roda
 * $durante e confirma. Devolve a resposta do filho.
 */
function ct_com_trava(PDO $pdo, string $sql, array $param, callable $esperar, ?callable $durante = null): array
{
    $trava = fd_outra_conexao();
    $trava->beginTransaction();
    $filho = null;
    try {
        $trava->exec($sql);
        $filho = cc_iniciar($param);
        $esperar($filho);
        if ($durante) {
            $durante($trava);
        }
        $trava->commit();
        return cc_colher($filho);
    } finally {
        if ($filho) {
            cc_encerrar($filho);
        }
        if ($trava->inTransaction()) {
            $trava->rollBack();
        }
    }
}

/** Uma linha está livre para `FOR NO KEY UPDATE` (a trava do resultado e do UPDATE de cadastro)? */
function ct_livre(string $tabela, string $pk, int $id): bool
{
    $conn = fd_outra_conexao();
    $conn->beginTransaction();
    try {
        $conn->exec("SELECT 1 FROM {$tabela} WHERE {$pk} = {$id} FOR NO KEY UPDATE NOWAIT");
        return true;
    } catch (PDOException $e) {
        assertSameValue('55P03', $e->getCode(), $e->getMessage());
        return false;
    } finally {
        $conn->rollBack();
    }
}

/** Os dois primeiros sorteios abertos da extração do sorteio, em ordem de id. */
function ct_dois_sorteios(PDO $pdo, int $sorteioId): array
{
    $ids = $pdo->query(
        "SELECT sorteio_id FROM mov_sorteio WHERE situacao = 'A'
            AND extracao_id = (SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteioId})
          ORDER BY sorteio_id LIMIT 2"
    )->fetchAll(PDO::FETCH_COLUMN);
    assertSameValue(2, count($ids));
    return array_map('intval', $ids);
}

const CT_NUMEROS = '1234,2222,3333,4444,5555';

// ─── B70: venda × resultado ──────────────────────────────────────────────────────────────────────

test('B70: resultado espera a venda em gravação e apura o item dela', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1) {
        $chave = cc_chave();
        $trava = fd_outra_conexao();
        $trava->exec('SELECT pg_advisory_lock(' . CC_BARREIRA_JB . ')');
        $filhos = [];
        try {
            $filhos[] = cc_iniciar(cc_param_venda($v1, $sorteioId, fd_modalidade_mb($pdo), $chave, [['1234']]));
            cc_esperar($pdo, $filhos, 0, CC_BARREIRA_JB, 1, 1);
            $filhos[] = cc_iniciar(['__metodo' => 'encerrar', 'sorteio_id' => $sorteioId, 'numeros' => CT_NUMEROS]);
            ct_esperar_linha($pdo, $filhos[1]);
            $trava->exec('SELECT pg_advisory_unlock_all()');
            [$venda, $resultado] = array_map('cc_colher', $filhos);
        } finally {
            array_map('cc_encerrar', $filhos);
            $trava->exec('SELECT pg_advisory_unlock_all()');
            $pdo->exec("DELETE FROM system_change_log WHERE operation = 'Resultado' AND pkvalue = '{$sorteioId}'");
        }
        assertSameValue([true, true], [$venda['ok'], $resultado['ok']], json_encode([$venda, $resultado]));
        $item = $pdo->query("SELECT sorteado, sorteado_valor > 0 AS premiado FROM mov_jb_sorteio WHERE jb_id = {$venda['jb_id']}")->fetch();
        assertSameValue(['S', true], [$item['sorteado'], (bool) $item['premiado']], 'a venda anterior participa da apuração');
        assertSameValue('F', $pdo->query("SELECT situacao FROM mov_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn());
    });
});

test('B70: venda que espera o encerramento ou o lançamento é recusada sem item órfão', function () {
    foreach (["situacao = 'F', numeros_sorteados = '" . CT_NUMEROS . "'", "numeros_sorteados = '" . CT_NUMEROS . "'"] as $campos) {
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) use ($campos) {
            $v = fx_vendedor($pdo) + ['terminal_id' => bm_terminal($pdo, fx_vendedor($pdo))];
            $chave = bi_chave();
            $r = ct_com_trava(
                $pdo,
                "UPDATE mov_sorteio SET {$campos} WHERE sorteio_id = {$sorteioId}",
                cc_param_venda($v, $sorteioId, fd_modalidade_mb($pdo), $chave),
                fn (array $filho) => ct_esperar_linha($pdo, $filho)
            );
            assertSameValue(false, $r['ok'], json_encode($r));
            assertContainsText("Sorteio {$sorteioId} não disponível", $r['erro']);
            assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
            assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM mov_jb_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn());
        });
    }
});

test('B70: venda trava os sorteios em ordem de sorteio_id, mesmo com os jogos invertidos', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        [$menor, $maior] = ct_dois_sorteios($pdo, $sorteioId);
        $v = fx_vendedor($pdo) + ['terminal_id' => bm_terminal($pdo, fx_vendedor($pdo))];
        $param = cc_param_venda($v, $maior, fd_modalidade_mb($pdo), bi_chave());
        $param['data']['jogos'][1]['sorteio_id'] = $menor;

        $r = ct_com_trava(
            $pdo,
            "SELECT 1 FROM mov_sorteio WHERE sorteio_id = {$menor} FOR NO KEY UPDATE",
            $param,
            fn (array $filho) => ct_esperar_linha($pdo, $filho),
            fn () => assertTrue(ct_livre('mov_sorteio', 'sorteio_id', $maior), 'parada no menor, a venda ainda não travou o maior')
        );
        assertSameValue(true, $r['ok'], json_encode($r));
        assertSameValue(2, count($r['resposta']['sorteios']));
    });
});

test('B70: edição da extração trava os sorteios na mesma ordem da venda', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        [$menor, $maior] = ct_dois_sorteios($pdo, $sorteioId);
        // Move a linha do menor para o fim da tabela: o UPDATE da trigger acha o maior antes.
        $pdo->exec("UPDATE mov_sorteio SET situacao = situacao WHERE sorteio_id = {$menor}");
        $extracao = (int) $pdo->query("SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$menor}")->fetchColumn();
        $r = ct_com_trava(
            $pdo,
            "SELECT 1 FROM mov_sorteio WHERE sorteio_id = {$menor} FOR SHARE",
            ['__metodo' => 'extracao', 'extracao_id' => $extracao, 'hora_limite' => '23:59:58'],
            fn (array $filho) => ct_esperar_linha($pdo, $filho),
            fn () => assertTrue(ct_livre('mov_sorteio', 'sorteio_id', $maior), 'parada no menor, a edição ainda não travou o maior')
        );
        assertSameValue(true, $r['ok'], json_encode($r));
        assertSameValue('23:59:58', $pdo->query("SELECT hora_sorteio::text FROM mov_sorteio WHERE sorteio_id = {$maior}")->fetchColumn());
    });
});

test('B70: venda que espera até passar da hora limite é recusada', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $v = fx_vendedor($pdo) + ['terminal_id' => bm_terminal($pdo, fx_vendedor($pdo))];
        $chave = bi_chave();
        // Limite daqui a 6 s: a venda começa antes dele e só sai da espera depois.
        $limite = new DateTimeImmutable('+6 seconds', new DateTimeZone('America/Sao_Paulo'));
        $pdo->exec("UPDATE cad_extracao SET hora_limite = '{$limite->format('H:i:s')}'
                     WHERE extracao_id = (SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteioId})");
        $pdo->exec("UPDATE mov_sorteio SET data_sorteio = '{$limite->format('Y-m-d')}' WHERE sorteio_id = {$sorteioId}");
        $r = ct_com_trava(
            $pdo,
            "SELECT 1 FROM mov_sorteio WHERE sorteio_id = {$sorteioId} FOR NO KEY UPDATE",
            cc_param_venda($v, $sorteioId, fd_modalidade_mb($pdo), $chave),
            fn (array $filho) => ct_esperar_linha($pdo, $filho),
            function () use ($limite) {
                assertTrue(time() < $limite->getTimestamp(), 'a venda precisa começar antes do limite');
                time_sleep_until($limite->getTimestamp() + 1);
            }
        );
        assertSameValue(false, $r['ok'], json_encode($r));
        assertContainsText("Sorteio {$sorteioId} não disponível", $r['erro']);
        assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
    });
});

test('B70: primeiro lançamento trava os itens na mesma ordem do pagamento', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        [$menor, $maior] = pp_ids(pp_vender2($pdo, $sorteioId));
        // Ida e volta numa coluna indexada: a linha e a entrada do índice do menor vão para o fim, e o
        // UPDATE da trigger acha o maior antes.
        $outro = array_values(array_diff(ct_dois_sorteios($pdo, $sorteioId), [$sorteioId]))[0];
        foreach ([$outro, $sorteioId] as $sid) {
            $pdo->exec("UPDATE mov_jb_sorteio SET sorteio_id = {$sid} WHERE jb_sorteio_id = {$menor}");
        }
        try {
            $r = ct_com_trava(
                $pdo,
                "SELECT 1 FROM mov_jb_sorteio WHERE jb_sorteio_id = {$menor} FOR UPDATE",
                ['__metodo' => 'encerrar', 'sorteio_id' => $sorteioId, 'numeros' => CT_NUMEROS],
                fn (array $filho) => ct_esperar_linha($pdo, $filho),
                fn () => assertTrue(ct_livre('mov_jb_sorteio', 'jb_sorteio_id', $maior), 'parado no menor, o lançamento ainda não travou o maior')
            );
            assertSameValue(true, $r['ok'], json_encode($r));
            assertSameValue('SN', $pdo->query("SELECT string_agg(sorteado, '' ORDER BY jb_sorteio_id) FROM mov_jb_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn());
        } finally {
            $pdo->exec("DELETE FROM system_change_log WHERE operation = 'Resultado' AND pkvalue = '{$sorteioId}'");
        }
    });
});

// ─── B67: pagamento × revogação da permissão ─────────────────────────────────────────────────────

/** `PremioRestService::pagar` num filho, parado na linha do bilhete enquanto a permissão é revogada. */
function ct_pagar_revogando(PDO $pdo, array $bilhete, string $chave, ?string $versao, string $revogar): array
{
    $v = fx_vendedor($pdo);
    return ct_com_trava(
        $pdo,
        "SELECT 1 FROM mov_jb WHERE jb_id = {$bilhete['jb_id']} FOR UPDATE",
        ['__metodo' => 'pagar', '_auth' => ['id' => $v['usuario_id']], 'bilhete_id' => $bilhete['jb_id'],
         'chave_idempotencia' => $chave, 'versao_pagamento' => $versao],
        fn (array $filho) => ct_esperar_linha($pdo, $filho),
        // lock_timeout: se o pagamento travasse o cadastro antes do bilhete, falha em vez de pendurar a suíte.
        fn () => fd_outra_conexao()->exec("SET lock_timeout = '5s'; UPDATE cad_vendedor SET {$revogar} WHERE vendedor_id = {$v['vendedor_id']}")
    );
}

test('B67: permissão revogada (ou vendedor desativado) durante a espera recusa pagamento novo', function () {
    foreach (["pode_pagar = 'N'", "ativo = 'N'"] as $revogar) {
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) use ($revogar) {
            pv_com_flags(['pode_pagar' => 'S', 'ativo' => 'S'], function () use ($pdo, $sorteioId, $revogar) {
                $b = pp_vender2($pdo, $sorteioId);
                pp_premiar($pdo, pp_ids($b)[0], 50.00);
                $r = ct_pagar_revogando($pdo, $b, bi_chave(), pp_versao($pdo, $b), $revogar);
                assertSameValue(false, $r['ok'], json_encode($r));
                assertContainsText(PagamentoPremio::SEM_PERMISSAO, $r['erro']);
                assertSameValue(0, pp_pagos($pdo, $b), 'nada pago');
                assertSameValue(0, (int) $pdo->query(
                    "SELECT COUNT(*) FROM mov_jb_sorteio WHERE jb_id = {$b['jb_id']} AND (pago_em IS NOT NULL OR sorteado_valor_pago > 0)"
                )->fetchColumn(), 'caixa sem movimento');
            });
        });
    }
});

test('B67: reenvio com a permissão revogada durante a espera devolve o pagamento original', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        pv_com_flags(['pode_pagar' => 'S'], function () use ($pdo, $sorteioId) {
            $b = pp_vender2($pdo, $sorteioId);
            pp_premiar($pdo, pp_ids($b)[0], 50.00);
            $chave = bi_chave();
            $original = pp_pagar($pdo, $b, $chave);
            $r = ct_pagar_revogando($pdo, $b, $chave, null, "pode_pagar = 'N'");
            assertSameValue(true, $r['ok'], json_encode($r));
            assertSameValue(true, $r['resposta']['reenvio']);
            assertSameValue(50.0, (float) $r['resposta']['total_pago']);
            assertSameValue($original['pago_em'], $r['resposta']['pago_em']);
        });
    });
});

test('B67: pagamento novo segura o cadastro até o commit; o painel paga sem a permissão', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $v = fx_vendedor($pdo);
        $pagar = fn (bool $exigir) => PagamentoPremio::pagar(
            $pdo, $b['jb_id'], $v['vendedor_id'], $v['usuario_id'], bi_chave(), pp_agora(), $exigir, pp_versao($pdo, $b)
        );

        pv_com_flags(['pode_pagar' => 'S'], function () use ($pdo, $pagar, $v) {
            $pdo->beginTransaction();
            try {
                assertSameValue(50.0, $pagar(true)['total_pago']);
                assertSameValue(false, ct_livre('cad_vendedor', 'vendedor_id', $v['vendedor_id']), 'a revogação espera o pagamento');
            } finally {
                $pdo->rollBack();
            }
        });
        pv_com_flags(['pode_pagar' => 'N'], function () use ($pdo, $pagar, $b) {
            assertThrows(fn () => pp_tx($pdo, fn () => $pagar(true)), PagamentoPremio::SEM_PERMISSAO);
            assertSameValue(50.0, pp_tx($pdo, fn () => $pagar(false))['total_pago'], 'painel');
            assertSameValue(1, pp_pagos($pdo, $b));
        });
    });
});

// ─── B71: venda × cadastro do vendedor ───────────────────────────────────────────────────────────

test('B71: desativação e limite menor mudados durante a espera da cartela valem para a venda em curso', function () {
    $casos = [["ativo = 'N'", 'Vendedor não encontrado'], ['limite_venda = 0.50', 'excede o limite de venda']];
    foreach ($casos as [$mudanca, $erro]) {
        bd_com_parametros(['ativo_quininha' => 'S'], fn () => bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) use ($mudanca, $erro) {
            $v = fx_vendedor($pdo) + ['terminal_id' => bm_terminal($pdo, fx_vendedor($pdo))];
            $mod = (int) bd_modalidade($pdo, 25, 13)['modalidade_id'];
            $chave = bi_chave();
            $param = cc_param_venda($v, $sorteioId, $mod, $chave, [BD_CARTELA_13]);
            $banca = Modalidade::TRAVA_BANCA + 2;

            $flags = $pdo->query("SELECT ativo, limite_venda FROM cad_vendedor WHERE vendedor_id = {$v['vendedor_id']}")->fetch();
            pv_com_flags($flags, function () use ($pdo, $param, $banca, $mudanca, $erro, $v, $chave) {
                $r = ct_com_trava(
                    $pdo,
                    "SELECT pg_advisory_xact_lock({$banca})",
                    $param,
                    fn (array $filho) => cc_esperar($pdo, [$filho], 0, $banca, 1, 1),
                    // lock_timeout: se a venda travasse o cadastro antes da cartela, falha em vez de pendurar a suíte.
                    fn () => fd_outra_conexao()->exec("SET lock_timeout = '5s'; UPDATE cad_vendedor SET {$mudanca} WHERE vendedor_id = {$v['vendedor_id']}")
                );
                assertSameValue(false, $r['ok'], json_encode($r));
                assertContainsText($erro, $r['erro']);
                assertSameValue(0, bi_qtde_com_chave($pdo, $chave));

                $param['data']['chave_idempotencia'] = bi_chave();
                assertThrows(fn () => BilheteRestService::registrar($param), $erro); // a próxima também é recusada
            });

            // Cadastro restaurado: a próxima venda grava.
            $param['data']['chave_idempotencia'] = bi_chave();
            assertSameValue(false, BilheteRestService::registrar($param)['reenvio']);
        }));
    }
});

test('B71: mudança de cadastro espera a venda em gravação, sem deadlock', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1) {
        $chave = cc_chave();
        $trava = fd_outra_conexao();
        $trava->exec('SELECT pg_advisory_lock(' . CC_BARREIRA_JB . ')');
        $filhos = [];
        try {
            $filhos[] = cc_iniciar(cc_param_venda($v1, $sorteioId, fd_modalidade_mb($pdo), $chave));
            cc_esperar($pdo, $filhos, 0, CC_BARREIRA_JB, 1, 1);
            assertSameValue(false, ct_livre('cad_vendedor', 'vendedor_id', $v1['vendedor_id']), 'a edição do vendedor espera a venda');
            $trava->exec('SELECT pg_advisory_unlock_all()');
            $venda = cc_colher($filhos[0]);
        } finally {
            array_map('cc_encerrar', $filhos);
            $trava->exec('SELECT pg_advisory_unlock_all()');
        }
        assertSameValue(true, $venda['ok'], json_encode($venda));
        assertSameValue(true, ct_livre('cad_vendedor', 'vendedor_id', $v1['vendedor_id']), 'liberado no commit');
    });
});
