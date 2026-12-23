<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

/** Abrir, buscar, limpar e filtrar nas listagens do painel, como o navegador faz, com o Master logado. */

/** HTML da tela depois de $fn($page), com $post no lugar de $_POST. Falha se a tela mostrar erro. */
function tl_tela(string $classe, array $post, callable $fn): string
{
    $antes = $_POST;
    $_POST = $post;
    try {
        $html = eg_saida(function () use ($classe, $fn) {
            $page = new $classe();
            $fn($page);
            $page->show();
        });
    } finally {
        $_POST = $antes;
    }
    // As telas trocam a exceção por TMessage: sem isto o erro passaria como lista vazia.
    assertTrue(!str_contains($html, '__adianti_error') && !str_contains($html, 'SQLSTATE'), "{$classe}: " . strip_tags($html));
    return $html;
}

function tl_como_master(callable $fn): void
{
    eg_com_fixture(fn (array $f) => eg_como($f['master'], fn () => $fn($f)));
}

function tl_limpar_sessao(string $classe): void
{
    foreach (['_filter', '_filter_data', '_filters', '_filter_counter', '_limit', '_mode'] as $chave) {
        TSession::setValue($classe . $chave, null);
    }
}

test('listagens: Buscar guarda o filtro digitado e Limpar volta ao padrão', function () {
    tl_como_master(function (array $f) {
        $hoje = date('d/m/Y');
        $post = ['data' => $hoje, 'data_ini' => $hoje, 'data_fim' => $hoje, 'data_sorteio' => $hoje, 'area_id' => (string) $f['areas'][0],
                 'extracao_id' => '', 'modalidade_id' => '', 'vendedor_id' => (string) $f['vendedores'][0], 'tipo' => '2', 'ordem' => '1',
                 'situacao' => '', 'pago' => '', 'nsu' => '', 'tipo_consulta' => '1'];
        $buscas = array_fill_keys([
            'ApuracaoList', 'BilheteList', 'ConsultaVendasList', 'GeralCaixaJbList', 'GeralFinanceiroList', 'MapaApostasList',
            'MovimentoExtracaoList', 'MovimentoVendasExtracaoList', 'MovimentoVendasModalidadeList', 'MovimentoVendasVendedorList',
            'PremiacaoList', 'DescarregoList', 'QuininhaResultadoList', 'SeninhaResultadoList', 'LotinhaResultadoList',
        ], ['onSearch']) + ['GeralComissaoList' => ['onSearchVendedor', 'onSearchArea']];

        foreach ($buscas as $classe => $metodos) {
            tl_limpar_sessao($classe);
            try {
                foreach ($metodos as $metodo) {
                    tl_tela($classe, $post, fn ($page) => $page->$metodo([]));
                    $dados = (array) TSession::getValue($classe . '_filter_data');
                    $campo = array_key_exists('area_id', $dados) ? 'area_id' : 'data_sorteio';
                    assertSameValue($campo === 'area_id' ? $post['area_id'] : date('Y-m-d'), (string) $dados[$campo], "{$classe}::{$metodo}");
                    tl_tela($classe, [], fn ($page) => null); // reabrir com o filtro da sessão
                }
                tl_tela($classe, [], fn ($page) => $page->onClear([]));
                assertTrue(empty(((array) TSession::getValue($classe . '_filter_data'))[$campo]), "{$classe}: Limpar tira o filtro");
            } finally {
                tl_limpar_sessao($classe);
            }
        }
    });
});

test('listagens de cadastro: filtro, limite por página e cortina de filtros', function () {
    tl_como_master(function (array $f) {
        $campos = [
            'AreaList' => ['descricao' => 'EG-AREA-A'], 'AreaCotacaoList' => ['area_id' => $f['areas'][0]],
            'AreaLimiteList' => ['area_id' => $f['areas'][0]], 'ExtracaoList' => ['descricao' => 'NAO-EXISTE'],
            'ExtracaoDescargaList' => ['limite_descarga' => '1,00'], 'GerenteList' => ['nome' => 'EG GERENTE A'],
            'ModalidadeList' => ['apresentacao' => 'MILHAR'], 'PalpiteCotadoList' => ['palpite' => '1234'],
            'ParametrosList' => ['nome_banca' => 'TESTE'], 'TerminalList' => ['serial' => 'EG-SERIAL-A'],
            'VendedorList' => ['nome' => 'EG VENDEDOR A'], 'VendedorModComissaoList' => ['vendedor_id' => $f['vendedores'][0]],
        ];
        // O que a busca acha (e o que ela tira) nas telas que listam as duas áreas da fixture.
        $visivel = ['AreaList' => 'EG-AREA-', 'GerenteList' => 'EG GERENTE ', 'TerminalList' => 'EG-SERIAL-', 'VendedorList' => 'EG VENDEDOR '];

        foreach ($campos as $classe => $filtro) {
            tl_limpar_sessao($classe);
            try {
                $html = tl_tela($classe, array_map('strval', $filtro), fn ($page) => $page->onSearch());
                if (isset($visivel[$classe])) {
                    assertContainsText($visivel[$classe] . 'A', $html, $classe);
                    assertTrue(!str_contains($html, $visivel[$classe] . 'B'), "{$classe}: o filtro tira os outros");
                }
                assertTrue(TSession::getValue($classe . '_filter_counter') > 0, "{$classe}: conta o filtro");
                assertContainsText('adianti_right_panel', eg_saida(fn () => $classe::onShowCurtainFilters()), "{$classe}: cortina");

                eg_saida(fn () => $classe::onChangeLimit(['limit' => '20']));
                assertSameValue('20', TSession::getValue($classe . '_limit'), $classe);
                tl_tela($classe, [], fn ($page) => $page->onSearch());
                assertSameValue(0, (int) TSession::getValue($classe . '_filter_counter'), "{$classe}: busca vazia tira o filtro");
            } finally {
                tl_limpar_sessao($classe);
            }
        }
    });
});

test('listagens de modalidade e parâmetros abrem com os registros do banco', function () {
    tl_como_master(function () {
        foreach (['QuininhaModalidadeList' => 25, 'SeninhaModalidadeList' => 27, 'LotinhaModalidadeList' => 37] as $classe => $jogoId) {
            $nome = fx_pdo()->query("SELECT apresentacao FROM cad_modalidade WHERE jogo_id = {$jogoId} ORDER BY ordem LIMIT 1")->fetchColumn();
            assertContainsText((string) $nome, tl_tela($classe, [], fn ($page) => null), $classe);
        }
        tl_tela('ParametrosSistemaList', [], fn ($page) => $page->onReload());
    });
});

test('áreas x extrações: ativar cria o vínculo e desativar apaga', function () {
    tl_como_master(function (array $f) {
        $pdo = fx_pdo();
        $id = fx_criar_extracao($pdo, ['segunda' => 'S']); // sem dia marcado ela nasce inativa e sai da lista
        $area = $f['areas'][0];
        $ativo = fn () => $pdo->query("SELECT ativo FROM cfg_area_extracao WHERE area_id = {$area} AND extracao_id = {$id}")->fetchAll(PDO::FETCH_COLUMN);
        try {
            foreach ([['S', [true]], ['N', []], ['S', [true]]] as [$novo, $esperado]) {
                eg_saida(fn () => AreaExtracaoList::onToggleStatus(['area_id' => $area, 'extracao_id' => $id, 'ativo' => $novo]));
                assertSameValue($esperado, $ativo(), "ativo = {$novo}");
                $html = tl_tela('AreaExtracaoList', [], fn ($page) => $page->onLoadAreaExtracoes(['area_id' => $area]));
                assertContainsText("extracao_id={$id}&ativo=" . ($novo === 'S' ? 'N' : 'S'), $html, 'o botão oferece o contrário');
            }
        } finally {
            fx_limpar_extracao($pdo, $id);
        }
    });
});
