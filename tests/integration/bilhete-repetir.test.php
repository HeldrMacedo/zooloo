<?php

declare(strict_types=1);

/**
 * "Repetir" do app: os itens de um bilhete voltam ao carrinho com valor que cobra o mesmo que a
 * venda original. Helpers `bi_*` em bilhete-idempotencia.test.php, `bm_*` em
 * bilhete-modalidades.test.php e `fd_*` em fechamento-dia.test.php.
 */

function br_registrar(PDO $pdo, array $jogos): array
{
    $vendedor = fx_vendedor($pdo);
    return BilheteRestService::registrar([
        '_auth' => ['id' => $vendedor['usuario_id']],
        'data'  => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => $jogos],
    ]);
}

/** Item de `repetir` de volta no formato de jogo do `registrar`. */
function br_jogo(int $sorteioId, array $item): array
{
    return bm_jogo(
        $sorteioId, $item['modalidade_id'], $item['palpites'], $item['colocacao_inicial'],
        $item['colocacao_final'], $item['valor_palpite'], $item['rateado']
    );
}

test('bilhete repetir: "por cada" volta rateado cobrando o mesmo valor', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mods = bm_garantir_modalidades($pdo, ['M']);
        try {
            $m = $mods['mapa']['M'];
            $original = br_registrar($pdo, [bm_jogo($sorteioId, $m, ['1234', '5678'], 1, 5, 2.00, false)]);

            $r = BilheteRestService::repetir(['_auth' => fd_auth(), 'bilhete_id' => $original['jb_id']]);
            assertSameValue($original['jb_id'], $r['jb_id']);
            assertSameValue(0, $r['ignorados']);
            assertSameValue([[
                'modalidade_id'     => $m,
                'filtro_banca'      => 1,
                'palpites'          => ['1234', '5678'],
                'colocacao_inicial' => 1,
                'colocacao_final'   => 5,
                'valor_palpite'     => 10.0,
                'rateado'           => true,
            ]], $r['itens']);

            $repetido = br_registrar($pdo, [br_jogo($sorteioId, $r['itens'][0])]);
            assertSameValue($original['total_bilhete'], $repetido['total_bilhete']);
            assertSameValue($original['sorteios'][0]['valor_palpites'], $repetido['sorteios'][0]['valor_palpites']);
        } finally {
            bm_remover_modalidades($pdo, $mods['criadas']);
        }
    });
});

test('bilhete repetir: item igual em duas extrações volta uma vez', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $outro = (int) $pdo->query(
            "SELECT s2.sorteio_id FROM mov_sorteio s1
             JOIN mov_sorteio s2 ON s2.extracao_id = s1.extracao_id AND s2.situacao = 'A' AND s2.sorteio_id <> s1.sorteio_id
             WHERE s1.sorteio_id = {$sorteioId} LIMIT 1"
        )->fetchColumn();
        assertTrue($outro > 0, 'extração de teste sem segundo sorteio aberto');
        $mb = fd_modalidade_mb($pdo);
        $original = br_registrar($pdo, [
            bm_jogo($sorteioId, $mb, ['1234'], 1, 1, 1.00, true),
            bm_jogo($outro, $mb, ['1234'], 1, 1, 1.00, true),
            bm_jogo($outro, $mb, ['4321'], 1, 1, 1.00, true),
        ]);

        $r = BilheteRestService::repetir(['_auth' => fd_auth(), 'bilhete_id' => $original['jb_id']]);
        assertSameValue([['1234'], ['4321']], array_column($r['itens'], 'palpites'));
    });
});

test('bilhete repetir: modalidade inativa fica de fora e conta em ignorados', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mb = fd_modalidade_mb($pdo);
        $original = br_registrar($pdo, [bm_jogo($sorteioId, $mb, ['1234'], 1, 1, 1.00, true)]);
        $pdo->prepare("UPDATE cad_modalidade SET ativo = 'N' WHERE modalidade_id = ?")->execute([$mb]);
        try {
            $r = BilheteRestService::repetir(['_auth' => fd_auth(), 'bilhete_id' => $original['jb_id']]);
            assertSameValue([], $r['itens']);
            assertSameValue(1, $r['ignorados']);
        } finally {
            $pdo->prepare("UPDATE cad_modalidade SET ativo = 'S' WHERE modalidade_id = ?")->execute([$mb]);
        }
    });
});
