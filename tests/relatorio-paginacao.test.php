<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/util/RelatorioPaginacaoHelper.php';

test('RelatorioPaginacaoHelper::resolveParams calcula offset e página corretamente', function () {
    $p1 = RelatorioPaginacaoHelper::resolveParams([]);
    assertSameValue(10, $p1['limit']);
    assertSameValue(0, $p1['offset']);

    $p2 = RelatorioPaginacaoHelper::resolveParams(['offset' => '20']);
    assertSameValue(20, $p2['offset']);
    assertSameValue(3, $p2['param']['page']);

    $p3 = RelatorioPaginacaoHelper::resolveParams(['page' => '4']);
    assertSameValue(30, $p3['offset']);

    $p4 = RelatorioPaginacaoHelper::resolveParams(['offset' => -5]);
    assertSameValue(0, $p4['offset']);
});

test('controllers de relatório/listagem não usam footerTotal manual e usam setTotalFunction + paginação', function () {
    $root = dirname(__DIR__);
    $comTotal = [
        'app/control/premiacao/PremiacaoList.php',
        'app/control/descarrego/DescarregoList.php',
        'app/control/relatorio/ApuracaoList.php',
        'app/control/relatorio/BilheteList.php',
        'app/control/relatorio/ConsultaVendasList.php',
        'app/control/relatorio/GeralComissaoList.php',
        'app/control/relatorio/GeralFinanceiroList.php',
        'app/control/relatorio/MapaApostasList.php',
        'app/control/relatorio/MovimentoExtracaoList.php',
        'app/control/relatorio/MovimentoVendasExtracaoList.php',
        'app/control/relatorio/MovimentoVendasModalidadeList.php',
        'app/control/relatorio/MovimentoVendasVendedorList.php',
        'app/control/relatorio/VendasPorSorteioList.php',
    ];

    foreach ($comTotal as $relPath) {
        $src = (string) file_get_contents($root . '/' . $relPath);
        assertTrue(strpos($src, 'footerTotal') === false, "{$relPath} ainda possui footerTotal");
        assertTrue(strpos($src, 'setTotalFunction') !== false, "{$relPath} deve usar setTotalFunction");
        assertTrue(strpos($src, 'RelatorioPaginacaoHelper') !== false, "{$relPath} deve usar RelatorioPaginacaoHelper");
    }

    $semTotalComPaginacao = [
        'app/control/relatorio/GeralCaixaJbList.php',
        'app/control/area-extracao/AreaExtracaoList.php',
    ];
    foreach ($semTotalComPaginacao as $relPath) {
        $src = (string) file_get_contents($root . '/' . $relPath);
        assertTrue(strpos($src, 'RelatorioPaginacaoHelper') !== false, "{$relPath} deve usar RelatorioPaginacaoHelper");
    }
});
