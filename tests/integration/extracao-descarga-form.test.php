<?php

declare(strict_types=1);

/**
 * ExtracaoDescargaForm aceita limite 0 (desliga o descarrego da extração, como no legado) e grava
 * o valor sem float.
 * Plano: docs/exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md (tarefa 2)
 */

test('extração descarga: aceita limite 0 e grava valor exato; recusa negativo', function () {
    $pdo = fx_pdo();
    $extracao = fx_criar_extracao($pdo);
    $mods = bm_garantir_modalidades($pdo, ['M']);
    $m = $mods['mapa']['M'];
    $lido = fn () => $pdo->query("SELECT limite_descarga FROM cfg_extracao_descarga
                                   WHERE extracao_id = {$extracao} AND modalidade_id = {$m}")->fetchColumn();
    bm_sync_seq($pdo, 'cfg_extracao_descarga', 'extracao_descarga_id');
    try {
        $post = ['extracao_descarga_id' => '', 'extracao_id' => $extracao, 'modalidade_id' => $m];

        $saida = eg_post('ExtracaoDescargaForm', $post + ['limite_descarga' => '-1,00']);
        assertContainsText('Limite Descarga deve ser zero ou maior', $saida);
        assertSameValue(false, $lido(), 'negativo não gravou');

        $saida = eg_post('ExtracaoDescargaForm', $post + ['limite_descarga' => '0,00']);
        assertContainsText('Registro salvo com sucesso', $saida);
        assertSameValue('0.00', (string) $lido());

        $id = (int) $pdo->query("SELECT extracao_descarga_id FROM cfg_extracao_descarga WHERE extracao_id = {$extracao}")->fetchColumn();
        $saida = eg_post('ExtracaoDescargaForm', ['extracao_descarga_id' => $id, 'limite_descarga' => '1.500,10'] + $post);
        assertContainsText('Registro salvo com sucesso', $saida);
        assertSameValue('1500.10', (string) $lido());
    } finally {
        $pdo->exec("DELETE FROM cfg_extracao_descarga WHERE extracao_id = {$extracao}");
        fx_limpar_extracao($pdo, $extracao);
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});
