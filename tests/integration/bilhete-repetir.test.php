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

/** `repetir` no formato 2: a aposta como foi digitada (B25). */
function br_repetir2(int $jbId): array
{
    return BilheteRestService::repetir(['_auth' => fd_auth(), 'bilhete_id' => $jbId, 'formato' => 2]);
}

/** Vende de novo os itens do formato 2 e devolve o bilhete. */
function br_revender(PDO $pdo, array $r, array $sorteios): array
{
    $jogos = [];
    foreach ($r['itens'] as $item) {
        if ($r['ratear_extracoes']) $jogos[] = dpv_rateio($sorteios, $item['modalidade_id'], $item['palpites'],
            $item['colocacao_inicial'], $item['colocacao_final'], $item['valor_palpite'], $item['rateado']);
        else foreach ($sorteios as $id) $jogos[] = br_jogo($id, $item);
    }
    return br_registrar($pdo, $jogos);
}

function br_valores(array $bilhete): array
{
    $itens = array_map(fn ($s) => [$s['sorteio_id'], $s['total_sorteio'], $s['valor_palpites']], $bilhete['sorteios']);
    sort($itens);
    return [$bilhete['total_bilhete'], $itens];
}

test('bilhete repetir formato 2: por cada e por todos voltam como digitados e cobram o mesmo', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 2);
        foreach ([[1, 5, 2.00, false], [1, 5, 0.33, false], [1, 1, 2.00, false], [1, 5, 10.00, true], [2, 4, 0.10, true], [1, 1, 10 / 3, true]] as [$ini, $fim, $valor, $rateado]) {
            $jogo = fn (int $s) => bm_jogo($s, $mod['M'], ['1234', '5678', '9012'], $ini, $fim, $valor, $rateado);
            $original = br_registrar($pdo, array_map($jogo, $ids));
            $r = br_repetir2($original['jb_id']);
            $caso = json_encode([$ini, $fim, $valor, $rateado]);
            assertSameValue([1, 0, [], false], [count($r['itens']), $r['ignorados'], $r['avisos'], $r['ratear_extracoes']], $caso);
            assertSameValue([$rateado, null], [$r['itens'][0]['rateado'], $r['itens'][0]['valor_por_extracao']], $caso);
            assertSameValue(round($valor, 10), $r['itens'][0]['valor_palpite'], $caso);
            assertSameValue(br_valores($original), br_valores(br_revender($pdo, $r, $ids)), $caso);
        }
    });
});

test('bilhete repetir formato 2: dividido entre extrações volta com o valor digitado e o mesmo centavo residual', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 3);
        // Dois jogos iguais e independentes não se fundem.
        $jogo = dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, 10.00, true);
        $porCada = dpv_rateio($ids, $mod['M'], ['4321'], 1, 5, 1.00, false);
        $original = br_registrar($pdo, [$jogo, $jogo, $porCada]);
        $r = br_repetir2($original['jb_id']);
        assertSameValue([true, []], [$r['ratear_extracoes'], $r['avisos']]);
        assertSameValue([10.0, 10.0, 1.0], array_column($r['itens'], 'valor_palpite'));
        assertSameValue([true, true, false], array_column($r['itens'], 'rateado'));
        // R$ 5,00 em 3 = 1,67 + 1,67 + 1,66: vale a menor parte, como na conversão antiga.
        assertSameValue([3.33, 3.33, 1.66], array_column($r['itens'], 'valor_por_extracao'));
        assertSameValue(br_valores($original), br_valores(br_revender($pdo, $r, $ids)));

        // Cliente antigo, mesmo bilhete: resposta de sempre.
        $antigo = br_repetir($original['jb_id']);
        assertSameValue(['jb_id', 'itens', 'ignorados', 'avisos'], array_keys($antigo));
        assertSameValue([3.33, 3.33, 1.66], array_column($antigo['itens'], 'valor_palpite'));
        assertSameValue([true, true, true], array_column($antigo['itens'], 'rateado'));
        assertTrue(!array_key_exists('valor_por_extracao', $antigo['itens'][0]));
    });
});

test('bilhete repetir formato 2: bilhete misto ou com extrações diferentes volta pelo valor de uma extração, com aviso', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 3);
        $dividido = dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, 10.00, true);

        $r = br_repetir2(br_registrar($pdo, array_merge([$dividido], array_map(
            fn (int $s) => bm_jogo($s, $mod['M'], ['4321'], 1, 5, 2.00, false), $ids
        )))['jb_id']);
        assertSameValue(false, $r['ratear_extracoes']);
        $valores = array_column($r['itens'], 'valor_palpite', 'colocacao_final');
        ksort($valores);
        assertSameValue([1 => 3.33, 5 => 2.0], $valores);
        assertSameValue([null, null], array_column($r['itens'], 'valor_por_extracao'));
        assertSameValue(1, count($r['avisos']));
        assertContainsText('valor de uma extração', $r['avisos'][0]);

        $r = br_repetir2(br_registrar($pdo, [$dividido, dpv_rateio([$ids[0], $ids[1]], $mod['M'], ['4321'], 1, 1, 4.00, true)])['jb_id']);
        assertSameValue([false, [3.33, 2.0]], [$r['ratear_extracoes'], array_column($r['itens'], 'valor_palpite')]);
        assertSameValue(2, count($r['avisos']));
    });
});

test('bilhete repetir formato 2: itens iguais independentes não se fundem e diferença entre extrações avisa', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        [$a, $b] = dpv_sorteios($pdo, $sorteio, 2);
        $jogo = fn (int $s) => bm_jogo($s, $mod['M'], ['1234'], 1, 5, 2.00, false);
        $r = br_repetir2(br_registrar($pdo, [$jogo($a), $jogo($a), $jogo($b), $jogo($b)])['jb_id']);
        assertSameValue([2, []], [count($r['itens']), $r['avisos']]);

        $r = br_repetir2(br_registrar($pdo, [$jogo($a), $jogo($a), $jogo($b)])['jb_id']);
        assertSameValue([2, 1], [count($r['itens']), count($r['avisos'])]);
        assertContainsText('não eram iguais em todas as extrações', $r['avisos'][0]);
    });
});

test('bilhete repetir formato 2: bilhete sem os dados originais mantém a conversão, com aviso', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $original = br_registrar($pdo, [bm_jogo($sorteio, $mod['M'], ['1234'], 1, 5, 2.00, false)]);
        $pdo->exec("UPDATE mov_jb_sorteio SET rateado = NULL, valor_digitado = NULL WHERE jb_id = {$original['jb_id']}");
        $r = br_repetir2($original['jb_id']);
        assertSameValue([10.0, true, null], [$r['itens'][0]['valor_palpite'], $r['itens'][0]['rateado'], $r['itens'][0]['valor_por_extracao']]);
        assertSameValue([false, 1], [$r['ratear_extracoes'], count($r['avisos'])]);
        assertContainsText('Bilhete antigo', $r['avisos'][0]);
        assertSameValue([], br_repetir($original['jb_id'])['avisos']);
    });
});

test('bilhete repetir formato 2: limite atual vale sobre o valor digitado e, no rateio, por extração', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 3);
        $porCada = br_registrar($pdo, [bm_jogo($sorteio, $mod['M'], ['1234'], 1, 5, 2.00, false)])['jb_id'];
        $dividido = br_registrar($pdo, [dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, 10.00, true)])['jb_id'];
        $anterior = $pdo->query("SELECT limite_palpite FROM cad_modalidade WHERE modalidade_id = {$mod['M']}")->fetchColumn();
        $limite = $pdo->prepare('UPDATE cad_modalidade SET limite_palpite = ? WHERE modalidade_id = ?');
        try {
            foreach ([['5.00', 0, 0], ['3.00', 0, 1], ['1.00', 1, 1]] as [$valor, $avisosPorCada, $avisosDividido]) {
                $limite->execute([$valor, $mod['M']]);
                assertSameValue([$avisosPorCada, $avisosDividido],
                    [count(br_repetir2($porCada)['avisos']), count(br_repetir2($dividido)['avisos'])], $valor);
            }
        } finally {
            $limite->execute([$anterior, $mod['M']]);
        }
    });
});

test('bilhete repetir formato 2: modalidade inativa sai uma vez por aposta e base que não se repete avisa', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 3);
        $jb = br_registrar($pdo, [dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, 10.00, true)])['jb_id'];
        $pdo->exec("UPDATE cad_modalidade SET ativo = 'N' WHERE modalidade_id = {$mod['M']}");
        try {
            $r = br_repetir2($jb);
            assertSameValue([[], 1, false, []], [$r['itens'], $r['ignorados'], $r['ratear_extracoes'], $r['avisos']]);
        } finally {
            $pdo->exec("UPDATE cad_modalidade SET ativo = 'S' WHERE modalidade_id = {$mod['M']}");
        }
        $pdo->exec("UPDATE mov_jb_sorteio SET valor_palpites = 1 WHERE jb_id = {$jb}");
        assertContainsText('base do prêmio', br_repetir2($jb)['avisos'][0]);
    });
});

test('bilhete repetir formato 2: cartela volta uma vez com o valor da cartela', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = (int) bd_modalidade($pdo, 25, 13)['modalidade_id'];
        $original = bd_registrar($sorteioId, $mod, BD_CARTELA_13, 3.00);
        $r = br_repetir2($original['jb_id']);
        assertSameValue([[], false, 3.0, true], [$r['avisos'], $r['ratear_extracoes'], $r['itens'][0]['valor_palpite'], $r['itens'][0]['rateado']]);
        assertSameValue(br_valores($original), br_valores(br_revender($pdo, $r, [$sorteioId])));
    });
});

test('bilhete repetir: formato desconhecido é recusado', function () {
    foreach ([0, 3, 'x', [2]] as $formato) {
        assertThrows(fn () => BilheteRestService::repetir(['_auth' => fd_auth(), 'bilhete_id' => 1, 'formato' => $formato]), 'formato inválido');
    }
});

test('bilhete repetir formato 2: jogos iguais divididos entre extrações diferentes voltam os dois', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 4);
        $jogo = fn (array $em) => dpv_rateio($em, $mod['M'], ['1234'], 1, 1, 10.00, true);
        $r = br_repetir2(br_registrar($pdo, [$jogo([$ids[0], $ids[1]]), $jogo([$ids[2], $ids[3]])])['jb_id']);
        assertSameValue([false, [5.0, 5.0]], [$r['ratear_extracoes'], array_column($r['itens'], 'valor_palpite')]);
    });
});

test('bilhete repetir formato 2: ordem das extrações no rateio não vira aviso de valor diferente', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        [$a, $b] = dpv_sorteios($pdo, $sorteio, 2);
        $jogo = fn (array $em) => dpv_rateio($em, $mod['M'], ['1234'], 1, 1, 10.01, true);
        $r = br_repetir2(br_registrar($pdo, [$jogo([$a, $b]), $jogo([$b, $a])])['jb_id']);
        assertSameValue([true, [10.01, 10.01], []], [$r['ratear_extracoes'], array_column($r['itens'], 'valor_palpite'), $r['avisos']]);
    });
});

test('bilhete repetir formato 2: limite do valor de uma extração vem à parte, para o carrinho sem a divisão', function () {
    rn_com_sorteio(['M'], function (PDO $pdo, int $sorteio, array $mod) {
        $jb = br_registrar($pdo, [dpv_rateio(dpv_sorteios($pdo, $sorteio, 2), $mod['M'], ['1234'], 1, 5, 2.00, false)])['jb_id'];
        $anterior = $pdo->query("SELECT limite_palpite FROM cad_modalidade WHERE modalidade_id = {$mod['M']}")->fetchColumn();
        $limite = $pdo->prepare('UPDATE cad_modalidade SET limite_palpite = ? WHERE modalidade_id = ?');
        try {
            foreach (['3.00' => 1, '5.00' => 0] as $valor => $esperado) {
                $limite->execute([$valor, $mod['M']]);
                $r = br_repetir2($jb);
                assertSameValue([[], $esperado], [$r['avisos'], count($r['avisos_sem_divisao'])], (string) $valor);
            }
        } finally {
            $limite->execute([$anterior, $mod['M']]);
        }
    });
});

test('bilhete repetir formato 2: bilhete misto continua misto quando a aposta não dividida ficou inativa', function () {
    rn_com_sorteio(['M', 'C'], function (PDO $pdo, int $sorteio, array $mod) {
        $ids = dpv_sorteios($pdo, $sorteio, 2);
        $jb = br_registrar($pdo, [dpv_rateio($ids, $mod['M'], ['1234'], 1, 1, 10.00, true), bm_jogo($ids[0], $mod['C'], ['123'], 1, 1, 1.00, true)])['jb_id'];
        $pdo->exec("UPDATE cad_modalidade SET ativo = 'N' WHERE modalidade_id = {$mod['C']}");
        try {
            $r = br_repetir2($jb);
            assertSameValue([false, [5.0], 1], [$r['ratear_extracoes'], array_column($r['itens'], 'valor_palpite'), $r['ignorados']]);
        } finally {
            $pdo->exec("UPDATE cad_modalidade SET ativo = 'S' WHERE modalidade_id = {$mod['C']}");
        }
    });
});
