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
        'app/control/relatorio/GeralCaixaJbList.php',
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
        // Total da consulta inteira, somado no SQL (fetchTotais), nunca a página em PHP.
        assertTrue(strpos($src, 'array_sum') === false, "{$relPath} soma o total em PHP");
        assertTrue(strpos($src, 'fetchTotais') !== false || strpos($src, 'totalGeral') !== false, "{$relPath} deve totalizar pela consulta");
    }

    $semTotalComPaginacao = [
        'app/control/area-extracao/AreaExtracaoList.php',
    ];
    foreach ($semTotalComPaginacao as $relPath) {
        $src = (string) file_get_contents($root . '/' . $relPath);
        assertTrue(strpos($src, 'RelatorioPaginacaoHelper') !== false, "{$relPath} deve usar RelatorioPaginacaoHelper");
    }
});

test('RelatorioPaginacaoHelper::fetchTotais soma a consulta inteira (sem LIMIT) e devolve string', function () {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE t (v NUMERIC, s TEXT)');
    for ($i = 1; $i <= 12; $i++) {
        $pdo->exec("INSERT INTO t VALUES ({$i}, '" . ($i === 12 ? 'CANCELADO' : 'ATIVO') . "')");
    }
    $tot = RelatorioPaginacaoHelper::fetchTotais($pdo, 'SELECT v, s FROM t WHERE v > :min ORDER BY v', [':min' => 0], [
        'v'      => 'v',
        'ativos' => "CASE WHEN s <> 'CANCELADO' THEN v ELSE 0 END",
    ]);
    assertSameValue(['v' => '78', 'ativos' => '66'], $tot);

    $vazio = RelatorioPaginacaoHelper::fetchTotais($pdo, 'SELECT v FROM t WHERE v > :min', [':min' => 99], ['v' => 'v']);
    assertSameValue(['v' => '0'], $vazio);
});
