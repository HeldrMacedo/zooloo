<?php

declare(strict_types=1);

/** Ranking da semana: posição, empate, fechamento, prêmio, revisão e brinde na aposta. Usa sv_*, sj_*, sw_* e eg_*. */

const SB = ['class' => 'SiteBrindeRestService'];

/** Muda as datas para uma semana já vencida: devolve a segunda-feira e dois sorteios dela. @return array{string, int, int} */
function sr_semana(SjCenario $s, array $publicar): array
{
    $sorteios = [$s->sorteio(), $s->sorteio(1, 1)];
    foreach ($publicar as [$login, $qual, $milhares, $endereco]) {
        sv_publicar($login, $sorteios[$qual], $milhares, sv_limite($sorteios[$qual])->modify('-1 hour'), $endereco);
    }
    $semana = (new DateTimeImmutable(Ranking::semana(new DateTimeImmutable())))->modify('-14 days');
    foreach ($sorteios as $i => $id) {
        fx_pdo()->exec("UPDATE public.mov_sorteio SET data_sorteio = '{$semana->modify("+{$i} days")->format('Y-m-d')}' WHERE sorteio_id = {$id}");
    }
    return [$semana->format('Y-m-d'), ...$sorteios];
}

function sr_premios(array $premios): void
{
    foreach ([1, 2, 3] as $p) {
        [$tipo, $valor] = $premios[$p] ?? ['nenhum', 0];
        sp_parametro("premio_{$p}_tipo", $tipo);
        sp_parametro("premio_{$p}_valor", (string) $valor);
    }
}

/** @return array<string, array<string, mixed>> por login */
function sr_gravado(string $semana): array
{
    return fx_pdo()->query("SELECT u.login, r.posicao, r.pontos, r.premio_tipo, r.premio_centavos, r.situacao, r.ranking_id FROM site.ranking_semana r JOIN site.usuario u USING (usuario_id) WHERE semana = '{$semana}' ORDER BY posicao, login")
        ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

test('ranking: a semana vai de segunda 00h00 a domingo 23h59 e fecha na segunda seguinte, 12h00, em São Paulo', function () {
    $sp = fn (string $h) => new DateTimeImmutable("{$h} America/Sao_Paulo");
    assertSameValue('2026-12-28', Ranking::semana($sp('2026-12-28 00:00:00')));
    assertSameValue('2026-12-28', Ranking::semana($sp('2027-01-03 23:59:59')));
    assertSameValue('2026-12-21', Ranking::semana(new DateTimeImmutable('2026-12-28 02:59:59 UTC')), 'ainda domingo em São Paulo');
    assertSameValue('2027-01-04T12:00:00-03:00', Ranking::fechaEm('2026-12-28')->format(DATE_ATOM));
});

test('ranking: desempata por milhares e centenas, divide a posição, premia uma vez e não muda depois de fechado', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = [];
        foreach (['sv_r1', 'sv_r2', 'sv_r3', 'sv_r4', 'sv_r5'] as $i => $login) {
            $n[$login] = sv_palpiteiro($login);
        }
        // Resultado: 4827, 1364, 9050, 7788, 0241. 4444 dá 1, pelo grupo 11. r1: uma milhar, 11. r2 e r3: duas centenas, 11, empatados. r4: uma centena, 6. r5: nada.
        [$semana, $a, $b] = sr_semana($s, [
            ['sv_r1', 0, ['4827', '1111', '2222', '3333', '4444'], '10.0.0.1'], ['sv_r2', 0, ['1827', '9364', '2222', '3333', '4444'], '10.0.0.2'],
            ['sv_r3', 0, ['2827', '8364', '2222', '3333', '4444'], '10.0.0.3'], ['sv_r4', 0, ['3827', '1111', '2222', '3333', '4444'], '10.0.0.4'],
            ['sv_r5', 1, ['1111', '2222', '3333', '4444', '5555'], '10.0.0.5'],
        ]);
        sr_premios([1 => ['credito', 1500], 2 => ['milhar', 100], 3 => ['dezena', 200]]);
        $fecha = Ranking::fechaEm($semana);
        $s->lancar($a, SJ_CINCO);
        Pontuacao::rodar();
        assertSameValue([], Ranking::fechar($fecha->modify('-1 second'))['fechadas'], 'um segundo antes');
        assertSameValue(['fechadas' => [], 'esperando' => [$semana]], Ranking::fechar($fecha), 'falta resultado de um sorteio com palpite');
        assertSameValue([], sr_gravado($semana));
        // Os prêmios da semana são os do meio-dia: o que mudar na espera vale para a seguinte.
        sr_premios([1 => ['credito', 9999]]);
        assertSameValue([1500, 100, 200], array_column($n['sv_r1']->ok('ranking', SV + ['semana' => $semana])['premios'], 'valor_centavos'));

        // Sorteio que a banca reabriu não vale ponto enquanto não encerrar de novo.
        fx_pdo()->exec("UPDATE public.mov_sorteio SET situacao = 'A' WHERE sorteio_id = {$a}");
        assertSameValue([], $n['sv_r1']->ok('ranking', SV + ['semana' => $semana])['itens']);
        fx_pdo()->exec("UPDATE public.mov_sorteio SET situacao = 'F' WHERE sorteio_id = {$a}");

        // Correção antes do fechamento refaz pontos e posição.
        $s->lancar($a, '0000,0000,0000,0000,0000');
        Pontuacao::rodar();
        assertSameValue([], $n['sv_r1']->ok('ranking', SV + ['semana' => $semana])['itens']);
        $s->lancar($a, SJ_CINCO);
        $s->lancar($b, '9999,9999,9999,9999,9999');
        assertSameValue([$semana], Ranking::fechar($fecha)['esperando'], 'resultado lançado e ainda não pontuado');
        Pontuacao::rodar();
        $aberta = $n['sv_r1']->ok('ranking', SV + ['semana' => $semana]);
        assertSameValue([['Pxr1', 1, 11], ['Pxr2', 2, 11], ['Pxr3', 2, 11], ['Pxr4', 4, 6]], array_map(fn ($i) => [$i['nome'], $i['posicao'], $i['pontos']], $aberta['itens']));
        assertSameValue([false, 'credito', null], [$aberta['fechada'], $aberta['premios'][0]['tipo'], $aberta['meu']['premio']]);

        assertSameValue([$semana], Ranking::fechar($fecha)['fechadas']);
        assertSameValue([], Ranking::fechar($fecha)['fechadas']);
        $g = sr_gravado($semana);
        assertSameValue(['sv_r1' => [1, 'credito', 'premiado'], 'sv_r2' => [2, 'milhar', 'premiado'], 'sv_r3' => [2, 'milhar', 'premiado'], 'sv_r4' => [4, 'nenhum', 'sem_premio']],
            array_map(fn ($l) => [$l['posicao'], $l['premio_tipo'], $l['situacao']], $g));
        assertSameValue([1500, 0], sw_saldo('sv_r1'));
        assertSameValue([1, 1, 0], array_map(fn ($l) => count($n[$l]->ok('lista', SB)), ['sv_r2', 'sv_r3', 'sv_r4']));
        assertSameValue(['brinde', "/palpites/ranking?semana={$semana}"], [$n['sv_r1']->ok('lista', SN)[0]['tipo'], $n['sv_r1']->ok('lista', SN)[0]['destino']]);
        assertSameValue([], CarteiraConferencia::conferir()['diferencas']);

        // Depois de fechado, muda o histórico do palpite, e não o prêmio.
        $s->lancar($a, '0000,0000,0000,0000,0000');
        Pontuacao::rodar();
        Ranking::fechar($fecha);
        assertSameValue($g, sr_gravado($semana));
        $visto = $n['sv_r1']->ok('ranking', SV + ['semana' => $semana]);
        assertSameValue([true, 11, 'credito', 0], [$visto['fechada'], $visto['meu']['pontos'], $visto['meu']['premio']['tipo'], $n['sv_r1']->ok('perfil', SV)['pontos']]);
        assertTrue(!isset($visto['itens'][0]['premio']), 'o prêmio de cada um só ele vê');
        foreach (['2026-12-29', '2030-01-07', 'x', 5, '2026-02-30'] as $ruim) {
            $n['sv_r1']->recusa(422, 'Semana inválida', 'ranking', SV + ['semana' => $ruim]);
        }
    });
});

test('ranking: duas execuções ao mesmo tempo premiam uma', function () {
    sv_com_comunidade(function (SjCenario $s) {
        sv_palpiteiro('sv_dois');
        [$semana, $a] = sr_semana($s, [['sv_dois', 0, ['4827', '1111', '2222', '3333', '4444'], '10.0.0.1']]);
        sr_premios([1 => ['credito', 700]]);
        $s->lancar($a, SJ_CINCO);
        Pontuacao::rodar();
        // Outra conexão segura a trava: os processos se enfileiram e só um fecha.
        $segura = fd_outra_conexao();
        $segura->beginTransaction();
        $segura->exec('SELECT pg_advisory_xact_lock(20270102)');
        $procs = [];
        foreach (range(1, 4) as $i) {
            $codigo = "require 'init.php'; \\Adianti\\Database\\TConnection::setDatabaseInfo('site', ['user' => '" . SP_LOGIN . "', 'pass' => getenv('SV_SENHA')] + \\Adianti\\Database\\TConnection::getDatabaseInfo('site')); echo count(Ranking::fechar()['fechadas']);";
            $procs[] = [proc_open([PHP_BINARY, '-r', $codigo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $canos, dirname(__DIR__, 2), ['SV_SENHA' => $s->senha] + getenv()), $canos];
        }
        $prazo = time() + 20;
        while ((int) $segura->query("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted")->fetchColumn() < 4) {
            assertTrue(time() < $prazo, 'os quatro processos chegam à trava');
            usleep(50000);
        }
        $segura->commit();
        foreach ($procs as [$p, $canos]) {
            assertSameValue('', trim((string) stream_get_contents($canos[2])));
            proc_close($p);
        }
        assertSameValue([700, 0], sw_saldo('sv_dois'));
        assertSameValue(1, count(sr_gravado($semana)));
    });
});

test('ranking: correção de resultado e bloqueio de perfil no meio do fechamento não se cruzam com o prêmio', function () {
    sv_com_comunidade(function (SjCenario $s) {
        sv_palpiteiro('sv_corr');
        [$semana, $a] = sr_semana($s, [['sv_corr', 0, ['4827', '1111', '2222', '3333', '4444'], '10.0.0.1']]);
        sr_premios([1 => ['credito', 700]]);
        $s->lancar($a, SJ_CINCO);
        Pontuacao::rodar();
        $painel = fd_outra_conexao();
        $painel->exec("SET lock_timeout = '200ms'");
        SiteBanco::transacao(function (PDO $c) use ($semana, $a, $painel): void {
            assertSameValue([sc_id('sv_corr')], Ranking::fecharSemana($c, $semana, new DateTimeImmutable()));
            assertThrows(fn () => $painel->exec("SELECT 1 FROM public.mov_sorteio WHERE sorteio_id = {$a} FOR NO KEY UPDATE"), 'lock timeout');
            assertThrows(fn () => $painel->exec('SELECT 1 FROM site.usuario WHERE usuario_id = ' . sc_id('sv_corr') . ' FOR UPDATE'), 'lock timeout');
        });
        assertSameValue([700, 0], sw_saldo('sv_corr'));
    });
});

test('ranking: 5 contas iguais no mesmo endereço são sinalizadas, sem bloqueio, e o prêmio espera o painel', function () {
    sv_com_comunidade(fn (SjCenario $s) => eg_com_fixture(function (array $f) use ($s) {
        $iguais = ['4827', '1111', '2222', '3333', '4444'];
        $publicar = [];
        foreach (range(1, 5) as $i) {
            sv_palpiteiro("sv_c{$i}");
            $publicar[] = ["sv_c{$i}", 0, $i % 2 ? $iguais : array_reverse($iguais), '10.9.9.9'];
        }
        sv_palpiteiro('sv_longe'); // mesmo palpite, outro endereço
        $some = sv_palpiteiro('sv_some'); // publica igual ao sv_par e exclui a conta antes do fechamento
        sv_palpiteiro('sv_par');
        [$semana, $a] = sr_semana($s, [...$publicar, ['sv_longe', 0, $iguais, '10.1.1.1'], ['sv_some', 0, $iguais, '10.2.2.2'], ['sv_par', 0, $iguais, '10.2.2.2']]);
        $some->ok('excluir', ['senha' => SC_SENHA]);
        // Apagar e publicar de novo o mesmo palpite não tira o sinal.
        $antigo = (int) fx_pdo()->query('SELECT palpite_id FROM site.palpite WHERE usuario_id = ' . sc_id('sv_par'))->fetchColumn();
        fx_pdo()->exec("UPDATE public.mov_sorteio SET data_sorteio = data_sorteio + 28 WHERE sorteio_id = {$a}");
        $hora = sv_limite($a)->modify('-1 hour');
        fx_pdo()->exec("UPDATE site.palpite SET criado_em = '{$hora->format(DATE_ATOM)}' WHERE palpite_id = {$antigo}");
        sv_excluir('sv_par', $antigo, $hora);
        assertTrue($antigo !== sv_publicar('sv_par', $a, $iguais, $hora, '10.2.2.2'));
        fx_pdo()->exec("UPDATE public.mov_sorteio SET data_sorteio = data_sorteio - 28 WHERE sorteio_id = {$a}");
        sr_premios([1 => ['credito', 900]]);
        $s->lancar($a, SJ_CINCO);
        Pontuacao::rodar();
        Ranking::fechar();
        $g = sr_gravado($semana);
        assertSameValue(['sv_c1' => 'revisar', 'sv_c2' => 'revisar', 'sv_c3' => 'revisar', 'sv_c4' => 'revisar', 'sv_c5' => 'revisar', 'sv_longe' => 'premiado', 'sv_par' => 'revisar'], array_map(fn ($l) => $l['situacao'], $g));
        assertSameValue([[0, 0], [900, 0]], [sw_saldo('sv_c1'), sw_saldo('sv_longe')]);
        assertSameValue(0, (int) fx_pdo()->query('SELECT count(*) FROM site.palpiteiro WHERE bloqueado_em IS NOT NULL')->fetchColumn(), 'sem bloqueio automático');

        eg_como($f['usuarios'][0], fn () => assertThrows(fn () => ModeracaoSite::liberarPremio((int) $g['sv_c1']['ranking_id'], 'x'), 'Só Master e Administrador'));
        eg_como($f['admin'], function () use ($g, $f, $semana) {
            [$um, $dois, $tres] = array_map(fn ($l) => (int) $g[$l]['ranking_id'], ['sv_c1', 'sv_c2', 'sv_c3']);
            assertThrows(fn () => ModeracaoSite::liberarPremio($um, ''), 'motivo');
            ModeracaoSite::liberarPremio($um, 'Moram juntos');
            assertThrows(fn () => ModeracaoSite::liberarPremio($um, 'x'), 'já foi decidido');
            ModeracaoSite::negarPremio($dois, 'Mesma pessoa');
            assertThrows(fn () => ModeracaoSite::liberarPremio($dois, 'x'), 'já foi decidido');
            ModeracaoSite::bloquear(sc_id('sv_c3'), true, 'Mesma pessoa');
            assertThrows(fn () => ModeracaoSite::liberarPremio($tres, 'x'), 'bloqueado');
            assertSameValue([[900, 0], [0, 0]], [sw_saldo('sv_c1'), sw_saldo('sv_c2')]);
            assertSameValue([$f['admin'], 'Moram juntos', "semana {$semana}, 1º lugar"], [pn_auditoria('premio_liberado')[0]['operador_id'], pn_auditoria('premio_liberado')[0]['motivo'], pn_auditoria('premio_liberado')[0]['alvo']]);
            assertSameValue('Mesma pessoa', pn_auditoria('premio_negado')[0]['motivo']);
            $html = tl_tela('SiteRankingList', [], fn ($p) => null);
            assertContainsText('Pxc2', tl_tela('SitePalpiteiroView', [], fn ($p) => $p->onVer(['id' => sc_id('sv_c1')])));
            assertContainsText('conta já excluída', tl_tela('SitePalpiteiroView', [], fn ($p) => $p->onVer(['id' => sc_id('sv_par')])));
            foreach (['Pxc4', 'Pxc5', 'Liberar prêmio', 'R$ 9,00'] as $texto) {
                assertContainsText($texto, $html);
            }
            assertTrue(!str_contains($html, 'Pxlonge'));
            // Pelo endereço, o framework chama o método de novo ao mostrar: a busca vale, e a tela não sai em dobro.
            $get = $_GET;
            $_GET = ['class' => 'SiteRankingList', 'method' => 'onSearch'];
            try {
                $html = tl_tela('SiteRankingList', ['situacao' => 'premiado'], fn ($p) => null);
            } finally {
                $_GET = $get;
            }
            assertSameValue([1, true, false], [substr_count($html, 'name="form_site_ranking"'), str_contains($html, 'Pxlonge'), str_contains($html, 'Pxc4')]);
            \Adianti\Registry\TSession::setValue('SiteRankingList_situacao', null);
            \Adianti\Registry\TSession::setValue('SiteComunidadeList_filtro', ['mostrar' => 'iguais', 'busca' => '']);
            $html = tl_tela('SiteComunidadeList', [], fn ($p) => null);
            assertTrue(str_contains($html, 'Pxc1') && !str_contains($html, 'Pxlonge'));
        });
    }));
});

test('ranking: perfil bloqueado e palpite oculto ficam de fora; sorteio que não aconteceu é dispensado pelo painel; comunidade fechada não premia', function () {
    sv_com_comunidade(fn (SjCenario $s) => eg_com_fixture(function (array $f) use ($s) {
        foreach (['sv_f1', 'sv_f2', 'sv_f3'] as $login) {
            sv_palpiteiro($login);
        }
        $certo = fn (int $i) => ['4827', '1111', '2222', '3333', "000{$i}"];
        [$semana, $a] = sr_semana($s, [['sv_f1', 0, $certo(1), '10.0.0.1'], ['sv_f2', 0, $certo(2), '10.0.0.2'], ['sv_f3', 0, $certo(3), '10.0.0.3'], ['sv_f3', 1, $certo(3), '10.0.0.3']]);
        sr_premios([1 => ['credito', 100]]);
        $s->lancar($a, SJ_CINCO);
        Pontuacao::rodar();
        eg_como($f['admin'], function () use ($semana) {
            ModeracaoSite::bloquear(sc_id('sv_f1'), true, 'Teste');
            ModeracaoSite::ocultar((int) fx_pdo()->query('SELECT palpite_id FROM site.palpite WHERE usuario_id = ' . sc_id('sv_f2'))->fetchColumn(), true, 'Teste');
            assertSameValue([$semana], Ranking::fechar()['esperando']);
            assertContainsText('Fechar a de', tl_tela('SiteRankingList', [], fn ($p) => null));
            sp_parametro('comunidade_ativa', 'N');
            assertSameValue(['fechadas' => [], 'esperando' => []], Ranking::fechar());
            assertThrows(fn () => ModeracaoSite::fecharSemana($semana, 'x'), 'fechada');
            sp_parametro('comunidade_ativa', 'S');
            assertThrows(fn () => ModeracaoSite::fecharSemana(Ranking::semana(new DateTimeImmutable()), 'x'), 'ainda não terminou');
            ModeracaoSite::fecharSemana($semana, 'Sorteio cancelado');
            assertThrows(fn () => ModeracaoSite::fecharSemana($semana, 'x'), 'já fechou');
            assertSameValue(['sv_f3'], array_keys(sr_gravado($semana)));
            assertSameValue([[0, 0], [0, 0], [100, 0]], [sw_saldo('sv_f1'), sw_saldo('sv_f2'), sw_saldo('sv_f3')]);
            assertSameValue('Sorteio cancelado', pn_auditoria('semana_fechada')[0]['motivo']);
        });
    }));
});

test('parâmetros da comunidade: faixas, prêmio com valor, crédito só do Master e brinde dentro do que a modalidade aceita', function () {
    sv_com_comunidade(fn (SjCenario $s) => eg_com_fixture(function (array $f) use ($s) {
        $ler = fn () => SiteBanco::painel(fn (PDO $c) => SiteParametro::ler($c));
        $salvar = fn (array $troca) => SiteParametro::salvar($troca + $ler(), SiteParametro::versao($ler()));
        sr_premios([]);
        $centena = (int) fx_pdo()->query("SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j USING (jogo_id) WHERE trim(j.abreviacao) = 'C' AND m.ativo = 'S' AND j.ativo = 'S' ORDER BY 1 LIMIT 1")->fetchColumn();
        fx_pdo()->exec("INSERT INTO cfg_area_limite (area_id, modalidade_id, limite_palpite) VALUES ({$s->area}, {$centena}, 5)");
        eg_como($f['admin'], function () use ($salvar, $ler) {
            foreach ([
                ['palpite_antecedencia_min' => '0'], ['palpite_apagar_min' => '61'], ['palpite_apagar_dia' => 'x'], ['brinde_validade_dias' => '0'], ['comunidade_ativa' => 'x'],
                ['premio_1_tipo' => 'carro', 'premio_1_valor' => '100'], ['premio_1_tipo' => 'milhar'], ['premio_1_valor' => '100'], ['premio_1_tipo' => 'milhar', 'premio_1_valor' => '-1'],
            ] as $ruim) {
                assertThrows(fn () => $salvar($ruim), '');
            }
            assertThrows(fn () => $salvar(['premio_1_tipo' => 'credito', 'premio_1_valor' => '100']), 'Só o Master');
            assertThrows(fn () => $salvar(['premio_2_tipo' => 'centena', 'premio_2_valor' => '501']), 'excede o limite');
            putenv('APP_ENV=development'); // sem Jogo do Bicho no site, o brinde não teria uso
            try {
                assertThrows(fn () => $salvar(['premio_2_tipo' => 'centena', 'premio_2_valor' => '500']), 'ainda não aceita apostas');
            } finally {
                putenv('APP_ENV=test');
            }
            $salvar(['premio_1_tipo' => 'milhar', 'premio_1_valor' => '100', 'premio_2_tipo' => 'centena', 'premio_2_valor' => '500', 'brinde_validade_dias' => '10']);
            assertSameValue(['milhar', '100', '10'], [$ler()['premio_1_tipo'], $ler()['premio_1_valor'], $ler()['brinde_validade_dias']]);
            assertContainsText('Prêmio do 1º lugar', tl_tela('SiteParametroForm', [], fn ($p) => null));
        });
        eg_como($f['master'], function () use ($salvar, $ler) {
            $salvar(['premio_1_tipo' => 'credito', 'premio_1_valor' => '5000']);
            assertSameValue('5000', $ler()['premio_1_valor']);
        });
        eg_como($f['admin'], function () use ($salvar) {
            $salvar(['premio_2_tipo' => 'nenhum', 'premio_2_valor' => '0']); // o crédito do Master, sem mudar, não impede
            assertThrows(fn () => $salvar(['premio_1_valor' => '9000']), 'Só o Master');
        });
    }));
});
