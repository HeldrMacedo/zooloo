<?php

declare(strict_types=1);

/** Executa onSalvarData na tela real e devolve o HTML/JS emitido. */
function vs_salvar_data(int $sorteioId, string $novaData): string
{
    ob_start();
    try {
        $page = new VendasPorSorteioList();
        $page->onSalvarData(['sorteio_id' => $sorteioId, 'nova_data' => $novaData]);
    } finally {
        $saida = (string) ob_get_clean();
    }
    return $saida;
}

function vs_data_do_sorteio(PDO $pdo, int $sorteioId): string
{
    return (string) $pdo->query("SELECT data_sorteio::text FROM mov_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn();
}

test('painel: alterar data para dia com outro sorteio aberto da extração é bloqueado', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        $saida = vs_salvar_data($sid, fx_hoje(2));
        assertContainsText('Já existe sorteio desta extração nessa data.', $saida);
        assertSameValue(fx_hoje(1), vs_data_do_sorteio($pdo, $sid));
    });
});

test('painel: alterar data para dia livre continua permitido', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        $livre = fx_hoje(20);
        $saida = vs_salvar_data($sid, $livre);
        assertContainsText('Data do sorteio alterada com sucesso!', $saida);
        assertSameValue($livre, vs_data_do_sorteio($pdo, $sid));
    });
});

function vs_renderizar_pagina(array $param = []): string
{
    ob_start();
    try {
        $page = new VendasPorSorteioList();
        $page->onLoad($param);
        $page->show();
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
}

test('painel: listagem de vendas por sorteio pagina com limite de 10 registros por página', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        for ($d = 10; $d <= 14; $d++) {
            sd_inserir_sorteio($pdo, $id, fx_hoje($d), 1000 + $d);
        }

        $totalAbertos = (int) $pdo->query("SELECT COUNT(*) FROM vw_sorteio WHERE situacao = 'A'")->fetchColumn();
        assertTrue($totalAbertos >= 12, "Esperava >= 12 sorteios abertos, obteve {$totalAbertos}");

        $contarLinhas = function (string $html): int {
            if (!preg_match('/<tbody[^>]*>(.*?)<\/tbody>/s', $html, $m)) {
                return 0;
            }
            preg_match_all('/<tr\b/', $m[1], $rows);
            return count($rows[0]);
        };

        $htmlPag1 = vs_renderizar_pagina();
        assertContainsText('tpagenavigation', $htmlPag1);
        assertContainsText('method=onLoad', $htmlPag1);
        assertContainsText('offset=10', $htmlPag1);
        assertContainsText('tdatagrid_footer', $htmlPag1);
        assertSameValue(10, $contarLinhas($htmlPag1), 'Página 1 deve exibir exatamente 10 linhas');

        $htmlPag2 = vs_renderizar_pagina(['offset' => 10, 'page' => 2]);
        assertContainsText('tdatagrid_footer', $htmlPag2);
        assertSameValue(min(10, $totalAbertos - 10), $contarLinhas($htmlPag2), 'Página 2 deve exibir o restante até o limite de 10');

        preg_match_all('/sorteio_id=(\d+)/', $htmlPag1, $matchesPag1);
        preg_match_all('/sorteio_id=(\d+)/', $htmlPag2, $matchesPag2);
        $idsPag1 = array_values(array_unique($matchesPag1[1]));
        $idsPag2 = array_values(array_unique($matchesPag2[1]));
        assertSameValue([], array_values(array_intersect($idsPag1, $idsPag2)), 'Páginas 1 e 2 não devem repetir sorteios');
    });
});
