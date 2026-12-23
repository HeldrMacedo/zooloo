<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

/** B35: valor do banco (numeric 15,2) chega igual à resposta REST e às telas: zero, centavos, negativo e alto. */

const DR_VALORES = ['0.00' => 0.0, '0.29' => 0.29, '-1234.56' => -1234.56, '9999999999999.99' => 9999999999999.99];

test('B35: limites da modalidade e do vendedor saem exatos como número no REST', function () {
    $pdo = fx_pdo();
    $v = fx_vendedor($pdo);
    $mod = vmc_modalidade($pdo);
    $antesM = $pdo->query("SELECT limite_palpite, limite_aceite, limite_descarga FROM cad_modalidade WHERE modalidade_id = {$mod}")->fetch(PDO::FETCH_NUM);
    $antesV = $pdo->query("SELECT limite_venda FROM cad_vendedor WHERE vendedor_id = {$v['vendedor_id']}")->fetchColumn();
    $updM = $pdo->prepare("UPDATE cad_modalidade SET limite_palpite = ?, limite_aceite = ?, limite_descarga = ? WHERE modalidade_id = {$mod}");
    $updV = $pdo->prepare("UPDATE cad_vendedor SET limite_venda = ? WHERE vendedor_id = {$v['vendedor_id']}");
    $doLogin = new ReflectionMethod(ApplicationAuthenticationRestService::class, 'resolveVendedor');
    $doLogin->setAccessible(true);
    try {
        foreach (DR_VALORES as $banco => $esperado) {
            $updM->execute([$banco, $banco, $banco]);
            $updV->execute([$banco]);

            $linhas = array_values(array_filter(ModalidadeRestService::listar([]), fn ($m) => $m['modalidade_id'] === $mod));
            foreach (['limite_palpite', 'limite_aceite', 'limite_descarga'] as $campo) {
                assertSameValue($esperado, $linhas[0][$campo], "{$campo} {$banco}");
            }
            assertTrue(is_float($linhas[0]['multiplicador']), 'multiplicador segue float');
            assertSameValue($esperado, VendedorRestService::me(['_auth' => ['id' => $v['usuario_id']]])['limite_venda'], "me {$banco}");

            \Adianti\Database\TTransaction::open('permission');
            $login = $doLogin->invoke(null, $v['usuario_id']);
            \Adianti\Database\TTransaction::close();
            assertSameValue($esperado, $login['vendedor']['limite_venda'], "login {$banco}");
        }
    } finally {
        $updM->execute($antesM);
        $updV->execute([$antesV]);
    }
});

test('B35: VendasJb devolve os valores exatos e filtra pelo valor mínimo em centavos', function () {
    $mapa = new ReflectionMethod(VendasJbRestService::class, 'mapVenda');
    $mapa->setAccessible(true);
    $campos = ['comissao_sorteio', 'total_sorteio', 'sorteado_valor', 'previsao_premio', 'sorteado_valor_pago'];
    foreach (DR_VALORES as $banco => $esperado) {
        $r = $mapa->invoke(null, array_fill_keys($campos, (string) $banco));
        foreach ($campos as $c) assertSameValue($esperado, $r[$c], "{$c} {$banco}");
    }
    $vazio = $mapa->invoke(null, []);
    foreach ($campos as $c) assertSameValue(0.0, $vazio[$c], "{$c} ausente");

    $f = eg_criar();
    [$extracao, $sorteio, $modalidade] = rpt_sorteio(fx_pdo());
    try {
        $hoje = date('Y-m-d');
        foreach (['0.28', '0.29', '0.30'] as $total) rpt_venda(fx_pdo(), $f, 0, $sorteio, $modalidade, "{$hoje} 10:00:00", $total);
        $filtro = ['datainicio' => $hoje, 'datafim' => $hoje, 'extracao' => $extracao];
        $totais = array_column(VendasJbRestService::relVendasJb($filtro + ['total_sorteio' => 0.29]), 'total_sorteio');
        sort($totais);
        assertSameValue([0.29, 0.30], $totais);
        assertSameValue(3, count(VendasJbRestService::relVendasJb($filtro)), 'sem valor mínimo não filtra');
        assertThrows(fn () => VendasJbRestService::relVendasJb($filtro + ['total_sorteio' => 'abc']), 'total_sorteio inválido');
    } finally {
        rpt_limpar_vendas(fx_pdo(), $f);
        fx_limpar_extracao(fx_pdo(), $extracao);
        eg_limpar($f);
    }
});

test('B35: telas mostram zero, centavos, negativo e valor alto sem deriva', function () {
    $linhas = array_map(fn ($v) => (object) ['jogou' => 'M 1234 1P', 'apostado' => $v], ['0.10', '0.20', '9999999999999.69']);
    $pdf = DescarregoList::htmlPdf('BANCA', 'EXTRACAO', $linhas);
    foreach (['R$ 0,10', 'R$ 0,20', 'R$ 9.999.999.999.999,69', '<td>TOTAL</td><td>R$ 9.999.999.999.999,99</td>'] as $t) {
        assertContainsText($t, $pdf);
    }
    assertContainsText('<td>TOTAL</td><td>R$ 0,00</td>', DescarregoList::htmlPdf('BANCA', 'EXTRACAO', []));

    $f = eg_criar();
    [$extracao, $sorteio, $modalidade] = rpt_sorteio(fx_pdo());
    try {
        $hoje = date('Y-m-d');
        $premio = ['sorteado_valor' => '1234.99']; // a trigger põe 0,03 de comissão
        $jb = rpt_venda(fx_pdo(), $f, 0, $sorteio, $modalidade, "{$hoje} 10:00:00", '0.29', $premio);
        $filtro = ['data_ini' => $hoje, 'data_fim' => $hoje, 'area_id' => $f['areas'][0], 'extracao_id' => $extracao, 'vendedor_id' => '', 'tipo' => '0'];
        $rodape = rpt_rodape('GeralCaixaJbList', $filtro);
        foreach (['R$ 0,29', 'R$ 0,00', 'R$ -1.234,73'] as $t) assertContainsText($t, $rodape);

        $item = (int) fx_pdo()->query("SELECT jb_sorteio_id FROM mov_jb_sorteio WHERE jb_id = {$jb}")->fetchColumn();
        $detalhe = fn () => eg_saida(fn () => (new ConsultaVendasList())->onView(['jb_sorteio_id' => $item]));
        foreach (['0' => 'Não foi pago!', '1234.98' => 'Pago parcialmente!', '1234.99' => 'Pago totalmente!'] as $pago => $selo) {
            fx_pdo()->exec("UPDATE mov_jb_sorteio SET sorteado_valor_pago = {$pago} WHERE jb_sorteio_id = {$item}");
            $html = $detalhe();
            assertContainsText($selo, $html);
            foreach (['R$ 0,29', 'R$ 0,03', 'R$ 29,00'] as $t) assertContainsText($t, $html);
        }
    } finally {
        rpt_limpar_vendas(fx_pdo(), $f);
        fx_limpar_extracao(fx_pdo(), $extracao);
        eg_limpar($f);
    }
});
