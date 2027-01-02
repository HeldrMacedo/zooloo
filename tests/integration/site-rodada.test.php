<?php

declare(strict_types=1);

/** Jogos gráficos do site: rodada, chave, segredo, corrida, parada, conferência e configuração no painel. Usa sc_*, sw_*, sj_*, pn_* e eg_*. */

const SR_JOGO = ['class' => 'SiteInstantaneoRestService'];

/** Todos os jogos ligados, com a configuração da migration; volta tudo no fim. */
function rd_com_jogos(callable $fn): void
{
    sw_com_carteira(function (object $ip, string $senha) use ($fn) {
        $antes = fx_pdo()->query('SELECT to_jsonb(j) FROM site.jogo j')->fetchAll(PDO::FETCH_COLUMN);
        fx_pdo()->exec('UPDATE site.jogo SET ativo = true');
        try {
            $fn($senha);
            assertSameValue([], CarteiraConferencia::conferir()['diferencas'], 'conferência antes da limpeza');
        } finally {
            sc_limpar();
            fx_pdo()->exec('DELETE FROM site.jogo');
            foreach ($antes as $linha) {
                fx_pdo()->prepare('INSERT INTO site.jogo SELECT * FROM jsonb_populate_record(NULL::site.jogo, ?::jsonb)')->execute([$linha]);
            }
        }
    });
}

function rd_versao(string $jogo): int
{
    return (int) fx_pdo()->query("SELECT versao FROM site.jogo WHERE jogo = '{$jogo}'")->fetchColumn();
}

function rd_pedido(string $jogo, array $entrada, int $centavos = 100, ?string $chave = null): array
{
    return SR_JOGO + ['method' => 'jogar', 'jogo' => $jogo, 'entrada' => $entrada, 'aposta_centavos' => $centavos, 'versao' => rd_versao($jogo), 'chave' => $chave ?? bin2hex(random_bytes(16))];
}

/** Conexão à parte, para segurar trava. */
function rd_conexao(): PDO
{
    $cfg = require dirname(__DIR__, 2) . '/app/config/teste.php';
    return new PDO("pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']}", $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function rd_cartas(string $modalidade, array $palpites, int $ate = 1): array
{
    return ['modalidade' => $modalidade, 'palpites' => $palpites, 'premio_inicial' => 1, 'premio_final' => $ate];
}

/** Foguetinho aberto: 5% das rodadas explodem na largada e já voltam encerradas. */
function rd_foguete(ScNavegador $n, ?int $parada = null, int $centavos = 1000): array
{
    do {
        $r = $n->ok('jogar', rd_pedido('foguetinho', ['parada' => $parada], $centavos));
    } while ($r['situacao'] === 'encerrada');
    return $r;
}

function rd_segredo(int $id): array
{
    return json_decode((string) fx_pdo()->query("SELECT segredo FROM site.rodada WHERE rodada_id = {$id}")->fetchColumn(), true);
}

/** Troca o sorteio e a hora de uma rodada aberta, como dono do banco. */
function rd_forjar(int $id, array $segredo, int $msAtras = 0): void
{
    fx_pdo()->prepare("UPDATE site.rodada SET segredo = ?, criado_em = clock_timestamp() - ? * interval '1 millisecond' WHERE rodada_id = ?")->execute([json_encode($segredo), $msAtras, $id]);
}

test('rodada: roleta debita uma vez, paga pelo sorteio gravado e a mesma chave devolve a mesma rodada', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rd1', 10000);
        [$apostado, $ganho, $ids] = [0, 0, []];
        for ($i = 0; $i < 40; $i++) {
            $chave = bin2hex(random_bytes(16));
            $p = rd_pedido('roleta', ['bichos' => [7]], 101, $chave);
            $r = $n->ok('jogar', $p);
            $saiu = rd_segredo($r['id'])['bichos'];
            assertSameValue(['encerrada', $saiu, $saiu === [7] ? 2398 : 0], [$r['situacao'], $r['resultado']['bichos'], $r['premio_centavos']]);
            assertSameValue($r, $n->ok('jogar', $p), 'reenvio');
            [$apostado, $ganho, $ids[]] = [$apostado + 101, $ganho + $r['premio_centavos'], $r['id']];
        }
        $n->recusa(422, 'outros dados', 'jogar', rd_pedido('roleta', ['bichos' => [8]], 101, $chave));
        assertSameValue([10000 - $apostado + $ganho, 0], sw_saldo('sc_rd1'));
        $h = $n->ok('historico', SR_JOGO + ['jogo' => 'roleta']);
        assertSameValue([20, array_reverse(array_slice($ids, 20))], [count($h['itens']), array_column($h['itens'], 'id')]);
        $h2 = $n->ok('historico', SR_JOGO + ['jogo' => 'roleta', 'depois' => $h['proxima']]);
        assertSameValue([array_reverse(array_slice($ids, 0, 20)), null], [array_column($h2['itens'], 'id'), $h2['proxima']]);
        $n->recusa(422, 'Filtro', 'historico', SR_JOGO + ['jogo' => 'roleta', 'depois' => '1']);
        assertSameValue([], sj_conta('sc_rd1x', 0)->ok('historico', SR_JOGO + ['jogo' => 'roleta'])['itens']);
    });
});

test('rodada: cada jogo imediato paga o que o sorteio gravado manda', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rd2', 100000);
        foreach (['mega' => ['bichos' => [1, 2]], 'grafico' => ['bichos' => [3]], 'raspadinha' => []] as $jogo => $entrada) {
            for ($i = 0; $i < 10; $i++) {
                $r = $n->ok('jogar', rd_pedido($jogo, $entrada, 200));
                $regra = json_decode((string) fx_pdo()->query("SELECT regra FROM site.jogo WHERE jogo = '{$jogo}'")->fetchColumn(), true);
                $m = Jogos::de($jogo)->multiplicador($entrada, rd_segredo($r['id']), $regra, 9500);
                assertSameValue([$m * 2, 'encerrada', rd_segredo($r['id'])], [$r['premio_centavos'], $r['situacao'], $r['resultado']], $jogo);
            }
        }
    });
});

test('cartas: a aposta se divide entre palpites e prêmios, e cada carta premiada paga a parte dela, com um corte só', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rdq', 1000000);
        $grupos = array_map(fn (int $g) => sprintf('%02d', $g), range(1, 7));
        $pagas = 0;
        for ($i = 0; $i < 25; $i++) {
            $r = $n->ok('jogar', rd_pedido('cartas', rd_cartas('grupo', $grupos, 5), 3333));
            $cartas = rd_segredo($r['id'])['cartas'];
            $acertos = count(array_filter($cartas, fn (array $c) => $c['grupo'] <= 7));
            // 35 partes de R$ 0,952...: o centavo é cortado no total, não em cada uma.
            assertSameValue([intdiv(3333 * 2375 * $acertos, 3500), $acertos], [$r['premio_centavos'], count(array_filter(array_column($r['resultado']['cartas'], 'premiada')))]);
            assertSameValue($cartas, $r['resultado']['cartas']);
            $pagas += $acertos;
        }
        assertTrue($pagas > 0, 'em 125 cartas com 28% de chance, alguma ganha');
        // O teto vale por carta: cinco prêmios aceitam cinco vezes a aposta de um.
        $n->recusa(422, 'a R$ 5,26', 'jogar', rd_pedido('cartas', rd_cartas('milhar', ['1234'], 5), 527));
        $n->ok('jogar', rd_pedido('cartas', rd_cartas('milhar', ['1234'], 5), 526));
        fx_pdo()->exec("UPDATE site.jogo SET premio_maximo_centavos = 950000 WHERE jogo = 'cartas'");
        $n->ok('jogar', rd_pedido('cartas', rd_cartas('milhar', ['1234'], 3), 300)); // R$ 9.500,00 por carta, no teto exato
        $n->recusa(422, 'a R$ 3,00', 'jogar', rd_pedido('cartas', rd_cartas('milhar', ['1234'], 3), 301));
        $n->recusa(422, 'do 1º ao 5º', 'jogar', rd_pedido('cartas', rd_cartas('milhar', ['1234'], 6)));
    });
});

test('rodada: recusa jogo desligado, versão velha, valor fora do limite, saldo curto, pausa e site fechado, sem gravar', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rd3', 1000);
        $recusa = fn (string $texto, array $p, int $http = 422) => $n->recusa($http, $texto, 'jogar', $p);
        $recusa('Escolha um bicho', rd_pedido('roleta', []));
        $recusa('R$ 1,00 a R$ 50,00', rd_pedido('roleta', ['bichos' => [1]], 99));
        $recusa('R$ 1,00 a R$ 50,00', rd_pedido('roleta', ['bichos' => [1]], 5001));
        $recusa('a R$ 1,05', rd_pedido('cartas', rd_cartas('milhar', ['1234']), 106));
        $recusa('a R$ 0,19', rd_pedido('grafico', ['bichos' => [1, 2, 3, 4, 5]], 20));
        $recusa('valores da cartela', rd_pedido('raspadinha', [], 300));
        $recusa('valor válido', ['aposta_centavos' => '100'] + rd_pedido('roleta', ['bichos' => [1]]));
        $recusa('Saldo insuficiente', rd_pedido('roleta', ['bichos' => [1]], 1001));
        $recusa('chances deste jogo mudaram', ['versao' => 0] + rd_pedido('roleta', ['bichos' => [1]]), 409);
        $recusa('Jogo não encontrado', ['jogo' => 'x'] + rd_pedido('roleta', ['bichos' => [1]]));
        $recusa('Jogo não encontrado', ['jogo' => ['roleta']] + rd_pedido('roleta', ['bichos' => [1]]));
        $recusa('Pedido inválido', ['chave' => 'x'] + rd_pedido('roleta', ['bichos' => [1]]));
        fx_pdo()->exec("UPDATE site.jogo SET ativo = false WHERE jogo = 'roleta'");
        $recusa('não está disponível', rd_pedido('roleta', ['bichos' => [1]]));
        assertTrue(!in_array('roleta', array_column(SiteInstantaneoRestService::catalogo([]), 'jogo'), true), 'desligado sai do catálogo');
        sc_sql('sc_rd3', "pausado_ate = now() + interval '1 day'");
        $recusa('em pausa', rd_pedido('mega', ['bichos' => [1]]));
        sc_sql('sc_rd3', 'pausado_ate = NULL');
        sp_parametro('site_aberto', 'N');
        $recusa(SiteConta::FECHADO, rd_pedido('mega', ['bichos' => [1]]));
        sp_parametro('site_aberto', 'S');
        assertSameValue([0, [1000, 0]], [(int) fx_pdo()->query('SELECT count(*) FROM site.rodada WHERE usuario_id = ' . sc_id('sc_rd3'))->fetchColumn(), sw_saldo('sc_rd3')]);
    });
});

test('minado: o segredo não sai antes do fim; abrir, repetir, parar, perder e retomar', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rd4', 10000);
        $r = $n->ok('jogar', rd_pedido('minado', ['bombas' => 3], 1000));
        assertSameValue(['aberta', null, 3], [$r['situacao'], $r['resultado'], count(rd_segredo($r['id'])['bombas'])]);
        rd_forjar($r['id'], ['bombas' => [23, 24, 25]]);
        $n->recusa(422, 'pelo menos uma casa', 'parar', SR_JOGO + ['id' => $r['id']]);
        $n->recusa(422, 'casa do tabuleiro', 'abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 26]);
        $n->recusa(422, 'rodada em andamento', 'jogar', rd_pedido('minado', ['bombas' => 3], 1000));
        $aberta = $n->ok('atual', SR_JOGO + ['jogo' => 'minado']);
        assertSameValue([$r['id'], null, 0], [$aberta['id'], $aberta['resultado'], $aberta['andamento']['multiplicador']]);
        $a = $n->ok('abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 1]);
        assertSameValue($a['passos'], $n->ok('abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 1])['passos'], 'a mesma casa de novo');
        assertSameValue(['aberta', 1.07, 1070, null], [$a['situacao'], $a['andamento']['multiplicador'], $a['andamento']['premio_centavos'], $a['resultado']]);
        // Quem escolheu sem ver a casa 1 aberta (outra aba, resposta perdida) recebe a rodada como está: a chance já era outra.
        assertSameValue([1], $n->ok('abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 2, 'abertas' => 0])['passos']['casas'], 'escolha de tela atrasada não abre');
        assertSameValue([1], $n->ok('abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 1, 'abertas' => 0])['passos']['casas']);
        $n->recusa(422, 'casa do tabuleiro', 'abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 2, 'abertas' => '1']);
        assertSameValue(null, $n->ok('exportar', ['class' => 'SiteContaRestService'])['rodadas'][0]['resultado'], 'os dados baixados não mostram as bombas');
        sj_conta('sc_rd4x', 0)->recusa(422, 'não encontrada', 'abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 2]);
        // Desligar o jogo ou fechar o site deixa terminar a aberta.
        fx_pdo()->exec("UPDATE site.jogo SET ativo = false, retorno = 5000, versao = versao + 1 WHERE jogo = 'minado'");
        sp_parametro('site_aberto', 'N');
        $fim = $n->ok('parar', SR_JOGO + ['id' => $r['id']]);
        assertSameValue(['encerrada', 1070, [23, 24, 25]], [$fim['situacao'], $fim['premio_centavos'], $fim['resultado']['bombas']]);
        assertSameValue($fim, $n->ok('parar', SR_JOGO + ['id' => $r['id']]), 'parar de novo não paga de novo');
        assertSameValue($fim, $n->ok('abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 2]), 'encerrada não muda');
        assertSameValue([10070, 0], sw_saldo('sc_rd4'));
        assertSameValue(null, $n->ok('atual', SR_JOGO + ['jogo' => 'minado']));
        sp_parametro('site_aberto', 'S');
        fx_pdo()->exec("UPDATE site.jogo SET ativo = true, retorno = 9500 WHERE jogo = 'minado'");

        $r = $n->ok('jogar', rd_pedido('minado', ['bombas' => 3], 1000));
        rd_forjar($r['id'], ['bombas' => [1, 2, 3]]);
        $p = $n->ok('abrir', SR_JOGO + ['id' => $r['id'], 'casa' => 2, 'abertas' => 0]);
        assertSameValue(['encerrada', 0, [1, 2, 3]], [$p['situacao'], $p['premio_centavos'], $p['resultado']['bombas']]);
    });
});

test('rodada: o papel do site não troca sorteio, regra nem configuração, e rodada encerrada não muda', function () {
    foreach (["UPDATE site.rodada SET segredo = '{}'", "UPDATE site.rodada SET regra = '{}'", 'UPDATE site.rodada SET aposta_centavos = 1', 'DELETE FROM site.rodada', 'UPDATE site.jogo SET retorno = 9900'] as $sql) {
        ss_negado($sql);
    }
    rd_com_jogos(function () {
        $id = sj_conta('sc_rd5', 1000)->ok('jogar', rd_pedido('roleta', ['bichos' => [1]]))['id'];
        assertThrows(fn () => fx_pdo()->exec("UPDATE site.rodada SET premio_centavos = 1 WHERE rodada_id = {$id}"), 'rodada encerrada não muda');
    });
});

test('foguetinho: vale a hora em que o pedido chegou; explode, para sozinho e é encerrado sem ninguém olhar', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rd6', 100000);
        $nova = function (int $explosao, int $ms, ?int $parada = null, int $centavos = 1000) use ($n): int {
            $r = rd_foguete($n, $parada, $centavos);
            assertSameValue(['aberta', null, false], [$r['situacao'], $r['resultado'], str_contains((string) json_encode($r), 'explosao')], 'o ponto não sai antes do fim');
            rd_forjar($r['id'], ['explosao' => $explosao], $ms);
            return $r['id'];
        };
        $parar = fn (int $id) => $n->ok('parar', SR_JOGO + ['id' => $id]);
        $r = $parar($nova(100000, 7000));
        assertTrue($r['multiplicador'] >= 2.0 && $r['multiplicador'] < 2.2, (string) $r['multiplicador']);
        assertSameValue((int) round(1000 * $r['multiplicador']), $r['premio_centavos']);
        assertSameValue(0, $parar($nova(199, 7000))['premio_centavos']);
        assertSameValue(1500, $parar($nova(199, 60000, 150))['premio_centavos'], 'a parada automática veio antes');

        // Quem só consulta não dá a rodada por perdida nos primeiros 300 ms depois da explosão.
        $ms = 7000;
        $id = $nova(200, $ms + 60);
        assertSameValue('aberta', $n->ok('atual', SR_JOGO + ['id' => $id])['situacao']);
        rd_forjar($id, ['explosao' => 200], $ms + 400);
        $fim = $n->ok('atual', SR_JOGO + ['id' => $id]);
        assertSameValue(['encerrada', 0, 200], [$fim['situacao'], $fim['premio_centavos'], $fim['resultado']['explosao']]);

        // Teto de R$ 10.000,00 com R$ 50,00: para em 200x.
        $id = $nova(10_000_000, 7000 * 9, null, 5000);
        $teto = $n->ok('atual', SR_JOGO + ['id' => $id]);
        assertSameValue([200, 1000000], [$teto['multiplicador'], $teto['premio_centavos']]);

        $id = $nova(100000, 20000, 300);
        $saldo = sw_saldo('sc_rd6')[0];
        assertSameValue(['encerradas' => 1, 'falhas' => 0], Rodada::encerrarVencidas());
        assertSameValue($saldo + 3000, sw_saldo('sc_rd6')[0]);
        assertSameValue(['encerradas' => 0, 'falhas' => 0], Rodada::encerrarVencidas());
        // Abandonada e já explodida não impede a próxima.
        $nova(150, 60000);
        $parar($nova(100000, 1000));
    });
});

test('foguetinho: parada que esperou a trava vale pela hora em que chegou', function () {
    rd_com_jogos(function (string $senha) {
        $n = sj_conta('sc_rd7', 10000);
        $id = rd_foguete($n)['id'];
        seg_com_servidor(sj_ambiente($senha), function ($pedir, $porta) use ($n, $id) {
            $trava = rd_conexao();
            $trava->beginTransaction();
            $trava->exec('SELECT 1 FROM site.usuario WHERE usuario_id = ' . sc_id('sc_rd7') . ' FOR UPDATE');
            // Explode 2 s depois do pedido; a trava só solta depois disso.
            rd_forjar($id, ['explosao' => JogoFoguetinho::valor(9000, ['dobra_ms' => 7000])], 7000);
            [$r] = sj_http($porta, $n, [SR_JOGO + ['method' => 'parar', 'id' => $id]], $trava, function () use ($trava) {
                usleep(2_600_000);
                $trava->rollBack();
            });
            assertSameValue(200, $r[0]);
            assertTrue($r[1]['premio_centavos'] >= 2000 && $r[1]['premio_centavos'] < 2440, json_encode($r[1]));
        });
    });
});

test('foguetinho: consulta que pegou a trava antes não derruba a parada que chegou a tempo', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rdc', 10000);
        $id = rd_foguete($n)['id'];
        rd_forjar($id, ['explosao' => 250], 7000); // explode em cerca de 9,2 s
        Rodada::anotarParada(sc_id('sc_rdc'), $id);
        Rodada::anotarParada(sc_id('sc_rdc') + 1, $id);
        fx_pdo()->exec("UPDATE site.rodada SET criado_em = criado_em - interval '60 seconds' WHERE rodada_id = {$id}");
        fx_pdo()->exec("UPDATE site.rodada_parada SET chegou_em = chegou_em - interval '60 seconds' WHERE rodada_id = {$id}");
        $r = $n->ok('atual', SR_JOGO + ['id' => $id]); // um minuto depois da explosão, sem que `parar` tenha conseguido a trava
        assertTrue($r['situacao'] === 'encerrada' && $r['premio_centavos'] >= 2000 && $r['premio_centavos'] < 2200, json_encode($r));
        assertSameValue($r, $n->ok('parar', SR_JOGO + ['id' => $id]));
        $outra = rd_foguete($n)['id'];
        rd_forjar($outra, ['explosao' => 100000]);
        Rodada::anotarParada(sc_id('sc_rdc') + 1, $outra);
        assertSameValue('aberta', $n->ok('atual', SR_JOGO + ['id' => $outra])['situacao'], 'ninguém para a rodada de outra pessoa');
        $n->ok('parar', SR_JOGO + ['id' => $outra]);
    });
});

test('foguetinho: quem encerra espera a parada que ainda está sendo gravada', function () {
    rd_com_jogos(function (string $senha) {
        $n = sj_conta('sc_rdg', 10000);
        $id = rd_foguete($n)['id'];
        rd_forjar($id, ['explosao' => 250], 7000);
        seg_com_servidor(sj_ambiente($senha), function ($pedir, $porta) use ($n, $id) {
            $anota = rd_conexao();
            $anota->beginTransaction();
            $anota->query("SELECT pg_advisory_xact_lock(hashtextextended('site.rodada_parada:' || {$id}::bigint, 0))");
            $anota->exec("INSERT INTO site.rodada_parada (rodada_id) VALUES ({$id})");
            [$r] = sj_http($porta, $n, [SR_JOGO + ['method' => 'atual', 'id' => $id]], $anota, function () use ($anota) {
                usleep(3_000_000); // a explosão passa antes da confirmação
                $anota->commit();
            });
            assertTrue($r[0] === 200 && $r[1]['situacao'] === 'encerrada' && $r[1]['premio_centavos'] >= 2000, json_encode($r));
        });
    });
});

test('rodada: consulta pela chave diz se gravou, sem jogar', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rdk', 1000);
        $chave = bin2hex(random_bytes(16));
        assertSameValue(null, $n->ok('atual', SR_JOGO + ['chave' => $chave]));
        $r = $n->ok('jogar', rd_pedido('roleta', ['bichos' => [1]], 100, $chave));
        assertSameValue($r, $n->ok('atual', SR_JOGO + ['chave' => $chave]));
        assertSameValue(null, sj_conta('sc_rdkx', 0)->ok('atual', SR_JOGO + ['chave' => $chave]));
        $n->recusa(422, 'Pedido inválido', 'atual', SR_JOGO + ['chave' => 'x']);
    });
});

test('rodada: envios simultâneos com a mesma chave gravam uma, e com chaves diferentes no minado também', function () {
    rd_com_jogos(function (string $senha) {
        $n = sj_conta('sc_rd8', 10000);
        seg_com_servidor(sj_ambiente($senha), function ($pedir, $porta) use ($n) {
            $p = rd_pedido('roleta', ['bichos' => [4]], 1000);
            $r = sj_http($porta, $n, array_fill(0, 6, $p));
            assertSameValue([200, 1], [max(array_column($r, 0)), count(array_unique(array_column(array_column($r, 1), 'id')))]);
            $r = sj_http($porta, $n, array_map(fn () => rd_pedido('minado', ['bombas' => 3], 1000), range(1, 6)));
            assertSameValue([200 => 1, 422 => 5], array_replace([200 => 0, 422 => 0], array_count_values(array_column($r, 0))));
            $id = array_values(array_filter($r, fn ($x) => $x[0] === 200))[0][1]['id'];
            rd_forjar($id, ['bombas' => [23, 24, 25]]);
            sj_http($porta, $n, array_map(fn (int $c) => SR_JOGO + ['method' => 'abrir', 'id' => $id, 'casa' => $c], range(1, 6)));
            $r = sj_http($porta, $n, array_fill(0, 6, SR_JOGO + ['method' => 'parar', 'id' => $id]));
            assertSameValue([JogoMinado::valor(3, 6, 9500) * 10], array_values(array_unique(array_column(array_column($r, 1), 'premio_centavos'))));
            assertSameValue(2, (int) fx_pdo()->query('SELECT count(*) FROM site.rodada WHERE usuario_id = ' . sc_id('sc_rd8'))->fetchColumn());
        });
    });
});

test('conta: com rodada aberta não dá para excluir', function () {
    rd_com_jogos(function () {
        $n = sj_conta('sc_rd9', 100);
        $n->ok('jogar', rd_pedido('minado', ['bombas' => 3]));
        $n->recusa(422, 'rodada em andamento', 'excluir', ['class' => 'SiteContaRestService', 'senha' => SC_SENHA]);
    });
});

test('catálogo dos jogos: público, com chance, retorno e limite por opção vindos do servidor', function () {
    rd_com_jogos(function () {
        $c = array_column(SiteInstantaneoRestService::catalogo([]), null, 'jogo');
        assertSameValue(array_keys(Jogos::NOMES), array_keys($c));
        assertSameValue('{"id":"1","nome":"1 bicho","chance":4,"multiplicador":23.75,"retorno":95,"maximo_centavos":5000}', json_encode($c['roleta']['opcoes'][0]));
        assertSameValue([94.56, 94.82, 94.98], array_column($c['mega']['opcoes'], 'retorno'));
        assertSameValue([95.0, 95.0, 94.56, 95.0], [$c['roleta']['retorno'], $c['raspadinha']['retorno'], $c['mega']['retorno'], $c['foguetinho']['retorno']], 'o da pior escolha');
        assertSameValue([105, 1052, 5000, 5000], array_column($c['cartas']['opcoes'], 'maximo_centavos'));
    });
});

test('jogos no painel: muda a chance e a versão, audita antigo e novo, e recusa o que não fecha', function () {
    rd_com_jogos(function () {
        eg_com_fixture(function (array $f) {
            $metodo = $_SERVER['REQUEST_METHOD'] ?? null;
            $_SERVER['REQUEST_METHOD'] = 'POST';
            try {
                $um = fn (string $jogo) => SiteBanco::painel(fn (PDO $c) => JogoConfig::um($c, $jogo));
                eg_como($f['admin'], function () use ($um, $f) {
                    $post = fn (string $jogo) => SiteJogoForm::paraTela($um($jogo)) + ['token' => OperadorSite::token()];
                    $salvar = fn (string $jogo, array $troca) => eg_post('SiteJogoForm', $troca + $post($jogo));
                    foreach (array_keys(Jogos::NOMES) as $jogo) {
                        $v = $um($jogo);
                        assertContainsText('salvo', $salvar($jogo, []), $jogo);
                        assertSameValue($v, $um($jogo), "{$jogo}: salvar sem mudar não cria versão");
                        assertContainsText('Chances', tl_tela('SiteJogoForm', [], fn ($t) => $t->onEditar(['jogo' => $jogo])), $jogo);
                    }
                    $v = rd_versao('roleta');
                    $salvar('roleta', ['retorno' => '90,00', 'maximo' => '20,00']);
                    assertSameValue([9000, 2000, $v + 1], [$um('roleta')['retorno'], $um('roleta')['maximo_centavos'], rd_versao('roleta')]);
                    $c = array_column(SiteInstantaneoRestService::catalogo([]), null, 'jogo')['roleta'];
                    assertSameValue([22.5, 90.0, $v + 1], [$c['opcoes'][0]['multiplicador'], $c['retorno'], $c['versao']]);
                    $a = array_column(pn_auditoria('jogo'), null, 'alvo')['roleta: retorno, versão ' . ($v + 1)];
                    assertSameValue([$f['admin'], '9500', '9000'], [$a['operador_id'], $a['antes'], $a['depois']]);

                    $salvar('raspadinha', ['valores' => '1,00; 3,00', 'chance_5' => '0,0200']);
                    assertSameValue([[100, 300], 200, 100, 300], [$um('raspadinha')['regra']['valores'], $um('raspadinha')['regra']['premios'][4]['chance'], $um('raspadinha')['minimo_centavos'], $um('raspadinha')['maximo_centavos']]);
                    assertContainsText('salvo', $salvar('raspadinha', ['bicho_6' => '3', 'premio_6' => '2,00', 'chance_6' => '0,01', 'bicho_7' => '4', 'premio_7' => '3,00', 'chance_7' => '0,01', 'bicho_8' => '5', 'premio_8' => '4,00', 'chance_8' => '0,01']), 'a tabela cheia cabe na auditoria');
                    assertSameValue(8, count($um('raspadinha')['regra']['premios']));
                    $salvar('cartas', ['mod_milhar' => 'N', 'cartas' => '7', 'palpites_max' => '3']);
                    assertSameValue([['centena', 'dezena', 'grupo'], 7, 3], [$um('cartas')['regra']['modalidades'], $um('cartas')['regra']['cartas'], $um('cartas')['regra']['palpites_max']]);
                    $salvar('foguetinho', ['dobra_ms' => '5000']);
                    assertSameValue(5000, $um('foguetinho')['regra']['dobra_ms']);

                    foreach ([
                        ['roleta', ['retorno' => '49,99'], 'de 50% a 99%'], ['roleta', ['minimo' => '0,09'], 'mínimo começa'], ['roleta', ['premio_maximo' => '0,50'], 'Prêmio máximo'],
                        ['roleta', ['premio_maximo' => '20,00'], 'não aceita a aposta'], ['roleta', ['token' => 'x'], 'Confirme a ação'], ['roleta', ['versao' => '0'], 'mudou enquanto'],
                        ['roleta', ['retorno' => 'x'], 'valor válido'], ['roleta', ['ativo' => 'talvez'], 'Sim ou Não'], ['minado', ['bombas_min' => '1'], 'não mais que a aposta'], ['minado', ['bombas_max' => 'x'], 'Máximo de bombas'],
                        ['foguetinho', ['premio_maximo' => '1,00'], 'não aceita a aposta'], ['raspadinha', ['valores' => 'abc'], 'valor válido'], ['raspadinha', ['bicho_1' => '99'], 'Bicho do prêmio'], ['x', [], 'Jogo não encontrado'],
                    ] as [$jogo, $troca, $texto]) {
                        $antes = $jogo === 'x' ? null : $um($jogo);
                        assertContainsText($texto, $jogo === 'x' ? eg_post('SiteJogoForm', ['jogo' => 'x'] + $post('roleta')) : $salvar($jogo, $troca), $jogo . json_encode($troca));
                        assertSameValue($antes, $jogo === 'x' ? null : $um($jogo));
                    }
                    assertThrows(fn () => JogoConfig::salvar('roleta', ['regra' => ['sorteados' => 2, 'escolhas_max' => 1]] + array_intersect_key($um('roleta'), array_flip(['ativo', 'retorno', 'minimo_centavos', 'maximo_centavos', 'premio_maximo_centavos'])), rd_versao('roleta')), 'um bicho por giro');

                    sj_conta('sc_rdp', 1000)->ok('jogar', rd_pedido('roleta', ['bichos' => [1]]));
                    $lista = tl_tela('SiteJogoList', [], fn ($t) => $t->onReload([]));
                    foreach (array_values(Jogos::NOMES) as $nome) {
                        assertContainsText($nome, $lista);
                    }
                    assertContainsText('90,00%', $lista);
                });
            } finally {
                $_SERVER['REQUEST_METHOD'] = $metodo;
            }
        });
    });
});
