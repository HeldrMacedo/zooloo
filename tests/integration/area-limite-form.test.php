<?php

declare(strict_types=1);

/**
 * AreaLimiteForm recusa duas linhas para a mesma área e modalidade, também na edição.
 * Plano: docs/exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md (tarefa 4)
 */

test('área limite: editar um limite para a área/modalidade de outro é recusado', function () {
    $pdo = fx_pdo();
    $v = fx_vendedor($pdo);
    $mods = bm_garantir_modalidades($pdo, ['M', 'C']);
    $m = $mods['mapa']['M'];
    $c = $mods['mapa']['C'];
    $ids = [];
    bm_sync_seq($pdo, 'cfg_area_limite', 'area_limite_id');
    try {
        foreach ([$m, $c] as $mod) {
            $ids[] = (int) $pdo->query("INSERT INTO cfg_area_limite (area_id, modalidade_id, limite_palpite)
                                        VALUES ({$v['area_id']}, {$mod}, 777) RETURNING area_limite_id")->fetchColumn();
        }

        $saida = eg_post('AreaLimiteForm', [
            'area_limite_id' => $ids[1],
            'area_id' => $v['area_id'],
            'modalidade_id' => $m,
            'limite_palpite' => '777,00',
        ]);
        assertContainsText('Já existe um limite cadastrado para esta área e modalidade.', $saida);
        assertSameValue((string) $c, (string) $pdo->query("SELECT modalidade_id FROM cfg_area_limite WHERE area_limite_id = {$ids[1]}")->fetchColumn(), 'edição não gravou');

        $saida = eg_post('AreaLimiteForm', [
            'area_limite_id' => $ids[1],
            'area_id' => $v['area_id'],
            'modalidade_id' => $c,
            'limite_palpite' => '888,00',
        ]);
        assertContainsText('Registro salvo com sucesso', $saida);

        assertThrows(function () use ($pdo, $v, $m) {
            $pdo->exec("INSERT INTO cfg_area_limite (area_id, modalidade_id, limite_palpite) VALUES ({$v['area_id']}, {$m}, 777)");
        }, 'uq_area_limite');
    } finally {
        $pdo->exec("DELETE FROM cfg_area_limite WHERE area_id = {$v['area_id']} AND limite_palpite IN (777, 888)");
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});
