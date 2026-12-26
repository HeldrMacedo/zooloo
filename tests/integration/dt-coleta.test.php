<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

/** B64/B65: política de saldo da coleta e consulta no painel. Fixture de escopo-gerente.test.php (duas áreas). */

function dc_com_fixture(callable $fn, ?string $inicio = null): void
{
    eg_com_fixture(function (array $f) use ($fn, $inicio) {
        try {
            ct_com_inicio($inicio, fn () => $fn($f));
        } finally {
            $pdo = fx_pdo();
            $ids = implode(',', $f['vendedores']);
            foreach (['mov_jb', 'mov_caixa_lancamentos', 'mov_coleta_chave_excluida', 'mov_caixa'] as $tabela) {
                $pdo->exec("DELETE FROM {$tabela} WHERE vendedor_id IN ({$ids})");
            }
            $pdo->exec("DELETE FROM system_change_log WHERE tablename = 'cad_vendedor' AND pkvalue IN ('" . implode("','", $f['vendedores']) . "')");
            foreach (['_filter', '_filter_data'] as $chave) TSession::setValue('ColetaList' . $chave, null);
        }
    });
}

function dc_venda(array $f, int $i, string $total, string $comissao, string $dataHora): void
{
    fx_pdo()->prepare(
        "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                             bilhete_numero, data_hora, total_bilhete, comissao_valor, cancelado)
         VALUES (?, ?, ?, '', 1, ?, 88002, ?, ?, ?, 'N')"
    )->execute([$f['areas'][$i], $f['gerentes'][$i], $f['terminais'][$i], $f['vendedores'][$i], $dataHora, $total, $comissao]);
}

function dc_lancamento(array $f, int $i, string $tipo, string $valor, string $data): void
{
    fx_pdo()->prepare(
        "INSERT INTO mov_caixa_lancamentos (data, data_hora, vendedor_id, operacao_id, historico, valor, tipo_dc, coletor_id)
         SELECT ?::date, ?::timestamp, ?, operacao_id, 'TC-dc', ?, tipo, ? FROM mov_caixa_operacao WHERE descricao = ?"
    )->execute([$data, "{$data} 11:00:00", $f['vendedores'][$i], $valor, $f['gerentes'][$i], $tipo === 'coleta' ? 'COLETA' : 'PAGAMENTO COLETA']);
}

function dc_inicio_ponto(array $f, int $i, ?string $data, ?string $saldo = null): void
{
    fx_pdo()->prepare('UPDATE cad_vendedor SET coleta_data_inicio = ?, coleta_saldo_inicial = ? WHERE vendedor_id = ?')
        ->execute([$data, $saldo, $f['vendedores'][$i]]);
}

function dc_inativar(array $f, int $i): void
{
    fx_pdo()->exec("UPDATE cad_vendedor SET ativo = 'N' WHERE vendedor_id = {$f['vendedores'][$i]}");
}

function dc_saldos(array $f, int $i, ?string $data = null): array
{
    return ColetaRestService::saldos(['_auth' => ['id' => $f['usuarios'][$i]]] + ($data ? ['data' => $data] : []));
}

function dc_lancar(array $f, int $i, string $tipo, float $valor): array
{
    return ColetaRestService::lancar([
        '_auth' => ['id' => $f['usuarios'][$i]], 'lancamentos' => [ct_item($tipo, $valor, null, $f['vendedores'][$i])],
    ])['lancamentos'][0];
}

/** HTML da consulta com o filtro dado, como o usuário $uid. */
function dc_painel(int $uid, array $post = []): string
{
    return eg_como($uid, fn () => tl_tela('ColetaList', $post + ['data' => date('d/m/Y'), 'coletor_id' => '', 'vendedor_id' => ''], fn ($page) => $page->onSearch([])));
}

test('B64: início global vazio soma todo o histórico', function () {
    dc_com_fixture(function (array $f) {
        dc_venda($f, 0, '100', '10', '2001-02-03 10:00:00');
        $r = dc_saldos($f, 0);
        assertSameValue(null, $r['saldo_desde']);
        assertSameValue(90.0, $r['pontos'][0]['saldo_atual']);
    });
});

test('B64: extrato conciliado à mão com início na fronteira, saldo inicial e vários movimentos no dia', function () {
    dc_com_fixture(function (array $f) {
        [$d3, $d2, $d1, $hoje] = [fx_hoje(-3), fx_hoje(-2), fx_hoje(-1), fx_hoje()];
        dc_inicio_ponto($f, 0, $d2, '40.05');
        dc_venda($f, 0, '500', '50', "{$d3} 23:59:59");   // antes do início: fora
        dc_lancamento($f, 0, 'coleta', '7', $d3);         // fora
        dc_venda($f, 0, '100.10', '10', "{$d2} 00:00:00"); // na fronteira: +90,10
        dc_lancamento($f, 0, 'coleta', '50', $d2);        // -50
        dc_venda($f, 0, '30', '3', "{$d1} 10:00:00");     // +27
        dc_lancamento($f, 0, 'coleta', '20', $d1);        // -20
        dc_lancamento($f, 0, 'coleta', '1.15', $d1);      // -1,15
        dc_lancamento($f, 0, 'pagamento', '5', $d1);      // +5

        $em = fn (string $data) => dc_saldos($f, 0, $data)['pontos'][0];
        assertSameValue(0.0, $em($d3)['saldo_atual'], 'antes do início do ponto');
        assertSameValue(80.15, $em($d2)['saldo_atual'], '40,05 + 90,10 - 50');
        assertSameValue(90.1, $em($d2)['saldo_dia'], 'o saldo inicial não é venda do dia');
        assertSameValue(91.0, $em($d1)['saldo_atual'], '80,15 + 27 - 20 - 1,15 + 5');
        assertSameValue(16.15, $em($d1)['acertado_dia']);

        // mov_caixa (e `anterior`) não entra na conta do saldo.
        fx_pdo()->exec("UPDATE mov_caixa SET anterior = 999 WHERE vendedor_id = {$f['vendedores'][0]}");
        assertSameValue(91.0, $em($hoje)['saldo_atual']);

        $id = dc_lancar($f, 0, 'coleta', 90.99);
        assertSameValue(0.01, $id['saldo_atual']);
        ColetaRestService::excluir(['_auth' => ['id' => $f['usuarios'][0]], 'lancamento_id' => $id['lancamento_id']]);
        assertSameValue(91.0, $em($hoje)['saldo_atual'], 'igual ao de antes do lançamento');
    }, fx_hoje(-3));
});

test('B64: vale a data mais recente entre a do ponto e a global', function () {
    dc_com_fixture(function (array $f) {
        dc_venda($f, 0, '10', '0', fx_hoje(-3) . ' 10:00:00');
        dc_venda($f, 0, '20', '0', fx_hoje(-1) . ' 10:00:00');
        $saldo = fn () => dc_saldos($f, 0)['pontos'][0]['saldo_atual'];

        dc_inicio_ponto($f, 0, fx_hoje(-4), '100');
        assertSameValue(20.0, $saldo(), 'data do ponto anterior à global: nem a data nem o saldo inicial valem');
        dc_inicio_ponto($f, 0, fx_hoje(-2), '-100');
        assertSameValue(-80.0, $saldo(), 'mesma data da global: o saldo inicial conta, com sinal');
        dc_inicio_ponto($f, 0, fx_hoje(), '100');
        assertSameValue(100.0, $saldo(), 'ponto tardio: o histórico anterior não entra');
        assertSameValue(0.0, dc_saldos($f, 0, fx_hoje(-1))['pontos'][0]['saldo_atual'], 'saldo inicial só a partir da data');
    }, fx_hoje(-2));
});

test('B64: ponto inativo com saldo segue na carteira até zerar, e no dia em que zerou', function () {
    dc_com_fixture(function (array $f) {
        dc_venda($f, 0, '50', '5', fx_hoje(-1) . ' 10:00:00');
        assertSameValue(true, dc_saldos($f, 0)['pontos'][0]['ativo']);
        dc_inativar($f, 0);

        $r = dc_saldos($f, 0);
        assertSameValue([false, 45.0], [$r['pontos'][0]['ativo'], $r['pontos'][0]['saldo_atual']]);
        assertSameValue(45.0, $r['totais']['a_coletar']);
        assertSameValue([], dc_saldos($f, 0, fx_hoje(-2))['pontos'], 'sem saldo nem lançamento naquela data');
        assertSameValue([], array_diff(array_keys($r['pontos'][0]), ['vendedor_id', 'nome', 'ativo', 'saldo_dia', 'acertado_dia', 'saldo_atual', 'tipo_sugerido', 'ultima_venda']), 'contrato');

        $recibo = dc_lancar($f, 0, 'coleta', 45.0);
        assertSameValue(0.0, $recibo['saldo_atual']);
        assertSameValue(1, count(dc_saldos($f, 0)['pontos']), 'zerou hoje: continua visível');
        assertSameValue(1, ColetaRestService::lancamentos(['_auth' => ['id' => $f['usuarios'][0]]])['totais']['quantidade']);

        ColetaRestService::excluir(['_auth' => ['id' => $f['usuarios'][0]], 'lancamento_id' => $recibo['lancamento_id']]);
        assertSameValue(45.0, dc_saldos($f, 0)['pontos'][0]['saldo_atual'], 'excluir devolve a dívida');
    });
});

test('B64: inativo com lançamento na data aparece mesmo se o início do ponto é posterior', function () {
    dc_com_fixture(function (array $f) {
        dc_lancamento($f, 0, 'coleta', '5', fx_hoje(-2));
        dc_inicio_ponto($f, 0, fx_hoje());
        dc_inativar($f, 0);
        assertSameValue([0.0, 0.0], [dc_saldos($f, 0, fx_hoje(-2))['pontos'][0]['saldo_atual'], dc_saldos($f, 0, fx_hoje(-2))['totais']['acertado_dia']]);
        assertSameValue([], dc_saldos($f, 0)['pontos']);
    });
});

test('B64: ponto inativo sem saldo sai da carteira e não recebe lançamento', function () {
    dc_com_fixture(function (array $f) {
        dc_venda($f, 0, '50', '5', fx_hoje(-2) . ' 10:00:00');
        dc_lancamento($f, 0, 'coleta', '45', fx_hoje(-1));
        dc_inativar($f, 0);
        assertSameValue([], dc_saldos($f, 0)['pontos']);
        assertThrows(fn () => dc_lancar($f, 0, 'coleta', 1.0), 'carteira');
        assertSameValue(0, (int) fx_pdo()->query("SELECT COUNT(*) FROM mov_caixa_lancamentos WHERE vendedor_id = {$f['vendedores'][0]} AND data = '" . fx_hoje() . "'")->fetchColumn());
    });
});

test('B65: painel mostra os mesmos saldos, lançamentos e totais do app', function () {
    dc_com_fixture(function (array $f) {
        dc_inicio_ponto($f, 0, fx_hoje(-1), '1000');
        dc_venda($f, 0, '234.56', '0', fx_hoje() . ' 00:00:01');
        dc_venda($f, 1, '77.77', '0', fx_hoje() . ' 00:00:01');
        dc_lancar($f, 0, 'coleta', 12.34);

        $app = dc_saldos($f, 0);
        assertSameValue(1222.22, $app['totais']['saldo_atual']);
        $saldo = Dinheiro::de($app['totais']['saldo_atual'])->formatar();
        foreach ([[$f['usuarios'][0], []], [$f['master'], ['coletor_id' => (string) $f['gerentes'][0]]], [$f['admin'], ['vendedor_id' => (string) $f['vendedores'][0]]]] as [$uid, $post]) {
            $html = dc_painel($uid, $post);
            assertSameValue(3, substr_count($html, $saldo), 'linha, total e "A coletar" iguais ao app');
            assertContainsText('EG VENDEDOR A', $html);
            assertContainsText('TC-obs', $html, 'lançamento do dia');
            assertContainsText('R$ 12,34', $html);
            assertTrue(!str_contains($html, 'R$ 77,77'), 'nada da outra área');
        }
        // Data passada: igual ao app na mesma data.
        assertContainsText('R$ 1.000,00', dc_painel($f['usuarios'][0], ['data' => date('d/m/Y', strtotime('-1 day'))]));
        assertSameValue(1000.0, dc_saldos($f, 0, fx_hoje(-1))['totais']['saldo_atual']);
    });
});

test('B65: gerente não obtém linhas nem totais de outra área, e órfão não vê nada', function () {
    dc_com_fixture(function (array $f) {
        dc_venda($f, 1, '77.77', '0', fx_hoje() . ' 00:00:01');
        dc_lancar($f, 1, 'coleta', 3.33);
        $pedidos = [
            [$f['usuarios'][0], ['vendedor_id' => (string) $f['vendedores'][1]]],
            [$f['usuarios'][0], ['coletor_id' => (string) $f['gerentes'][1]]],
            [$f['orfao'], []],
        ];
        foreach ($pedidos as [$uid, $post]) {
            $html = dc_painel($uid, $post);
            foreach (['EG VENDEDOR B', 'EG GERENTE B', '77,77', '74,44', '3,33', 'TC-obs'] as $texto) {
                assertTrue(!str_contains($html, $texto), "vazou {$texto}");
            }
        }
        $vendedor = eg_usuario('eg_vend_' . uniqid(), [SystemGroup::VENDEDOR_GROUP_ID]);
        try {
            eg_como($vendedor, fn () => assertSameValue(false, (bool) SystemPermission::checkPermission('ColetaList', 'onReload')));
        } finally {
            fx_pdo()->exec("DELETE FROM system_user_group WHERE system_user_id = {$vendedor}");
            fx_pdo()->exec("DELETE FROM system_users WHERE id = {$vendedor}");
        }
    });
});

test('B65: ponto de área sem gerente aparece só para Master e Administrador; data inválida é recusada', function () {
    dc_com_fixture(function (array $f) {
        fx_pdo()->exec("UPDATE cfg_coletor_area SET ativo = false WHERE area_id = {$f['areas'][0]}");
        dc_venda($f, 0, '55.55', '0', fx_hoje() . ' 00:00:01');
        foreach ([$f['master'], $f['admin']] as $uid) {
            $html = dc_painel($uid, ['vendedor_id' => (string) $f['vendedores'][0]]);
            assertContainsText('Sem gerente', $html);
            assertContainsText('R$ 55,55', $html);
        }
        assertTrue(!str_contains(dc_painel($f['usuarios'][0]), '55,55'), 'gerente sem a área');

        TSession::setValue('ColetaList_filter', ['data' => '2026-02-31']);
        $html = eg_como($f['master'], fn () => eg_saida(fn () => (new ColetaList())->show()));
        assertContainsText('inválida', $html);

        TSession::setValue('ColetaList_filter', null);
        $antes = $_POST;
        $_POST = ['data' => '31/02/2026', 'coletor_id' => '', 'vendedor_id' => ''];
        try {
            $html = eg_como($f['master'], fn () => eg_saida(fn () => (new ColetaList())->onSearch([])));
        } finally {
            $_POST = $antes;
        }
        assertContainsText('Data inválida', $html, 'data impossível digitada');
        assertSameValue(null, TSession::getValue('ColetaList_filter'));
    });
});

test('B64: desativar o vendedor não desfaz uma mudança simultânea do saldo inicial', function () {
    dc_com_fixture(function (array $f) {
        $vid = $f['vendedores'][0];
        dc_inicio_ponto($f, 0, '2026-12-10', '100');
        $r = ct_com_trava(
            fx_pdo(),
            "UPDATE cad_vendedor SET coleta_saldo_inicial = 500 WHERE vendedor_id = {$vid}",
            ['__metodo' => 'alternarVendedor', 'vendedor_id' => $vid],
            fn (array $filho) => ct_esperar_linha(fx_pdo(), $filho)
        );
        assertSameValue(true, $r['ok'], json_encode($r));
        assertSameValue(['N', '500.00'], fx_pdo()->query("SELECT ativo, coleta_saldo_inicial FROM cad_vendedor WHERE vendedor_id = {$vid}")->fetch(PDO::FETCH_NUM));
    });
});

test('B64: cadastro do vendedor grava o início e o saldo inicial, com log; gerente não altera', function () {
    dc_com_fixture(function (array $f) {
        $vid = $f['vendedores'][0];
        $uid = eg_usuario('int_' . uniqid(), [SystemGroup::VENDEDOR_GROUP_ID]);
        $pdo = fx_pdo();
        $pdo->exec("UPDATE cad_vendedor SET usuario_id = {$uid} WHERE vendedor_id = {$vid}");
        $login = $pdo->query("SELECT login FROM system_users WHERE id = {$uid}")->fetchColumn();
        $salvar = fn (int $quem, array $extra) => eg_como($quem, fn () => eg_post('VendedorForm', cad_vendedor_post($f, $extra + ['vendedor_id' => $vid, 'login' => $login])));
        $lido = fn () => $pdo->query("SELECT coleta_data_inicio, coleta_saldo_inicial FROM cad_vendedor WHERE vendedor_id = {$vid}")->fetch(PDO::FETCH_NUM);
        $logs = fn () => $pdo->query("SELECT columnname, oldvalue, newvalue FROM system_change_log WHERE tablename = 'cad_vendedor' AND pkvalue = '{$vid}' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
        try {
            assertContainsText('salvo com sucesso', $salvar($f['admin'], ['coleta_data_inicio' => '10/12/2026', 'coleta_saldo_inicial' => '-1.234,56']));
            assertSameValue(['2026-12-10', '-1234.56'], $lido());
            assertSameValue(2, count($logs()));

            assertContainsText('salvo com sucesso', $salvar($f['admin'], ['coleta_data_inicio' => '10/12/2026', 'coleta_saldo_inicial' => '-1.234,56']));
            assertSameValue(2, count($logs()), 'sem mudança não gera log');

            assertContainsText('salvo com sucesso', $salvar($f['usuarios'][0], ['coleta_data_inicio' => '01/01/2020', 'coleta_saldo_inicial' => '9,99']));
            assertSameValue(['2026-12-10', '-1234.56'], $lido(), 'o POST do gerente é ignorado');
            $html = eg_como($f['usuarios'][0], fn () => eg_saida(fn () => (new VendedorForm())->show()));
            assertTrue(!str_contains($html, 'coleta_saldo_inicial'), 'o gerente não vê os campos');

            assertContainsText('inválida', $salvar($f['admin'], ['coleta_data_inicio' => '31/02/2026', 'coleta_saldo_inicial' => '5,00']));
            assertContainsText('Saldo inicial da coleta inválido', $salvar($f['admin'], ['coleta_data_inicio' => '10/12/2026', 'coleta_saldo_inicial' => '10.000.000,00']));
            eg_como($f['master'], fn () => eg_saida(fn () => (new VendedorList())->onInlineEdit(['key' => $vid, 'field' => 'coleta_saldo_inicial', 'value' => '1'])));
            $html = eg_como($uid, fn () => eg_saida(fn () => (new VendedorForm())->show()));
            assertTrue(!str_contains($html, 'coleta_saldo_inicial'), 'outro perfil também não vê os campos');
            assertContainsText('Informe a data', $salvar($f['admin'], ['coleta_data_inicio' => '', 'coleta_saldo_inicial' => '5,00']));
            assertSameValue(['2026-12-10', '-1234.56'], $lido());

            assertContainsText('salvo com sucesso', $salvar($f['master'], []));
            assertSameValue(['2026-12-10', '-1234.56'], $lido(), 'POST sem os campos não apaga');
            assertSameValue(2, count($logs()));

            assertContainsText('salvo com sucesso', $salvar($f['master'], ['coleta_data_inicio' => '', 'coleta_saldo_inicial' => '']));
            assertSameValue([null, null], $lido(), 'limpar volta à data global');
            assertSameValue(4, count($logs()));
        } finally {
            $pdo->exec("UPDATE cad_vendedor SET usuario_id = NULL WHERE vendedor_id = {$vid}");
            foreach (['system_user_old_password', 'system_user_group'] as $t) $pdo->exec("DELETE FROM {$t} WHERE system_user_id = {$uid}");
            $pdo->exec("DELETE FROM system_users WHERE id = {$uid}");
        }
    });
});
