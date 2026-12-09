<?php

declare(strict_types=1);

/**
 * Tela "Vendedor Comissão Modalidade" (cfg_vendedor_mod_comissao) e a comissão que a venda usa.
 * Plano: docs/exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md (tarefa 1)
 *
 * A trigger func_trg_mv_jb_sorteio_comissao procura, nesta ordem: (área), (área + modalidade),
 * (modalidade), (área + vendedor), (área + modalidade + vendedor) e por fim cad_vendedor.comissao.
 * A aposta do fx_aposta vale 1,00 (Milhar Brinde, vendedor do fx_vendedor).
 */

/** Modalidade da fx_aposta (Milhar Brinde). */
function vmc_modalidade(PDO $pdo): int
{
    return (int) $pdo->query(
        "SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
         WHERE trim(j.abreviacao) IN ('MB', 'MBP') ORDER BY m.modalidade_id LIMIT 1"
    )->fetchColumn();
}

function vmc_limpar(PDO $pdo): void
{
    $pdo->exec("DELETE FROM cfg_vendedor_mod_comissao WHERE comissao IN (5, 6, 7, 8, 9)");
}

/** Roda $fn com um sorteio aberto de uma extração de teste e limpa tudo depois. */
function vmc_com_sorteio(callable $fn): void
{
    $pdo = fx_pdo();
    $todos = ['segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S', 'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S'];
    $extracao = fx_criar_extracao($pdo, $todos);
    vmc_limpar($pdo);
    try {
        $fn($pdo, (int) fx_abertos($pdo, $extracao)[0]['sorteio_id']);
    } finally {
        vmc_limpar($pdo);
        fx_limpar_extracao($pdo, $extracao);
    }
}

/** Grava pela tela e devolve a saída (HTML/JS). */
function vmc_salvar(array $campos): string
{
    return eg_post('VendedorModComissaoForm', $campos + [
        'vendedor_mod_comissao_id' => '', 'area_id' => '', 'modalidade_id' => '', 'vendedor_id' => '',
    ]);
}

/** Comissão gravada numa venda nova de 1,00. */
function vmc_comissao_venda(PDO $pdo, int $sorteioId): string
{
    $jb = fx_aposta($pdo, $sorteioId);
    return (string) $pdo->query("SELECT round(comissao_sorteio, 2) FROM mov_jb_sorteio WHERE jb_id = {$jb}")->fetchColumn();
}

test('vendedor comissão modalidade: cada combinação gravada pela tela vale na venda', function () {
    vmc_com_sorteio(function (PDO $pdo, int $sorteio) {
        $v = fx_vendedor($pdo);
        $mod = vmc_modalidade($pdo);
        $combinacoes = [
            'área'                         => ['area_id' => $v['area_id']],
            'área + modalidade'            => ['area_id' => $v['area_id'], 'modalidade_id' => $mod],
            'modalidade'                   => ['modalidade_id' => $mod],
            'área + vendedor'              => ['area_id' => $v['area_id'], 'vendedor_id' => $v['vendedor_id']],
            'área + modalidade + vendedor' => ['area_id' => $v['area_id'], 'modalidade_id' => $mod, 'vendedor_id' => $v['vendedor_id']],
        ];
        foreach ($combinacoes as $nome => $campos) {
            vmc_limpar($pdo);
            $saida = vmc_salvar($campos + ['comissao' => '5,00']);
            assertContainsText('Registro salvo com sucesso', $saida, "{$nome}: " . strip_tags($saida));
            assertSameValue('0.05', vmc_comissao_venda($pdo, $sorteio), $nome);
        }
    });
});

test('vendedor comissão modalidade: com vendedor, a área gravada é a do vendedor', function () {
    vmc_com_sorteio(function (PDO $pdo) {
        $v = fx_vendedor($pdo);
        $outra = (int) $pdo->query("SELECT area_id FROM cad_area WHERE area_id <> {$v['area_id']} ORDER BY area_id LIMIT 1")->fetchColumn();
        $saida = vmc_salvar(['area_id' => $outra, 'vendedor_id' => $v['vendedor_id'], 'comissao' => '6,00']);
        assertContainsText('Registro salvo com sucesso', $saida, strip_tags($saida));
        $area = $pdo->query("SELECT area_id FROM cfg_vendedor_mod_comissao WHERE comissao = 6")->fetchColumn();
        assertSameValue($v['area_id'], (int) $area);
    });
});

test('vendedor comissão modalidade: (área) vence (área + vendedor), como no legado', function () {
    vmc_com_sorteio(function (PDO $pdo, int $sorteio) {
        $v = fx_vendedor($pdo);
        vmc_salvar(['area_id' => $v['area_id'], 'vendedor_id' => $v['vendedor_id'], 'comissao' => '8,00']);
        vmc_salvar(['area_id' => $v['area_id'], 'comissao' => '5,00']);
        assertSameValue('0.05', vmc_comissao_venda($pdo, $sorteio));
    });
});

test('vendedor comissão modalidade: lista mostra vazio como Todas/Todos', function () {
    vmc_com_sorteio(function (PDO $pdo) {
        vmc_salvar(['modalidade_id' => vmc_modalidade($pdo), 'comissao' => '9,00']);
        $page = new VendedorModComissaoList();
        $saida = eg_saida(function () use ($page) {
            $page->onReload([]);
            $page->show();
        });
        assertContainsText('9,00%', $saida);
        assertContainsText('Todas', $saida);
        assertContainsText('Todos', $saida);
    });
});

test('vendedor comissão modalidade: recusa combinação que a trigger não lê, comissão fora de 0 a 100 e repetida', function () {
    vmc_com_sorteio(function (PDO $pdo) {
        $v = fx_vendedor($pdo);
        $mod = vmc_modalidade($pdo);
        $total = fn () => (int) $pdo->query('SELECT count(*) FROM cfg_vendedor_mod_comissao WHERE comissao IN (5, 6, 7, 8, 9)')->fetchColumn();

        assertContainsText('Informe a área ou a modalidade', vmc_salvar(['comissao' => '5,00']));
        assertContainsText('Informe a área ou a modalidade', vmc_salvar(['vendedor_id' => $v['vendedor_id'], 'comissao' => '5,00']));
        assertContainsText('entre 0% e 100%', vmc_salvar(['area_id' => $v['area_id'], 'comissao' => '100,01']));
        assertContainsText('entre 0% e 100%', vmc_salvar(['area_id' => $v['area_id'], 'comissao' => '-1,00']));
        assertSameValue(0, $total());

        // Repetida, na criação e na edição.
        vmc_salvar(['modalidade_id' => $mod, 'comissao' => '5,00']);
        assertContainsText('Já existe', vmc_salvar(['modalidade_id' => $mod, 'comissao' => '6,00']));
        vmc_salvar(['area_id' => $v['area_id'], 'modalidade_id' => $mod, 'comissao' => '7,00']);
        $id = (int) $pdo->query('SELECT vendedor_mod_comissao_id FROM cfg_vendedor_mod_comissao WHERE comissao = 7')->fetchColumn();
        assertContainsText('Já existe', vmc_salvar(['vendedor_mod_comissao_id' => $id, 'modalidade_id' => $mod, 'comissao' => '7,00']));
        assertSameValue(2, $total());

        // O índice único segura o que passar pela tela.
        assertThrows(fn () => $pdo->exec("INSERT INTO cfg_vendedor_mod_comissao (modalidade_id, comissao) VALUES ({$mod}, 9)"), 'uq_vendedor_mod_comissao');
    });
});
