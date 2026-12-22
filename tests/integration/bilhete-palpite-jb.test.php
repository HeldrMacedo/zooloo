<?php

declare(strict_types=1);

/**
 * Validações da venda do Jogo do Bicho comum no servidor: formato do palpite (PalpiteJb),
 * qtd_max_palpites, colocação × cad_extracao.premiacao_maxima, cotação 0 e cfg_extracao_modalidade.
 * Plano: docs/exec-plans/completed/2026-12-07-app-venda-validacoes.md. Helpers em
 * bilhete-modalidades.test.php, bilhete-repetir.test.php, bilhete-validar.test.php e bilhete-dezenas.test.php.
 */

/** Sorteio aberto em extração JB de 5 prêmios e as modalidades pedidas; roda $fn($pdo, $sorteioId, $mapa, $extracaoId). */
function bpj_com_venda(array $siglas, callable $fn): void
{
    $pdo = fx_pdo();
    $mods = ['mapa' => [], 'criadas' => []];
    $extracaoId = 0;
    try {
        $mods = bm_garantir_modalidades($pdo, $siglas);
        [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, fx_vendedor($pdo), ['premiacao_maxima' => 5]);
        $fn($pdo, $sorteioId, $mods['mapa'], $extracaoId);
    } finally {
        if ($extracaoId) {
            $pdo->exec("DELETE FROM cfg_extracao_modalidade WHERE extracao_id = {$extracaoId}");
            fx_limpar_extracao($pdo, $extracaoId);
        }
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
}

function bpj_um(int $sorteioId, int $modalidadeId, array $palpites, int $ini = 1, int $fim = 1): array
{
    return [bm_jogo($sorteioId, $modalidadeId, $palpites, $ini, $fim, 1.00, false)];
}

test('venda JB: registrar e validar recusam palpite fora do formato da modalidade', function () {
    bpj_com_venda(['M', 'G', 'DG1/5'], function (PDO $pdo, int $sorteioId, array $m) {
        assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['123'])), 'O palpite deve ter 4 dígitos: 123');
        assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['G'], ['26'])), 'O grupo deve ser de 01 a 25: 26');
        assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['DG1/5'], ['05x05'], 1, 5)), 'grupos repetidos: 05x05');

        $antes = bvl_bilhetes($pdo);
        $r = bvl_validar($pdo, bpj_um($sorteioId, $m['M'], ['123']));
        assertSameValue(false, $r['valido']);
        assertSameValue('O palpite deve ter 4 dígitos: 123', $r['erros'][0]['mensagem']);
        assertSameValue($antes, bvl_bilhetes($pdo));

        $item = br_registrar($pdo, bpj_um($sorteioId, $m['M'], [' 1234 ']))['sorteios'][0];
        assertSameValue(['1234'], $item['palpites'], 'grava o palpite sem espaços');
    });
});

test('venda JB: qtd_max_palpites da modalidade vale no JB comum', function () {
    bpj_com_venda(['M'], function (PDO $pdo, int $sorteioId, array $m) {
        $original = $pdo->query("SELECT qtd_max_palpites FROM cad_modalidade WHERE modalidade_id = {$m['M']}")->fetchColumn();
        $pdo->exec("UPDATE cad_modalidade SET qtd_max_palpites = 2 WHERE modalidade_id = {$m['M']}");
        try {
            assertThrows(
                fn () => br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1111', '2222', '3333'])),
                'Esta modalidade aceita no máximo 2 palpites por aposta.'
            );
            br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1111', '2222']));
        } finally {
            $pdo->prepare('UPDATE cad_modalidade SET qtd_max_palpites = ? WHERE modalidade_id = ?')
                ->execute([$original === false ? null : $original, $m['M']]);
        }
    });
});

test('venda JB: colocação até a premiacao_maxima da extração', function () {
    bpj_com_venda(['M'], function (PDO $pdo, int $sorteioId, array $m) {
        br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1234'], 1, 5));
        $msg = 'Colocação inválida: esta extração paga do 1º ao 5º.';
        assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1234'], 1, 6)), $msg);
        assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1234'], 6, 6)), $msg);
        assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1234'], 3, 2)), $msg);
        assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1234'], 0, 1)), $msg);
    });
});

test('venda JB: Quininha ignora a premiacao_maxima da extração (colocação fixa da cartela)', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $pdo->exec("UPDATE cad_extracao SET premiacao_maxima = 0
                     WHERE extracao_id = (SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteioId})");
        $mod = bd_modalidade($pdo, 25, 13);
        $item = bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13)['sorteios'][0];
        assertSameValue(3, (int) $item['colocao_final']);
    });
});

test('venda JB: palpite com cotação 0 é recusado, também no componente do composto', function () {
    bpj_com_venda(['M', 'C', 'MC'], function (PDO $pdo, int $sorteioId, array $m) {
        $ids = [];
        try {
            $ids[] = bm_inserir_cotado($pdo, $m['M'], '1234', 0.00);
            $ids[] = bm_inserir_cotado($pdo, $m['M'], '5555', 50.00);
            $ids[] = bm_inserir_cotado($pdo, $m['M'], '6666', 0.00, 'N');
            $ids[] = bm_inserir_cotado($pdo, $m['C'], '789', 0.00);

            assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1234'])), 'Número 1234 indisponível');
            assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['MC'], ['6789'])), 'Número 789 indisponível');
            br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['5555', '6666']));
            br_registrar($pdo, bpj_um($sorteioId, $m['MC'], ['7890']));
        } finally {
            bm_remover_cotados($pdo, $ids);
        }
    });
});

test('venda JB: cfg_extracao_modalidade restringe venda e disponiveis; sem linhas vale todas', function () {
    bpj_com_venda(['M', 'C'], function (PDO $pdo, int $sorteioId, array $m, int $extracaoId) {
        $vendedor = fx_vendedor($pdo);
        $disponiveis = function () use ($vendedor, $sorteioId): array {
            $ids = [];
            foreach (ModalidadeRestService::disponiveis(['_auth' => ['id' => $vendedor['usuario_id']], 'sorteio_id' => $sorteioId]) as $g) {
                $ids = array_merge($ids, array_column($g['modalidades'], 'modalidade_id'));
            }
            return $ids;
        };

        $todas = $disponiveis();
        assertTrue(in_array($m['M'], $todas, true) && in_array($m['C'], $todas, true), 'sem linhas: todas');
        $quininha = (int) $pdo->query("SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
                                        WHERE j.filtro_banca = 2 AND m.ativo = 'S' ORDER BY 1 LIMIT 1")->fetchColumn();
        assertTrue(!in_array($quininha, $todas, true), 'sem linhas: só modalidades do jogo da extração');
        br_registrar($pdo, bpj_um($sorteioId, $m['C'], ['123']));

        $pdo->exec("INSERT INTO cfg_extracao_modalidade (extracao_id, modalidade_id) VALUES ({$extracaoId}, {$m['M']})");
        assertSameValue([$m['M']], $disponiveis());
        br_registrar($pdo, bpj_um($sorteioId, $m['M'], ['1234']));
        assertThrows(fn () => br_registrar($pdo, bpj_um($sorteioId, $m['C'], ['123'])), 'Modalidade não disponível nesta extração.');
    });
});

test('venda JB: valor igual ao limite por palpite vende, um centavo acima é recusa de negócio', function () {
    bpj_com_venda(['M'], function (PDO $pdo, int $sorteioId, array $m) {
        $anterior = $pdo->query("SELECT limite_palpite FROM cad_modalidade WHERE modalidade_id = {$m['M']}")->fetchColumn();
        $pdo->exec("UPDATE cad_modalidade SET limite_palpite = 5 WHERE modalidade_id = {$m['M']}");
        try {
            $jogo = fn (float $v) => [bm_jogo($sorteioId, $m['M'], ['1234'], 1, 1, $v, true)];
            assertContainsText('excede o limite', bvl_validar($pdo, $jogo(5.01))['erros'][0]['mensagem']);
            bvl_recusa($pdo, fn () => br_registrar($pdo, $jogo(5.01)), 'excede o limite');
            assertSameValue(5.0, br_registrar($pdo, $jogo(5.00))['total_bilhete']);
        } finally {
            $pdo->prepare('UPDATE cad_modalidade SET limite_palpite = ? WHERE modalidade_id = ?')->execute([$anterior, $m['M']]);
        }
    });
});
