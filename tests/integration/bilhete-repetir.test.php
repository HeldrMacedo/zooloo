<?php

declare(strict_types=1);

/**
 * "Repetir" do app: os itens de um bilhete voltam ao carrinho com valor que cobra o mesmo que a
 * venda original. Helpers `bd_*` em bilhete-dezenas.test.php, `bpj_*` em bilhete-palpite-jb.test.php, `bi_*` em bilhete-idempotencia.test.php, `bm_*` em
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
        // 4321 estava numa extração só: o app aplica o carrinho inteiro a cada extração.
        assertSameValue(1, count($r['avisos']));
        assertContainsText('não eram iguais em todas as extrações', $r['avisos'][0]);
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

function br_repetir(int $jbId): array
{
    return BilheteRestService::repetir(['_auth' => fd_auth(), 'bilhete_id' => $jbId]);
}

/** Segundo sorteio aberto da mesma extração. */
function br_outro_sorteio(PDO $pdo, int $sorteioId): int
{
    $outro = (int) $pdo->query(
        "SELECT s2.sorteio_id FROM mov_sorteio s1
         JOIN mov_sorteio s2 ON s2.extracao_id = s1.extracao_id AND s2.situacao = 'A' AND s2.sorteio_id <> s1.sorteio_id
         WHERE s1.sorteio_id = {$sorteioId} LIMIT 1"
    )->fetchColumn();
    assertTrue($outro > 0, 'extração de teste sem segundo sorteio aberto');
    return $outro;
}

test('bilhete repetir: dois itens iguais na mesma extração voltam dois, replicados em duas também', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mb = fd_modalidade_mb($pdo);
        $item = fn (int $s) => bm_jogo($s, $mb, ['1234'], 1, 1, 1.00, true);

        $r = br_repetir(br_registrar($pdo, [$item($sorteioId), $item($sorteioId)])['jb_id']);
        assertSameValue(2, count($r['itens']));
        assertSameValue([], $r['avisos']);

        $outro = br_outro_sorteio($pdo, $sorteioId);
        $r = br_repetir(br_registrar($pdo, [$item($sorteioId), $item($sorteioId), $item($outro), $item($outro)])['jb_id']);
        assertSameValue(2, count($r['itens']));
        assertSameValue([], $r['avisos']);
    });
});

test('bilhete repetir: R$ 10 em três palpites repete o mesmo total e a mesma base de prêmio', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mb = fd_modalidade_mb($pdo);
        $original = br_registrar($pdo, [bm_jogo($sorteioId, $mb, ['1111', '2222', '3333'], 1, 1, 10 / 3, true)]);
        assertSameValue(10.0, $original['total_bilhete']);

        $repetido = br_registrar($pdo, [br_jogo($sorteioId, br_repetir($original['jb_id'])['itens'][0])]);
        assertSameValue(10.0, $repetido['total_bilhete']);
        assertSameValue($original['sorteios'][0]['valor_palpites'], $repetido['sorteios'][0]['valor_palpites']);

        // Nova venda com a mesma seleção é outro bilhete; o original não muda.
        assertTrue($repetido['jb_id'] !== $original['jb_id']);
    });
});

test('bilhete repetir: avisa quando o valor convertido passa do limite por palpite', function () {
    bpj_com_venda(['M'], function (PDO $pdo, int $sorteioId, array $m) {
        $anterior = $pdo->query("SELECT limite_palpite FROM cad_modalidade WHERE modalidade_id = {$m['M']}")->fetchColumn();
        $area = fx_vendedor($pdo)['area_id'];
        assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM cfg_area_limite WHERE area_id = {$area} AND modalidade_id = {$m['M']}")->fetchColumn());
        $pdo->exec("UPDATE cad_modalidade SET limite_palpite = 5 WHERE modalidade_id = {$m['M']}");
        try {
            // Por cada R$ 2 em 5 colocações: cabe no limite, mas volta como rateado de R$ 10.
            $original = br_registrar($pdo, [bm_jogo($sorteioId, $m['M'], ['1234'], 1, 5, 2.00, false)]);
            $r = br_repetir($original['jb_id']);
            assertSameValue(10.0, $r['itens'][0]['valor_palpite']);
            assertSameValue(1, count($r['avisos']));
            assertContainsText('limite', $r['avisos'][0]);
        } finally {
            $pdo->prepare('UPDATE cad_modalidade SET limite_palpite = ? WHERE modalidade_id = ?')->execute([$anterior, $m['M']]);
        }
    });
});

test('bilhete repetir: cartela repete dezenas, total e base de prêmio', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = (int) bd_modalidade($pdo, 25, 13)['modalidade_id'];
        $original = bd_registrar($sorteioId, $mod, BD_CARTELA_13, 3.00);

        $r = br_repetir($original['jb_id']);
        assertSameValue([], $r['avisos']);
        assertSameValue(3.0, $r['itens'][0]['valor_palpite']);

        $repetido = br_registrar($pdo, [br_jogo($sorteioId, $r['itens'][0])]);
        foreach (['palpites', 'valor_palpites', 'total_sorteio', 'colocao_inicial', 'colocao_final'] as $campo) {
            assertSameValue($original['sorteios'][0][$campo], $repetido['sorteios'][0][$campo], $campo);
        }
    });
});

test('bilhete repetir: base de prêmio histórica que a conversão não reproduz gera aviso', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $original = br_registrar($pdo, [bm_jogo($sorteioId, fd_modalidade_mb($pdo), ['1234'], 1, 1, 5.00, true)]);
        // Como nos registros antigos, com outra regra de divisão.
        $pdo->exec("UPDATE mov_jb_sorteio SET valor_palpites = 1 WHERE jb_id = {$original['jb_id']}");

        $r = br_repetir($original['jb_id']);
        assertSameValue(1, count($r['avisos']));
        assertContainsText('base do prêmio', $r['avisos'][0]);
    });
});

test('bilhete repetir: ignorados conta cada ocorrência, não a cópia em outra extração', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mb = fd_modalidade_mb($pdo);
        $outro = br_outro_sorteio($pdo, $sorteioId);
        $item = fn (int $s) => bm_jogo($s, $mb, ['1234'], 1, 1, 1.00, true);
        $original = br_registrar($pdo, [$item($sorteioId), $item($sorteioId), $item($outro), $item($outro)]);
        $pdo->exec("UPDATE cad_modalidade SET ativo = 'N' WHERE modalidade_id = {$mb}");
        try {
            assertSameValue(2, br_repetir($original['jb_id'])['ignorados']);
        } finally {
            $pdo->exec("UPDATE cad_modalidade SET ativo = 'S' WHERE modalidade_id = {$mb}");
        }
    });
});

test('bilhete repetir/detalhe: bilhete inexistente e de outro vendedor respondem a mesma recusa', function () {
    $pdo = fx_pdo();
    foreach (['repetir', 'detalhe'] as $metodo) {
        bvl_recusa($pdo, fn () => BilheteRestService::$metodo(['_auth' => fd_auth(), 'bilhete_id' => 999999999]), 'não pertence');
    }
});
