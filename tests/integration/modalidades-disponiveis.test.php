<?php

declare(strict_types=1);

/**
 * ModalidadeRestService::disponiveis devolve uma linha por modalidade, com a cotação que a trigger
 * de palpites usa (cfg_area_cotacao ORDER BY extracao_id NULLS FIRST: a cotação TODAS vence).
 * Plano: docs/exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md (tarefa 3)
 */

test('modalidades disponíveis: cotação TODAS e da extração dão uma linha, com a cotação TODAS', function () {
    $pdo = fx_pdo();
    $v = fx_vendedor($pdo);
    $mod = vmc_modalidade($pdo);
    $todos = ['segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S', 'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S'];
    $extracao = fx_criar_extracao($pdo, $todos);
    try {
        $pdo->exec("INSERT INTO cfg_extracao_modalidade (extracao_id, modalidade_id)
                    SELECT {$extracao}, {$mod} WHERE NOT EXISTS (
                        SELECT 1 FROM cfg_extracao_modalidade WHERE extracao_id = {$extracao} AND modalidade_id = {$mod})");
        $pdo->exec("INSERT INTO cfg_area_cotacao (area_id, extracao_id, modalidade_id, multiplicador)
                    VALUES ({$v['area_id']}, {$extracao}, {$mod}, 20), ({$v['area_id']}, NULL, {$mod}, 10)");

        $resposta = ModalidadeRestService::disponiveis([
            '_auth' => ['id' => $v['usuario_id']],
            'sorteio_id' => (int) fx_abertos($pdo, $extracao)[0]['sorteio_id'],
        ]);

        $linhas = [];
        foreach ($resposta as $grupo) {
            foreach ($grupo['modalidades'] as $m) {
                if ((int) $m['modalidade_id'] === $mod) {
                    $linhas[] = $m;
                }
            }
        }
        assertSameValue(1, count($linhas), 'uma linha por modalidade');
        assertSameValue(10.0, (float) $linhas[0]['multiplicador'], 'cotação TODAS vence, como na trigger');
    } finally {
        $pdo->exec("DELETE FROM cfg_area_cotacao WHERE modalidade_id = {$mod} AND area_id = {$v['area_id']} AND multiplicador IN (10, 20)");
        $pdo->exec("DELETE FROM cfg_extracao_modalidade WHERE extracao_id = {$extracao}");
        fx_limpar_extracao($pdo, $extracao);
    }
});

test('jogos: o item JB vai para o app como "JB Zooloo" e os outros nomes não mudam', function () {
    bd_com_parametros(['ativo_quininha' => 'S', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'S'], function () {
        $jogos = ModalidadeRestService::jogos([]);
        assertSameValue(['filtro_banca' => 1, 'sigla' => 'JB', 'nome' => 'JB Zooloo'], $jogos[0]);
        assertSameValue(['Quininha', 'Seninha', 'Lotinha'], array_column(array_slice($jogos, 1, 3), 'nome'));
    });
});
