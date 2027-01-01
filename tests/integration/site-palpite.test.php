<?php

declare(strict_types=1);

/** Comunidade do site: perfil, palpite, prazos, pontos, feed e moderação. Usa sj_*, sc_*, eg_* e pn_auditoria(). */

const SV = ['class' => 'SitePalpiteRestService'];
const SV_CINCO = ['1234', '5678', '9012', '3456', '7890'];

/** Cenário de jogos com a comunidade aberta. */
function sv_com_comunidade(callable $fn): void
{
    sj_com_jogos(function (SjCenario $s) use ($fn) {
        sp_parametro('comunidade_ativa', 'S');
        $fn($s);
    });
}

/** Conta com nome de palpiteiro: o login sem `sv_`, com `Px` na frente. */
function sv_palpiteiro(string $login): ScNavegador
{
    $n = sc_conta($login);
    $n->ok('criarPerfil', SV + ['nome' => sv_nome($login)]);
    return $n;
}

function sv_nome(string $login): string
{
    return 'Px' . substr($login, 3);
}

/** Publica pela regra, no instante dado. */
function sv_publicar(string $login, int $sorteio, array $milhares, ?DateTimeImmutable $agora = null, string $endereco = '10.0.0.1'): int
{
    $_SERVER['REMOTE_ADDR'] = $endereco;
    return SiteBanco::transacao(function (PDO $c) use ($login, $sorteio, $milhares, $agora): int {
        SiteConta::travar($c, sc_id($login));
        return Palpite::publicar($c, sc_id($login), $sorteio, $milhares, $agora ?? new DateTimeImmutable());
    });
}

function sv_excluir(string $login, int $id, DateTimeImmutable $agora): void
{
    SiteBanco::transacao(fn (PDO $c) => Palpite::excluir($c, sc_id($login), $id, $agora));
}

function sv_limite(int $sorteio): DateTimeImmutable
{
    return new DateTimeImmutable((string) fx_pdo()->query(
        "SELECT to_char(data_sorteio + hora_limite, 'YYYY-MM-DD HH24:MI:SS') || ' America/Sao_Paulo' FROM mov_sorteio JOIN cad_extracao USING (extracao_id) WHERE sorteio_id = {$sorteio}"
    )->fetchColumn());
}

test('pontuação: cada nível, o melhor vence, repetição só conta vezes, e a vaca fecha em 00', function () {
    $r = ['4827', '1364', '9050', '7788', '0200', '1111'];
    foreach ([
        ['4827', $r, ['milhar', 1, 1, 10]], ['1827', $r, ['centena', 1, 1, 5]], ['1327', $r, ['dezena', 1, 1, 2]], ['1328', $r, ['grupo', 1, 1, 1]],
        ['1111', $r, [null, null, 0, 0]], // só do 1º ao 5º
        ['5599', $r, ['grupo', 5, 1, 1]], ['5500', $r, ['dezena', 5, 1, 2]], ['5597', ['0000', '0100'], ['grupo', 1, 2, 1]], // vaca: 97, 98, 99 e 00
        ['1234', ['5234', '1234', '9934'], ['milhar', 2, 1, 10]], // milhar no 2º vence a centena do 1º
        ['1234', ['0034', '9234', '8234', '1134'], ['centena', 2, 2, 5]], ['1234', ['1234', '1234'], ['milhar', 1, 2, 10]],
        ['0012', ['12'], ['milhar', 1, 1, 10]], ['1234', [], [null, null, 0, 0]],
    ] as [$milhar, $premios, $esperado]) {
        assertSameValue($esperado, array_values(Pontuacao::milhar($milhar, $premios)), $milhar . ' em ' . implode(',', $premios));
    }
});

test('palpiteiro: nome válido, barrado, único, parecido com outro, diferente do usuário e definitivo', function () {
    foreach (['Ze', str_repeat('a', 21), 'José', '1abc', 'a b c', "ab\nc", 'abc<', null, 5] as $ruim) {
        assertThrows(fn () => Palpiteiro::nome($ruim), 'de 3 a 20');
    }
    foreach (['Admin', 'z00loo', 'Zoo_loo', 'suporte.1', 'C4ralho', 'ze_puta', 'P.u.t.a', 'puta99', 'Banca'] as $ruim) {
        assertThrows(fn () => Palpiteiro::nome($ruim), 'não é permitido');
    }
    foreach (['Ana', str_repeat('a', 20), 'Disputa', 'enviado7', 'Macaco.Velho', 'cuca'] as $bom) {
        assertSameValue($bom, Palpiteiro::nome($bom));
    }
    sv_com_comunidade(function () {
        $n = sc_conta('sv_nome');
        assertSameValue(null, $n->ok('perfil', SV));
        $n->recusa(422, 'diferente do usuário', 'criarPerfil', SV + ['nome' => 'SVnome']);
        $p = $n->ok('criarPerfil', SV + ['nome' => 'Joao.Silva']);
        assertSameValue(['Joao.Silva', true, 0, null], [$p['nome'], $p['proprio'], $p['palpites'], $p['semana']]);
        assertSameValue('Joao.Silva', $n->ok('criarPerfil', SV + ['nome' => 'Joao.Silva'])['nome'], 'reenvio');
        $n->recusa(422, 'definitivo', 'criarPerfil', SV + ['nome' => 'Outro']);
        $outro = sc_conta('sv_outro');
        foreach (['joao.silva', 'JoaoSilva', 'J0a0_S1lva'] as $igual) {
            $outro->recusa(422, 'já está em uso', 'criarPerfil', SV + ['nome' => $igual]);
        }
        $visto = json_encode((new ScNavegador())->ok('perfil', SV + ['palpiteiro' => 'joao.silva']));
        foreach (['sv_nome', '@', 'Pessoa', 'usuario', '98765'] as $dado) {
            assertTrue(!str_contains($visto, $dado), "{$dado} em {$visto}");
        }
        (new ScNavegador())->recusa(422, 'não encontrado', 'perfil', SV + ['palpiteiro' => 'sv_nome']);
    });
});

test('palpite: 5 milhares, um por sorteio, prazo no segundo exato, e só quem participa', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sc_conta('sv_pub');
        $sorteio = $s->sorteio();
        $n->recusa(422, 'nome de palpiteiro', 'publicar', SV + ['sorteio_id' => $sorteio, 'milhares' => SV_CINCO]);
        $n->ok('criarPerfil', SV + ['nome' => 'PxPub']);
        foreach ([null, 'x', [], array_slice(SV_CINCO, 1), [...SV_CINCO, '0000'], ['123', ...array_slice(SV_CINCO, 1)], ['5678', ...array_slice(SV_CINCO, 1)], [1234, ...array_slice(SV_CINCO, 1)], [['1234'], ...array_slice(SV_CINCO, 1)]] as $ruim) {
            $n->recusa(422, '5 milhares diferentes', 'publicar', SV + ['sorteio_id' => $sorteio, 'milhares' => $ruim]);
        }
        foreach ([$s->sorteio(2), 999999999] as $ruim) {
            $n->recusa(422, 'não recebe mais palpites', 'publicar', SV + ['sorteio_id' => $ruim, 'milhares' => SV_CINCO]);
        }
        $n->recusa(422, 'Escolha o sorteio', 'publicar', SV + ['sorteio_id' => (string) $sorteio, 'milhares' => SV_CINCO]);

        // Trinta minutos antes ainda vale; um segundo depois, não.
        $limite = sv_limite($sorteio)->modify('-30 minutes');
        assertThrows(fn () => sv_publicar('sv_pub', $sorteio, SV_CINCO, $limite->modify('+1 second')), 'não recebe mais palpites');
        $id = sv_publicar('sv_pub', $sorteio, SV_CINCO, $limite);
        assertSameValue($id, sv_publicar('sv_pub', $sorteio, array_reverse(SV_CINCO), $limite), 'o mesmo palpite, repetido, é o mesmo');
        assertThrows(fn () => sv_publicar('sv_pub', $sorteio, ['0000', ...array_slice(SV_CINCO, 1)], $limite), 'já publicou');

        $lista = array_column($n->ok('sorteios', SV), null, 'sorteio_id');
        assertSameValue([true, false], [$lista[$sorteio]['publicado'], $lista[$s->sorteio(1, 1)]['publicado']]);
        assertTrue(!isset($lista[$s->sorteio(2)]), 'só Jogo do Bicho');

        $outro = $s->sorteio(1, 1);
        sc_sql('sv_pub', "pausado_ate = now() + interval '1 day'");
        $n->recusa(422, 'em pausa', 'publicar', SV + ['sorteio_id' => $outro, 'milhares' => SV_CINCO]);
        sc_sql('sv_pub', 'pausado_ate = NULL');
        fx_pdo()->exec('UPDATE site.palpiteiro SET bloqueado_em = now() WHERE usuario_id = ' . sc_id('sv_pub'));
        $n->recusa(422, 'bloqueado', 'publicar', SV + ['sorteio_id' => $outro, 'milhares' => SV_CINCO]);
        fx_pdo()->exec('UPDATE site.palpiteiro SET bloqueado_em = NULL WHERE usuario_id = ' . sc_id('sv_pub'));
        sp_parametro('comunidade_ativa', 'N');
        foreach (['publicar' => ['sorteio_id' => $outro, 'milhares' => SV_CINCO], 'feed' => [], 'ranking' => [], 'perfil' => [], 'sorteios' => []] as $metodo => $dados) {
            $n->recusa(422, 'comunidade está fechada', $metodo, SV + $dados);
        }
        assertSameValue(false, $n->ok('info', ['class' => 'SiteStatusRestService'])['comunidade']);
        assertSameValue(1, (int) fx_pdo()->query('SELECT count(*) FROM site.palpite WHERE usuario_id = ' . sc_id('sv_pub'))->fetchColumn(), 'fechar mantém os dados');
    });
});

test('palpite: apagar em até 2 minutos, 3 por dia, só o próprio, e publicar de novo', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sv_palpiteiro('sv_apaga');
        sv_palpiteiro('sv_alheio');
        $sorteio = $s->sorteio(1, 2);
        $agora = new DateTimeImmutable('today 12:00', new DateTimeZone('America/Sao_Paulo'));
        $id = sv_publicar('sv_apaga', $sorteio, SV_CINCO, $agora);
        assertThrows(fn () => sv_excluir('sv_alheio', $id, $agora), 'não encontrado');
        assertThrows(fn () => sv_excluir('sv_apaga', $id, $agora->modify('+121 seconds')), 'até 2 minutos');
        sv_excluir('sv_apaga', $id, $agora->modify('+120 seconds'));
        sv_excluir('sv_apaga', $id, $agora->modify('+1 hour')); // repetir não é erro nem conta de novo
        foreach ([1, 2] as $i) {
            sv_excluir('sv_apaga', sv_publicar('sv_apaga', $sorteio, SV_CINCO, $agora), $agora);
        }
        $id = sv_publicar('sv_apaga', $sorteio, SV_CINCO, $agora);
        assertThrows(fn () => sv_excluir('sv_apaga', $id, $agora), 'já apagou 3');
        // Vira o dia em São Paulo, e não em UTC.
        $tarde = $agora->setTime(23, 59, 30);
        fx_pdo()->exec("UPDATE site.palpite SET criado_em = '{$tarde->format(DATE_ATOM)}' WHERE palpite_id = {$id}");
        assertThrows(fn () => sv_excluir('sv_apaga', $id, $tarde->modify('+29 seconds')), 'já apagou 3');
        sv_excluir('sv_apaga', $id, $tarde->modify('+30 seconds'));
        assertSameValue(0, count($n->ok('feed', SV)['itens']));
        $n->recusa(422, 'não encontrado', 'excluir', SV + ['id' => 'x']);
    });
});

test('palpite: seis envios simultâneos gravam um', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sv_palpiteiro('sv_simul');
        $sorteio = $s->sorteio();
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($n, $sorteio) {
            $iguais = sj_http($porta, $n, array_fill(0, 3, SV + ['method' => 'publicar', 'sorteio_id' => $sorteio, 'milhares' => SV_CINCO]));
            assertSameValue([200], array_values(array_unique(array_column($iguais, 0))), json_encode($iguais, JSON_UNESCAPED_UNICODE));
            assertSameValue(1, count(array_unique(array_column(array_column($iguais, 1), 'id'))));
        });
        $outra = sv_palpiteiro('sv_simul2');
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($outra, $sorteio) {
            $r = sj_http($porta, $outra, array_map(fn (int $i) => SV + ['method' => 'publicar', 'sorteio_id' => $sorteio, 'milhares' => ["000{$i}", ...array_slice(SV_CINCO, 1)]], range(1, 6)));
            assertSameValue([200 => 1, 422 => 5], array_replace([200 => 0, 422 => 0], array_count_values(array_column($r, 0))), json_encode($r, JSON_UNESCAPED_UNICODE));
        });
        assertSameValue(2, (int) fx_pdo()->query("SELECT count(*) FROM site.palpite WHERE sorteio_id = {$sorteio}")->fetchColumn());
    });
});

test('palpite: o resultado pontua uma vez, a correção refaz, e sorteio sem números não vale ponto', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sv_palpiteiro('sv_ponto');
        [$a, $b] = [$s->sorteio(), $s->sorteio(1, 1)];
        sv_publicar('sv_ponto', $a, ['4827', '1364', '0050', '9988', '1111'], sv_limite($a)->modify('-1 hour'));
        sv_publicar('sv_ponto', $b, SV_CINCO, sv_limite($b)->modify('-1 hour'));
        assertSameValue([null, null], array_column($n->ok('feed', SV)['itens'], 'pontos'));
        $s->lancar($a, SJ_CINCO);
        assertSameValue(['apurados' => 1, 'falhas' => 0], Pontuacao::rodar());
        assertSameValue(0, Pontuacao::rodar()['apurados'], 'repetir não faz nada');
        $ler = fn () => array_column($n->ok('feed', SV)['itens'], null, 'sorteio_id');
        $p = $ler()[$a];
        // 4827 e 1364: milhar. 0050: centena de 9050. 9988: dezena de 7788. 1111: nada.
        assertSameValue([27, true, ['milhar', 'milhar', 'centena', 'dezena', null], [1, 2, 3, 4, null]], [$p['pontos'], $p['realizado'], array_column($p['milhares'], 'nivel'), array_column($p['milhares'], 'colocacao')]);
        assertSameValue([10, 10, 5, 2, 0], array_column($p['milhares'], 'pontos'));
        assertSameValue(['posicao' => 1, 'pontos' => 27], SiteBanco::transacao(fn (PDO $c) => Ranking::posicao($c, Ranking::semana(sv_limite($a)), sc_id('sv_ponto'))));

        $s->lancar($a, '1111,1111,2222,2222,3333');
        Pontuacao::rodar();
        $p = $ler()[$a];
        assertSameValue([10, 2], [$p['pontos'], $p['milhares'][4]['vezes']], 'correção refaz, e a repetição não soma');
        // A banca reabre: o selo e os pontos saem até o novo resultado.
        fx_pdo()->exec("UPDATE public.mov_sorteio SET situacao = 'A' WHERE sorteio_id = {$a}");
        assertSameValue([1, 0], [Pontuacao::rodar()['apurados'], Pontuacao::rodar()['apurados']]);
        assertSameValue([null, null, 0], [$ler()[$a]['pontos'], $ler()[$a]['milhares'][4]['nivel'], $n->ok('perfil', SV)['pontos']]);
        $s->lancar($b, '');
        Pontuacao::rodar();
        assertSameValue([0, false], [$ler()[$b]['pontos'], $ler()[$b]['realizado']]);
    });
});

test('feed: filtros, páginas, curtir, seguir, denunciar, e perfil ou palpite escondido some', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $ana = sv_palpiteiro('sv_ana');
        $bia = sv_palpiteiro('sv_bia');
        $sorteio = $s->sorteio(1, 1);
        $a = sv_publicar('sv_ana', $sorteio, SV_CINCO);
        $b = sv_publicar('sv_bia', $sorteio, ['0001', '0002', '0003', '0004', '0005']);
        $visita = new ScNavegador();
        $ids = fn (ScNavegador $n, array $d = []) => array_column($n->ok('feed', SV + $d)['itens'], 'id');
        assertSameValue([$b, $a], $ids($visita));
        assertSameValue([true], [$bia->ok('curtir', SV + ['id' => $a, 'curtir' => true])['curtido']]);
        $bia->ok('curtir', SV + ['id' => $a, 'curtir' => true]);
        assertSameValue([$a, $b], $ids($visita, ['filtro' => 'em_alta']));
        $p = array_column($bia->ok('feed', SV)['itens'], null, 'id')[$a];
        assertSameValue([1, true, false, false], [$p['curtidas'], $p['curtido'], $p['proprio'], $p['pode_apagar']]);
        assertSameValue([false, true], [array_column($visita->ok('feed', SV)['itens'], null, 'id')[$a]['curtido'], array_column($ana->ok('feed', SV)['itens'], null, 'id')[$a]['pode_apagar']]);
        $bia->ok('curtir', SV + ['id' => $a, 'curtir' => false]);
        assertSameValue([$b, $a], $ids($visita, ['filtro' => 'em_alta']));

        $visita->recusa(422, 'Entre na sua conta', 'feed', SV + ['filtro' => 'seguindo']);
        assertSameValue([], $ids($bia, ['filtro' => 'seguindo']));
        $bia->ok('seguir', SV + ['palpiteiro' => 'pxana', 'seguir' => true]);
        assertSameValue([$a], $ids($bia, ['filtro' => 'seguindo']));
        assertSameValue([true, 1], [$bia->ok('perfil', SV + ['palpiteiro' => 'PxAna'])['seguido'], $ana->ok('perfil', SV)['seguidores']]);
        $bia->recusa(422, 'si mesmo', 'seguir', SV + ['palpiteiro' => 'Pxbia', 'seguir' => true]);
        assertSameValue([$b], $ids($visita, ['palpiteiro' => 'Pxbia']));
        assertSameValue([], $ids($visita, ['filtro' => 'acertaram']));
        foreach ([['filtro' => 'x'], ['depois' => '1']] as $ruim) {
            $visita->recusa(422, 'Filtro inválido', 'feed', SV + $ruim);
        }
        foreach (['curtir' => ['id' => $a, 'curtir' => 1], 'seguir' => ['palpiteiro' => 'Pxana']] as $metodo => $ruim) {
            $bia->recusa(422, 'Pedido inválido', $metodo, SV + $ruim);
        }
        $visita->recusa(401, 'Entre na sua conta', 'curtir', SV + ['id' => $a, 'curtir' => true]);
        $visita->acesso = 'vencido';
        $visita->recusa(401, 'Entre na sua conta', 'feed', SV);
        $visita->acesso = '';

        $bia->recusa(422, 'motivo', 'denunciar', SV + ['palpiteiro' => 'Pxana', 'motivo' => 'x']);
        $bia->ok('denunciar', SV + ['palpiteiro' => 'Pxana', 'motivo' => 'nome']);
        $bia->ok('denunciar', SV + ['palpiteiro' => 'Pxana', 'motivo' => 'fraude']);
        assertSameValue(1, (int) fx_pdo()->query('SELECT count(*) FROM site.denuncia')->fetchColumn(), 'uma aberta por pessoa e perfil');

        fx_pdo()->exec("UPDATE site.palpite SET oculto_em = now() WHERE palpite_id = {$b}");
        assertSameValue([$a], $ids($visita));
        $ana->recusa(422, 'não encontrado', 'curtir', SV + ['id' => $b, 'curtir' => true]);
        fx_pdo()->exec('UPDATE site.palpiteiro SET bloqueado_em = now() WHERE usuario_id = ' . sc_id('sv_ana'));
        assertSameValue([], $ids($visita));
        $visita->recusa(422, 'não encontrado', 'perfil', SV + ['palpiteiro' => 'Pxana']);
        assertSameValue(true, $ana->ok('perfil', SV)['bloqueado']);

        // Vinte por página, sem repetir nem pular.
        fx_pdo()->exec('UPDATE site.palpiteiro SET bloqueado_em = NULL');
        fx_pdo()->exec("INSERT INTO site.palpite (usuario_id, sorteio_id, assinatura, criado_em, excluido_em) SELECT usuario_id, sorteio_id, assinatura, criado_em, now() FROM site.palpite, generate_series(1, 5) WHERE palpite_id = {$a}");
        $todos = fx_pdo()->query('SELECT count(*) FROM site.palpite WHERE excluido_em IS NULL')->fetchColumn();
        assertSameValue([2, null], [(int) $todos, $visita->ok('feed', SV)['proxima']], 'apagado não aparece');
    });
});

test('feed: com 10 mil palpites, cada filtro responde em menos de 300 ms, e a pontuação do sorteio cheio em menos de 10 s', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sv_palpiteiro('sv_volume');
        $sorteio = $s->sorteio(1, 1);
        $pdo = fx_pdo();
        $pdo->exec("INSERT INTO site.usuario (login, email, nome, nascimento, senha_hash, aceite_em, confirmado_em)
                    SELECT 'svv' || i, 'svv' || i || '@sc.teste', 'Volume', '1990-01-01', 'x', now(), now() FROM generate_series(1, 10000) i");
        $pdo->exec("INSERT INTO site.palpiteiro (usuario_id, nome, chave) SELECT usuario_id, login, login FROM site.usuario WHERE login LIKE 'svv%'");
        $pdo->exec("INSERT INTO site.palpite (usuario_id, sorteio_id, assinatura, criado_em) SELECT usuario_id, {$sorteio}, '0', now() FROM site.palpiteiro WHERE nome LIKE 'svv%'");
        $pdo->exec("INSERT INTO site.palpite_milhar (palpite_id, ordem, milhar) SELECT palpite_id, o, lpad(((palpite_id * 7 + o * 1999) % 10000)::text, 4, '0') FROM site.palpite, generate_series(1, 5) o WHERE sorteio_id = {$sorteio}");
        $pdo->exec("INSERT INTO site.palpite_sorteio (sorteio_id) VALUES ({$sorteio}) ON CONFLICT DO NOTHING");
        $pdo->exec('INSERT INTO site.curtida (palpite_id, usuario_id) SELECT p.palpite_id, u.usuario_id FROM site.palpite p JOIN site.palpiteiro u ON (p.palpite_id + u.usuario_id) % 2500 = 0');
        $pdo->exec("INSERT INTO site.seguidor (usuario_id, seguido_id) SELECT " . sc_id('sv_volume') . ", usuario_id FROM site.palpiteiro WHERE nome LIKE 'svv%' AND usuario_id % 100 = 0");
        $pdo->exec('ANALYZE site.palpite; ANALYZE site.palpite_milhar; ANALYZE site.curtida; ANALYZE site.palpiteiro; ANALYZE site.usuario');
        $s->lancar($sorteio, SJ_CINCO);
        $inicio = hrtime(true);
        assertSameValue(['apurados' => 1, 'falhas' => 0], Pontuacao::rodar());
        $tempos = ['pontuar' => (int) ((hrtime(true) - $inicio) / 1e6)];
        assertTrue($tempos['pontuar'] < 10000, "pontuação em {$tempos['pontuar']} ms");
        foreach (Palpite::FILTROS as $filtro) {
            $n->chamar('feed', SV + ['filtro' => $filtro]); // aquece
            $f = $n->ok('feed', SV + ['filtro' => $filtro]);
            $tempos[$filtro] = (int) $n->ms;
            assertSameValue(20, count($f['itens']), $filtro);
            assertTrue($n->ms < 300, "{$filtro} em {$n->ms} ms");
        }
        $segunda = $n->ok('feed', SV + ['depois' => $n->ok('feed', SV)['proxima']]);
        assertSameValue([], array_intersect(array_column($segunda['itens'], 'id'), array_column($n->ok('feed', SV)['itens'], 'id')), 'páginas sem repetição');
        $r = $n->ok('ranking', SV + ['semana' => null]);
        $tempos['ranking'] = (int) $n->ms;
        assertTrue($n->ms < 500, "ranking em {$n->ms} ms");
        assertTrue(count($r['itens']) <= 50);
        fwrite(STDERR, 'feed com 10 mil palpites, em ms: ' . json_encode($tempos) . "\n");
    });
});

test('palpite: limite por hora, exportar leva a comunidade, e excluir a conta apaga perfil e palpites', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sv_palpiteiro('sv_sai');
        sv_publicar('sv_sai', $s->sorteio(1, 1), SV_CINCO);
        $e = $n->ok('exportar');
        assertSameValue(['Pxsai', 1, []], [$e['palpiteiro']['nome'], count($e['palpites']), $e['brindes']]);
        $codigo = 0;
        foreach (range(1, 31) as $i) {
            $codigo = $n->chamar('excluir', SV + ['id' => 0])[0];
        }
        assertSameValue(429, $codigo);
        $id = sc_id('sv_sai');
        $n->ok('excluir', ['senha' => SC_SENHA]);
        assertSameValue([0, 0], fx_pdo()->query("SELECT (SELECT count(*) FROM site.palpiteiro WHERE usuario_id = {$id}), (SELECT count(*) FROM site.palpite WHERE usuario_id = {$id})")->fetch(PDO::FETCH_NUM));
        (new ScNavegador())->recusa(422, 'não encontrado', 'perfil', SV + ['palpiteiro' => 'Pxsai']);
    });
});

test('comunidade: o papel do site não oculta, não troca nome, não bloqueia, não resolve denúncia nem muda ranking ou brinde', function () {
    foreach ([
        'UPDATE site.palpite SET oculto_em = NULL', "UPDATE site.palpiteiro SET nome = 'x'", 'UPDATE site.palpiteiro SET bloqueado_em = NULL', 'UPDATE site.denuncia SET resolvida_em = now()',
        "UPDATE site.ranking_semana SET situacao = 'premiado'", 'DELETE FROM site.ranking_semana', 'UPDATE site.brinde SET valor_centavos = 1', 'UPDATE site.brinde SET vence_em = now()', 'DELETE FROM site.brinde',
        'DELETE FROM site.palpite', 'UPDATE site.palpite_milhar SET milhar = milhar',
    ] as $sql) {
        ss_negado($sql);
    }
});

test('moderação: ocultar, trocar nome, bloquear e encerrar denúncias, só por operador, com motivo e auditoria', function () {
    sv_com_comunidade(fn (SjCenario $s) => eg_com_fixture(function (array $f) use ($s) {
        $n = sv_palpiteiro('sv_mod');
        $quem = sv_palpiteiro('sv_quem');
        $palpite = sv_publicar('sv_mod', $s->sorteio(1, 1), SV_CINCO);
        $quem->ok('denunciar', SV + ['palpiteiro' => 'Pxmod', 'motivo' => 'nome']);
        $id = sc_id('sv_mod');
        $acoes = [
            fn (string $m) => ModeracaoSite::ocultar($palpite, true, $m), fn (string $m) => ModeracaoSite::ocultar($palpite, false, $m),
            fn (string $m) => ModeracaoSite::trocarNome($id, 'NomeLimpo', $m), fn (string $m) => ModeracaoSite::bloquear($id, true, $m),
            fn (string $m) => ModeracaoSite::bloquear($id, false, $m), fn (string $m) => ModeracaoSite::encerrarDenuncias($id, $m),
        ];
        foreach ($acoes as $acao) {
            eg_como($f['usuarios'][0], fn () => assertThrows(fn () => $acao('x'), 'Só Master e Administrador'));
        }
        eg_como($f['admin'], function () use ($acoes, $n, $id, $f) {
            foreach ($acoes as $acao) {
                assertThrows(fn () => $acao('  '), 'motivo');
                $acao('Regra da casa');
                assertThrows(fn () => $acao('De novo'), '');
            }
            assertThrows(fn () => ModeracaoSite::trocarNome($id, 'Pxquem', 'x'), 'já está em uso');
            assertThrows(fn () => ModeracaoSite::trocarNome($id, 'Admin', 'x'), 'não é permitido');
            assertThrows(fn () => ModeracaoSite::trocarNome($id, 'SV.mod', 'x'), 'diferente do usuário');
            assertSameValue('NomeLimpo', $n->ok('perfil', SV)['nome']);
            foreach (['palpite_oculto', 'palpite_visivel', 'palpiteiro_nome', 'palpiteiro_bloqueado', 'palpiteiro_desbloqueado', 'denuncias_encerradas'] as $evento) {
                $a = pn_auditoria($evento)[0];
                assertSameValue([$f['admin'], $id, 'Regra da casa'], [$a['operador_id'], $a['usuario_id'], $a['motivo']], $evento);
            }
            assertSameValue(['Pxmod', 'NomeLimpo'], [pn_auditoria('palpiteiro_nome')[0]['antes'], pn_auditoria('palpiteiro_nome')[0]['depois']]);
        });
        eg_como($f['admin'], function () use ($id, $palpite) {
            // As mesmas ações pelo diálogo da tela: sem o token do formulário, nada muda.
            $verbo = $_SERVER['REQUEST_METHOD'] ?? null;
            $_SERVER['REQUEST_METHOD'] = 'POST';
            try {
                $dados = ['id' => $id, 'alvo' => $palpite, 'motivo' => 'Pela tela', 'nome' => 'NomeLimpo'];
                assertContainsText('Confirme a ação', eg_saida(fn () => SitePalpiteiroView::onConfirmar(['acao' => 'bloquear'] + $dados)));
                ModeracaoSite::trocarNome($id, 'Provisorio', 'x');
                foreach (['nome', 'bloquear', 'desbloquear', 'ocultar', 'mostrar'] as $acao) {
                    assertContainsText((string) $palpite, eg_saida(fn () => SitePalpiteiroView::onAbrir(['acao' => $acao] + $dados)));
                    assertContainsText('Registrado', eg_saida(fn () => SitePalpiteiroView::onConfirmar(['acao' => $acao, 'token' => OperadorSite::token()] + $dados)), $acao);
                }
                assertContainsText('não tem denúncia', eg_saida(fn () => SitePalpiteiroView::onConfirmar(['acao' => 'encerrar_denuncias', 'token' => OperadorSite::token()] + $dados)));
                assertSameValue('Pela tela', pn_auditoria('palpite_oculto')[0]['motivo']);
            } finally {
                $_SERVER['REQUEST_METHOD'] = $verbo;
            }
            assertContainsText('Perfil não encontrado', eg_saida(function () {
                $_GET = ['id' => 0];
                (new SitePalpiteiroView())->show();
            }));
            \Adianti\Registry\TSession::setValue('SiteComunidadeList_filtro', ['mostrar' => 'todos', 'busca' => 'nomel']);
            assertContainsText('NomeLimpo', tl_tela('SiteComunidadeList', [], fn ($p) => null));
            \Adianti\Registry\TSession::setValue('SiteComunidadeList_filtro', ['mostrar' => 'denunciados', 'busca' => '']);
            assertTrue(!str_contains(tl_tela('SiteComunidadeList', [], fn ($p) => null), 'NomeLimpo'));
            $html = tl_tela('SitePalpiteiroView', [], fn ($p) => $p->onVer(['id' => $id]));
            foreach (['NomeLimpo', '1234, 3456, 5678, 7890, 9012', 'Ocultar palpite', 'Nome ofensivo'] as $texto) {
                assertContainsText($texto, $html);
            }
        });
    }));
});

test('S43: tirar o dia da extração guarda o sorteio com palpite, e mudar a data leva apostas e palpites', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $pdo = fx_pdo();
        $n = sv_palpiteiro('sv_data');
        sw_creditar('sv_data', 1000);
        [$com, $apagado, $sem] = [$s->sorteio(1, 2), $s->sorteio(1, 3), $s->sorteio(1, 4)];
        $palpite = sv_publicar('sv_data', $com, SV_CINCO);
        sv_excluir('sv_data', sv_publicar('sv_data', $apagado, SV_CINCO), new DateTimeImmutable());
        $antes = vs_data_do_sorteio($pdo, $com);
        $dias = ['domingo', 'segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado'];
        $tirar = array_map(fn (int $id) => $dias[fx_dow(vs_data_do_sorteio($pdo, $id))] . " = 'N'", [$com, $apagado, $sem]);
        $pdo->exec('UPDATE cad_extracao SET ' . implode(', ', $tirar) . " WHERE extracao_id = {$s->extracao[1]}");
        $abertos = array_map('intval', array_column(fx_abertos($pdo, $s->extracao[1]), 'sorteio_id'));
        assertSameValue([true, false, false], array_map(fn (int $id) => in_array($id, $abertos, true), [$com, $apagado, $sem]), 'só o palpite que vale segura o sorteio');

        $aposta = sj_apostar($n, [$s->item('M', '1234', ['sorteio_id' => $com])])['id'];
        $depois = (new DateTime($antes))->modify('+20 days')->format('Y-m-d');
        assertContainsText('alterada com sucesso', vs_salvar_data($com, $depois));
        $visto = $n->ok('feed', SV)['itens'];
        assertSameValue([[$palpite, $com, $depois, true]], array_map(fn (array $p) => [$p['id'], $p['sorteio_id'], $p['data'], $p['aberto']], $visto));
        assertSameValue($depois, substr(array_column($n->ok('sorteios', SV), null, 'sorteio_id')[$com]['limite'], 0, 10), 'o prazo acompanha');
        $item = $n->ok('detalhe', SJ + ['id' => $aposta])['itens'][0];
        assertSameValue($depois, substr($item['limite'], 0, 10), 'a aposta acompanha');

        // O resultado do dia novo vale para os dois, na semana do dia novo.
        $s->lancar($com, '1234,1111,2222,3333,4444');
        Pontuacao::rodar();
        $posicao = fn (string $data) => SiteBanco::transacao(fn (PDO $c) => Ranking::posicao($c, Ranking::semana(new DateTimeImmutable("{$data} 12:00 America/Sao_Paulo")), sc_id('sv_data')));
        assertSameValue([null, 1], [$posicao($antes), $posicao($depois)['posicao'] ?? null]);
        assertSameValue('premiada', $n->ok('detalhe', SJ + ['id' => $aposta])['situacao']);
    });
});
