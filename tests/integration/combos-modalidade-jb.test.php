<?php

declare(strict_types=1);

/**
 * Os combos de configuração por área/extração só oferecem modalidades de JB, e a cotação só as em
 * que a trigger de palpites aplica `cfg_area_cotacao`. A ordenação de modalidades troca só com
 * vizinhas de JB.
 * Plano: docs/exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md (tarefa 5)
 */

/** Ids do combo `modalidade_id` do form (protegido) da página. */
function cmj_itens(string $classe): array
{
    ob_start();
    try {
        $form = (new ReflectionProperty($classe, 'form'))->getValue(new $classe());
    } finally {
        ob_end_clean();
    }
    return array_map('intval', array_keys($form->getField('modalidade_id')->getItems()));
}

/** Ids de cad_modalidade cujo jogo atende o WHERE em int_jogo. */
function cmj_ids(PDO $pdo, string $whereJogo): array
{
    return array_map('intval', $pdo->query(
        "SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j USING (jogo_id) WHERE {$whereJogo}"
    )->fetchAll(PDO::FETCH_COLUMN));
}

test('combos de modalidade: área limite e descarga só oferecem JB', function () {
    $pdo = fx_pdo();
    $foraJb = cmj_ids($pdo, 'j.filtro_banca <> 1');
    assertTrue(count($foraJb) > 0, 'banco teste tem Quininha/Seninha/Lotinha');

    foreach (['AreaLimiteForm', 'AreaLimiteList', 'ExtracaoDescargaForm', 'ExtracaoDescargaList'] as $classe) {
        $itens = cmj_itens($classe);
        assertTrue(count($itens) > 0, "{$classe}: combo com itens");
        assertSameValue([], array_values(array_intersect($itens, $foraJb)), "{$classe}: nenhuma modalidade fora do JB");
    }
});

test('combos de modalidade: área cotação só oferece modalidades em que a trigger aplica a cotação', function () {
    $pdo = fx_pdo();
    $mods = bm_garantir_modalidades($pdo, ['M', 'BIL', 'MI']);
    $mi = $mods['mapa']['MI'];
    $multMi = $pdo->query("SELECT multiplicador FROM cad_modalidade WHERE modalidade_id = {$mi}")->fetchColumn();
    try {
        $ignoradas = array_merge(
            cmj_ids($pdo, 'j.filtro_banca <> 1'),
            [$mods['mapa']['BIL'], $mi]
        );
        foreach (['AreaCotacaoForm', 'AreaCotacaoList'] as $classe) {
            $itens = cmj_itens($classe);
            assertTrue(in_array($mods['mapa']['M'], $itens, true), "{$classe}: Milhar no combo");
            assertSameValue([], array_values(array_intersect($itens, $ignoradas)), "{$classe}: sem Qui/Sen/Lot, Bilhetinho e compostos");
        }

        // Modalidade sem multiplicador não tem prêmio para a cotação substituir
        $pdo->exec("UPDATE cad_modalidade SET multiplicador = NULL WHERE modalidade_id = {$mods['mapa']['M']}");
        assertTrue(!in_array($mods['mapa']['M'], cmj_itens('AreaCotacaoForm'), true), 'sem multiplicador fica fora');
    } finally {
        $pdo->exec("UPDATE cad_modalidade SET multiplicador = 100 WHERE modalidade_id = {$mods['mapa']['M']} AND multiplicador IS NULL");
        if ($multMi !== false) {
            $pdo->prepare("UPDATE cad_modalidade SET multiplicador = ? WHERE modalidade_id = ?")->execute([$multMi, $mi]);
        }
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});

test('ordenação de modalidades: subir troca com a modalidade de JB anterior, não com a Quininha', function () {
    $pdo = fx_pdo();
    $mods = bm_garantir_modalidades($pdo, ['M', 'MBP']);
    [$m, $mbp] = [$mods['mapa']['M'], $mods['mapa']['MBP']];
    $antes = $pdo->query("SELECT modalidade_id, ordem FROM cad_modalidade")->fetchAll(PDO::FETCH_KEY_PAIR);
    $qui = (int) $pdo->query("SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j USING (jogo_id)
                              WHERE j.filtro_banca = 2 ORDER BY m.modalidade_id LIMIT 1")->fetchColumn();
    try {
        // JB com ordem 5 e 7; a Quininha fica na 6, no buraco entre as duas
        $pdo->exec("UPDATE cad_modalidade SET ordem = 900 WHERE jogo_id IN (SELECT jogo_id FROM int_jogo WHERE filtro_banca = 1)");
        $pdo->exec("UPDATE cad_modalidade SET ordem = 5 WHERE modalidade_id = {$m}");
        $pdo->exec("UPDATE cad_modalidade SET ordem = 7 WHERE modalidade_id = {$mbp}");
        $pdo->exec("UPDATE cad_modalidade SET ordem = 6 WHERE modalidade_id = {$qui}");

        ob_start();
        try {
            (new ModalidadeList())->onOrderUp(['modalidade_id' => $mbp]);
        } finally {
            ob_end_clean();
        }
        $ordem = $pdo->query("SELECT modalidade_id, ordem FROM cad_modalidade WHERE modalidade_id IN ({$m}, {$mbp}, {$qui})")->fetchAll(PDO::FETCH_KEY_PAIR);
        assertSameValue(5, (int) $ordem[$mbp], 'MBP sobe para a ordem da Milhar');
        assertSameValue(7, (int) $ordem[$m], 'Milhar desce');
        assertSameValue(6, (int) $ordem[$qui], 'Quininha intacta');

        ob_start();
        try {
            (new ModalidadeList())->onOrderDown(['modalidade_id' => $mbp]);
        } finally {
            ob_end_clean();
        }
        $ordem = $pdo->query("SELECT modalidade_id, ordem FROM cad_modalidade WHERE modalidade_id IN ({$m}, {$mbp}, {$qui})")->fetchAll(PDO::FETCH_KEY_PAIR);
        assertSameValue(7, (int) $ordem[$mbp], 'MBP desce de volta');
        assertSameValue(5, (int) $ordem[$m], 'Milhar volta');
        assertSameValue(6, (int) $ordem[$qui], 'Quininha intacta na descida');
    } finally {
        $upd = $pdo->prepare('UPDATE cad_modalidade SET ordem = ? WHERE modalidade_id = ?');
        foreach ($antes as $id => $o) {
            $upd->execute([$o, $id]);
        }
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});
