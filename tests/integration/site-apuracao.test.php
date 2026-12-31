<?php

declare(strict_types=1);

/** Apuração do site: igualdade com public, prêmio na carteira, correção, aviso, volume e independência da banca. Usa sj_*. */

/** Copia as apostas do site para public, no mesmo sorteio e na mesma área, com o vendedor de fixture. */
function sj_espelhar(int $area): void
{
    $v = fx_vendedor(fx_pdo());
    fx_pdo()->exec(
        "WITH novo AS (
            INSERT INTO public.mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, vendedor_id, bilhete_numero, total_bilhete, data_hora)
            SELECT {$area}, {$v['coletor_id']}, (SELECT min(terminal_id) FROM cad_terminal), 'espelho', {$v['vendedor_id']}, jb_sorteio_id, total_bilhete, now()
              FROM site.mov_jb_sorteio JOIN site.mov_jb USING (jb_id) WHERE area_id = {$area} RETURNING jb_id, bilhete_numero)
         INSERT INTO public.mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade, colocao_inicial, colocao_final, valor_palpites, total_sorteio, comissao_sorteio, sorteado_valor, previsao_premio)
         SELECT n.jb_id, s.sorteio_id, s.modalidade_id, s.palpites, s.palpites_quantidade, s.colocao_inicial, s.colocao_final, s.valor_palpites, s.total_sorteio, 0, 0, 0
           FROM novo n JOIN site.mov_jb_sorteio s ON s.jb_sorteio_id = n.bilhete_numero ORDER BY s.jb_sorteio_id"
    );
}

/** Itens cujo resultado difere entre os schemas. As colocações são comparadas em ordem: a trigger as junta sem `ORDER BY`. @return list<string> */
function sj_diferencas(int $area): array
{
    $palpites = fn (string $schema) => "(SELECT string_agg(concat_ws('|', palpite, valor_palpite, premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, ganhou_colocacao_01, ganhou_colocacao_02,
        ganhou_colocacao_03, ganhou_colocacao_04, ganhou_colocacao_05, ganhou_colocacao_10, ganhou_premio_total), ';' ORDER BY palpite, premio_colocacao_01) FROM {$schema}.mov_jb_sort_palpite b WHERE b.jb_sorteio_id = ";
    $colocacoes = fn (string $t) => "ARRAY(SELECT unnest(string_to_array({$t}.sorteado_colocacao, ',')) ORDER BY 1)";
    return fx_pdo()->query(
        "SELECT s.palpites || ' ' || s.sorteado_valor || ' x ' || p.sorteado_valor FROM public.mov_jb j JOIN public.mov_jb_sorteio p USING (jb_id) JOIN site.mov_jb_sorteio s ON s.jb_sorteio_id = j.bilhete_numero
          WHERE j.sorteios_ids = 'espelho' AND j.area_id = {$area} AND ((s.sorteado, s.sorteado_valor, {$colocacoes('s')}, s.previsao_premio) IS DISTINCT FROM (p.sorteado, p.sorteado_valor, {$colocacoes('p')}, p.previsao_premio)
             OR {$palpites('site')}s.jb_sorteio_id) IS DISTINCT FROM {$palpites('public')}p.jb_sorteio_id))"
    )->fetchAll(PDO::FETCH_COLUMN);
}

/** @return array<string, float> prêmio por sigla ou jogo, no site */
function sj_premios(int $area): array
{
    return array_map('floatval', fx_pdo()->query(
        "SELECT trim(o.abreviacao) || '/' || js.palpites || CASE WHEN j.total_bilhete = 5 THEN ' em 5' ELSE '' END, js.sorteado_valor FROM site.mov_jb_sorteio js JOIN site.mov_jb j USING (jb_id) JOIN cad_modalidade m USING (modalidade_id) JOIN int_jogo o USING (jogo_id)
          WHERE j.area_id = {$area} ORDER BY js.jb_sorteio_id"
    )->fetchAll(PDO::FETCH_KEY_PAIR));
}

test('apuração do site: zero diferença com public em todas as modalidades, com cotação por área, correção e volta', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_au1', 1000000);
        $m = $s->modalidade;
        fx_pdo()->exec("INSERT INTO cfg_area_cotacao (area_id, modalidade_id, extracao_id, multiplicador) VALUES ({$s->area}, {$m['C']}, {$s->extracao[1]}, 77), ({$s->area}, {$m['D']}, NULL, 55)");
        $cotado = bm_inserir_cotado(fx_pdo(), $m['M'], '4827', 50.0);
        try {
            $premiadas = array_map(fn (array $p) => $s->item($p[0], $p[1], ['colocacao_inicial' => $p[2], 'colocacao_final' => $p[3], 'valor_centavos' => 2400]), SJ_PREMIADAS);
            $perdidas = array_map(fn (array $p) => ['palpites' => [match (true) {
                $p[0] === 'G' => '20', str_contains($p[1], 'x') => implode('x', array_slice(['20', '19', '18'], 0, substr_count($p[1], 'x') + 1)), default => substr('9638', 0, strlen($p[1])),
            }]] + $s->item($p[0], $p[1], ['colocacao_inicial' => $p[2], 'colocacao_final' => $p[3], 'valor_centavos' => 2400]), SJ_PREMIADAS);
            sj_apostar($n, [...$premiadas, ...$perdidas]);
            // Milhar brinde progressiva: vale o total do bilhete (R$ 5,00), e não o do item (R$ 2,00).
            sj_apostar($n, [$s->item('MBP', '4827', ['valor_centavos' => 200]), $s->item('M', '0000', ['valor_centavos' => 300])]);
            foreach ([2, 3, 4] as $jogo) {
                sj_apostar($n, [$s->cartela($jogo, $s->sorteio($jogo))]);
            }
            sj_espelhar($s->area);
            [$saldo] = sw_saldo('sc_au1');
            $dezenas = fn (int $de, int $qtd) => implode(',', array_map(fn ($d) => sprintf('%02d', $d), range($de, $de + $qtd - 1)));
            $sorteios = [1 => $s->sorteio(), 2 => $s->sorteio(2), 3 => $s->sorteio(3), 4 => $s->sorteio(4)];
            $certo = [1 => SJ_DEZ, 2 => $dezenas(1, 5), 3 => $dezenas(1, 6), 4 => $dezenas(1, 15)];
            $errado = [1 => '9119,9118,9117,9116,9115,9114,9113,9112,9111,9110', 2 => $dezenas(60, 5), 3 => $dezenas(50, 6), 4 => $dezenas(11, 15)];

            $primeira = null;
            foreach ([$certo, $errado, $certo] as $vez => $resultado) {
                foreach ($resultado as $jogo => $numeros) {
                    $s->lancar($sorteios[$jogo], $numeros);
                }
                assertSameValue(['apurados' => 4, 'falhas' => 0], SiteApuracao::rodar(), "vez {$vez}");
                assertSameValue(['apurados' => 0, 'falhas' => 0], SiteApuracao::rodar(), 'repetir não faz nada');
                assertSameValue([], sj_diferencas($s->area), "vez {$vez}");
                $premios = sj_premios($s->area);
                $ganhas = array_filter($premios, fn (float $v) => $v > 0);
                if ($vez === 1) {
                    assertSameValue([], $ganhas, 'correção tirou todos');
                } else {
                    assertSameValue(count(SJ_PREMIADAS) + 4, count($ganhas), 'cada modalidade ganhou uma vez: ' . json_encode($premios));
                    assertSameValue($primeira ??= $premios, $premios, 'a volta dá o mesmo prêmio');
                }
                assertSameValue([$saldo + (int) round(array_sum($premios) * 100), 0], sw_saldo('sc_au1'), "saldo na vez {$vez}");
            }
            // M: 24,00 em 5 prêmios = 4,80 x 100 x 50%; C: 4,80 x 77; D: 4,80 x 55.
            assertSameValue([240.0, 369.6, 264.0], [$primeira['M/4827'], $primeira['C/827'], $primeira['D/27']]);
            $item = array_column($n->ok('detalhe', SJ + ['id' => (int) fx_pdo()->query('SELECT min(jb_id) FROM site.aposta_usuario WHERE usuario_id = ' . sc_id('sc_au1'))->fetchColumn()])['itens'], null, 'modalidade_id')[$m['MBP']];
            assertSameValue([true, '4827'], [$item['apurado'], $item['numeros'][0]['numero']]);
        } finally {
            bm_remover_cotados(fx_pdo(), [$cotado]);
        }
    });
});

test('apuração do site: só depois de encerrado, uma vez, com acertos no detalhe', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_au2', 1000);
        $a = sj_apostar($n, [$s->item('M', ['4827', '1364', '0000'], ['colocacao_final' => 5, 'valor_centavos' => 100]), $s->cartela(2, $s->sorteio(2))]);
        fx_pdo()->prepare('UPDATE public.mov_sorteio SET numeros_sorteados = ? WHERE sorteio_id = ?')->execute([SJ_DEZ, $s->sorteio()]);
        assertSameValue(['apurados' => 0, 'falhas' => 0], SiteApuracao::rodar(), 'lançado e não encerrado');
        assertSameValue([500, 0], sw_saldo('sc_au2'));

        $s->lancar($s->sorteio(), SJ_DEZ);
        $d = $n->ok('detalhe', SJ + ['id' => $a['id']]); // a consulta apura sem a tarefa agendada
        assertSameValue(['aberta', 4000], [$d['situacao'], $d['premio_centavos']], 'falta a Quininha');
        assertSameValue([['palpite' => '4827', 'colocacoes' => [1]], ['palpite' => '1364', 'colocacoes' => [2]]], $d['itens'][0]['acertos']);
        $s->lancar($s->sorteio(2), '01,02,78,79,80');
        $d = $n->ok('detalhe', SJ + ['id' => $a['id']]);
        assertSameValue(['premiada', 4000, ['01', '02']], [$d['situacao'], $d['premio_centavos'], $d['itens'][1]['dezenas_certas']]);
        assertSameValue([4500, 0], sw_saldo('sc_au2'));

        $r = (new ScNavegador())->ok('recentes', ['class' => 'SiteResultadoRestService']);
        assertSameValue([fx_hoje(), 2], [$r['data'], count($r['resultados'])]);
        assertSameValue(ResultadoSorteio::numeros(SJ_DEZ, 1), array_column($r['resultados'], 'numeros', 'jogo')[1], 'os números do painel');
        $n->recusa(422, 'posterior a hoje', 'recentes', ['class' => 'SiteResultadoRestService', 'data' => fx_hoje(1)]);
        $n->recusa(422, 'data inválida', 'recentes', ['class' => 'SiteResultadoRestService', 'data' => '30/12/2026']);
    });
});

test('apuração do site: correção para menos com o prêmio gasto vira dívida, paga pelos próximos créditos', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_au3', 100);
        $sorteio = $s->sorteio();
        sj_apostar($n, [$s->item('M', '4827', ['valor_centavos' => 100])]);
        $s->lancar($sorteio, SJ_DEZ);
        SiteApuracao::rodar();
        assertSameValue([10000, 0], sw_saldo('sc_au3'));
        $falta = fn () => (int) fx_pdo()->query('SELECT falta_centavos FROM site.aposta_premio WHERE usuario_id = ' . sc_id('sc_au3'))->fetchColumn();
        sj_apostar($n, [$s->cartela(2, $s->sorteio(2), 7000)]);

        $s->lancar($sorteio, '1111,' . substr(SJ_DEZ, 5));
        SiteApuracao::rodar();
        assertSameValue([[0, 0], 7000], [sw_saldo('sc_au3'), $falta()]);
        assertSameValue([], CarteiraConferencia::conferir()['diferencas']);
        assertTrue((bool) preg_grep('/faltam 7000 centavos/', CarteiraConferencia::conferir()['pendencias']));

        sw_creditar('sc_au3', 1500);
        assertSameValue([[0, 0], 5500], [sw_saldo('sc_au3'), $falta()], 'crédito paga a dívida');
        $s->lancar($sorteio, SJ_DEZ);
        SiteApuracao::rodar();
        assertSameValue([[4500, 0], 0], [sw_saldo('sc_au3'), $falta()], 'correção de volta abate a dívida e devolve o que já pagou');
        assertSameValue([], CarteiraConferencia::conferir()['diferencas']);
    });
});

test('apuração do site: prêmio corrigido e já reservado para saque segura o pagamento até o operador recusar', function () {
    sj_com_jogos(function (SjCenario $s) {
        eg_com_fixture(function (array $f) use ($s) {
            $n = sj_conta('sc_au7', 100);
            $admin = fn (callable $fn) => eg_como($f['admin'], $fn);
            sj_apostar($n, [$s->item('M', '4827', ['valor_centavos' => 100])]);
            $sorteio = $s->sorteio();
            $s->lancar($sorteio, SJ_DEZ);
            SiteApuracao::rodar();
            $saque = $n->ok('sacar', sw_saque(['valor_centavos' => 10000]))['id'];
            $s->lancar($sorteio, '1111,' . substr(SJ_DEZ, 5));
            SiteApuracao::rodar();
            assertThrows(fn () => $admin(fn () => Saque::assumir($saque)), 'prêmio corrigido depois');
            $admin(fn () => Saque::recusar($saque, 'Resultado corrigido'));
            assertSameValue([0, 0], sw_saldo('sc_au7'), 'o valor devolvido paga a dívida');
            assertSameValue([], CarteiraConferencia::conferir()['diferencas']);
        });
    });
});

test('apuração do site: a reserva das consultas faz poucos sorteios por vez, e a tarefa faz todos', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_au8');
        $sorteios = array_map(fn (int $i) => $s->sorteio(1, $i), range(0, 3));
        sj_apostar($n, array_map(fn (int $id) => $s->item('M', '4827', ['sorteio_id' => $id]), $sorteios));
        array_map(fn (int $id) => $s->lancar($id, SJ_DEZ), $sorteios);
        assertSameValue(2, SiteApuracao::rodar(false)['apurados']);
        assertSameValue(2, SiteApuracao::rodar()['apurados']);

        // Os dois primeiros que falham sempre não seguram os demais.
        $sorteios = array_map(fn (int $i) => $s->sorteio(1, $i), range(0, 3));
        sj_apostar($n, array_map(fn (int $id) => $s->item('M', '4827', ['sorteio_id' => $id]), $sorteios));
        array_map(fn (int $id) => $s->lancar($id, SJ_DEZ), $sorteios);
        fx_pdo()->exec("CREATE FUNCTION tst_quebra() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''quebrou''; END'");
        fx_pdo()->exec("CREATE TRIGGER tst_quebra BEFORE UPDATE ON site.mov_sorteio FOR EACH ROW WHEN (NEW.sorteio_id IN ({$sorteios[0]}, {$sorteios[1]})) EXECUTE FUNCTION tst_quebra()");
        $antes = ini_set('error_log', '/dev/null');
        try {
            $feitos = 0;
            for ($i = 0; $i < 60 && $feitos < 2; $i++) {
                $feitos += SiteApuracao::rodar(false)['apurados'];
            }
            assertSameValue(2, $feitos);
        } finally {
            ini_set('error_log', (string) $antes);
            fx_pdo()->exec('DROP FUNCTION tst_quebra() CASCADE');
        }
    });
});

test('apuração do site: na mesma correção, o crédito de um item paga a dívida do outro sem contar duas vezes', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_au10', 1000);
        $sorteio = $s->sorteio();
        $item = fn (string $palpite) => $s->item('M', $palpite, ['valor_centavos' => 500, 'colocacao_final' => 5]);
        sj_apostar($n, [$item('4827'), $item('1364')]);
        $s->lancar($sorteio, '1364,1111,2222,3333,4444,5555,6666,7777,8888,9999'); // só o segundo
        SiteApuracao::rodar();
        assertSameValue([10000, 0], sw_saldo('sc_au10'));
        sj_apostar($n, [$s->cartela(2, $s->sorteio(2), 10000)]);
        $s->lancar($sorteio, '0001,1111,2222,3333,4444,5555,6666,7777,8888,9999'); // nenhum
        SiteApuracao::rodar();
        $s->lancar($sorteio, SJ_DEZ); // os dois
        assertSameValue(['apurados' => 1, 'falhas' => 0], SiteApuracao::rodar());
        assertSameValue([10000, 0], sw_saldo('sc_au10'));
        assertSameValue([], CarteiraConferencia::conferir()['diferencas']);
    });
});

test('apuração do site: aposta e correção simultâneas não gastam o que a correção tirou', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_au4', 100);
        $sorteio = $s->sorteio();
        sj_apostar($n, [$s->item('M', '4827', ['valor_centavos' => 100])]);
        $s->lancar($sorteio, SJ_DEZ);
        SiteApuracao::rodar();
        $s->lancar($sorteio, '1111,' . substr(SJ_DEZ, 5));
        $item = $s->item('M', '1234', ['sorteio_id' => $s->sorteio(1, 0), 'valor_centavos' => 5000]);
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($n, $item) {
            \Adianti\Database\TTransaction::open('site');
            $c = \Adianti\Database\TTransaction::get();
            assertSameValue(1, SiteApuracao::sincronizar($c));
            $r = sj_http($porta, $n, [['method' => 'registrar', 'itens' => [$item], 'chave' => 'aposta-na-correcao']], $c, fn () => \Adianti\Database\TTransaction::close());
            assertSameValue([422, 'Saldo insuficiente.'], $r[0]);
        });
        assertSameValue([0, 0], sw_saldo('sc_au4'));
    });
});

test('apuração do site: a reserva desiste se outra estiver em curso, e falha de um sorteio não segura os outros', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_au5', 1000);
        sj_apostar($n, [$s->item('M', '4827'), $s->cartela(2, $s->sorteio(2))]);
        $s->lancar($s->sorteio(), SJ_DEZ);
        $s->lancar($s->sorteio(2), '01,02,03,04,05');
        $outra = fd_outra_conexao();
        $outra->exec('SELECT pg_advisory_lock(20261231)');
        assertSameValue(['apurados' => 0, 'falhas' => 0], SiteApuracao::rodar(false));
        $outra->exec('SELECT pg_advisory_unlock_all()');
        $outra->beginTransaction();
        $outra->exec('SELECT 1 FROM site.carteira WHERE usuario_id = ' . sc_id('sc_au5') . ' FOR UPDATE');
        $registro = ini_set('error_log', '/dev/null');
        $inicio = microtime(true);
        SiteApuracao::rodar(false);
        ini_set('error_log', (string) $registro);
        assertTrue(microtime(true) - $inicio < 5, 'a consulta não espera a carteira travada');
        $outra->rollBack();
        assertSameValue([600, 0], sw_saldo('sc_au5'));

        fx_pdo()->exec("CREATE FUNCTION tst_quebra() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''quebrou''; END'");
        fx_pdo()->exec("CREATE TRIGGER tst_quebra BEFORE UPDATE ON site.mov_sorteio FOR EACH ROW WHEN (NEW.extracao_id = {$s->extracao[1]}) EXECUTE FUNCTION tst_quebra()");
        $antes = ini_set('error_log', '/dev/null');
        try {
            assertSameValue(['apurados' => 1, 'falhas' => 1], SiteApuracao::rodar());
            assertTrue((bool) preg_grep('/ainda não apurado no site: sorteio/', CarteiraConferencia::conferir()['pendencias']));
            assertSameValue(1, count((new ScNavegador())->ok('recentes', ['class' => 'SiteResultadoRestService', 'jogo' => 2])['resultados']), 'a consulta responde mesmo assim');
        } finally {
            ini_set('error_log', (string) $antes);
            fx_pdo()->exec('DROP FUNCTION tst_quebra() CASCADE');
        }
        assertSameValue(['apurados' => 1, 'falhas' => 0], SiteApuracao::rodar());
    });
});

test('apuração do site: avisa uma vez por aposta, no último sorteio, e só quem pediu', function () {
    sj_com_jogos(function (SjCenario $s) {
        $quer = sj_conta('sc_au6', 1000);
        $nao = sj_conta('sc_au6b', 1000);
        fx_pdo()->exec("INSERT INTO site.push_inscricao (usuario_id, familia, endpoint, p256dh, auth, resultado) SELECT usuario_id, familia, 'https://fcm.googleapis.com/fcm/send/sj', 'x', 'x', true FROM site.token WHERE usuario_id = " . sc_id('sc_au6') . ' LIMIT 1');
        $a = sj_apostar($quer, [$s->item(), $s->cartela(2, $s->sorteio(2))]);
        $cancelada = sj_apostar($quer, [$s->item()]);
        $quer->ok('cancelar', SJ + ['id' => $cancelada['id']]);
        sj_apostar($nao, [$s->item()]);
        $avisos = fn () => fx_pdo()->query("SELECT usuario_id, tipo, titulo, texto, destino FROM site.notificacao WHERE tipo = 'resultado'")->fetchAll();

        $s->lancar($s->sorteio(), SJ_DEZ);
        SiteApuracao::rodar();
        assertSameValue([0, []], [SiteApuracao::avisar(), $avisos()], 'falta a Quininha');
        $s->lancar($s->sorteio(2), '01,02,03,04,05');
        SiteApuracao::rodar();
        assertSameValue([1, 0], [SiteApuracao::avisar(), SiteApuracao::avisar()]);
        [$aviso] = $avisos();
        assertSameValue([1, sc_id('sc_au6'), "/apostas/{$a['id']}"], [count($avisos()), $aviso['usuario_id'], $aviso['destino']]);
        assertTrue(!preg_match('/\d|R\$/', $aviso['titulo'] . $aviso['texto']), 'sem valor no texto');
        $s->lancar($s->sorteio(2), '01,02,03,04,06');
        SiteApuracao::rodar();
        assertSameValue(0, SiteApuracao::avisar(), 'correção não avisa de novo');
    });
});

test('apuração do site: 100 apostas não mudam caixa, coleta, descarrego nem painel de gestão', function () {
    sj_com_jogos(function (SjCenario $s) {
        eg_com_fixture(function (array $f) use ($s) {
            $n = sj_conta('sc_au7', 100000);
            $foto = fn () => eg_como($f['admin'], function () {
                $dados = [];
                foreach (['mov_jb', 'mov_jb_sorteio', 'mov_jb_sort_palpite', 'mov_caixa', 'mov_caixa_lancamentos', 'mov_fechamento_dia'] as $tabela) {
                    $dados[$tabela] = fx_pdo()->query("SELECT count(*) || md5(COALESCE(string_agg(t::text, '|' ORDER BY t::text), '')) FROM public.{$tabela} t")->fetchColumn();
                }
                $dados['painel'] = PainelGestao::consultar(fx_pdo(), []);
                $dados['caixa'] = CaixaResumo::calcular(fx_pdo(), (object) (fx_vendedor(fx_pdo()) + ['nome' => 'x', 'exibe_comissao' => 'S']), fx_hoje(), fx_hoje());
                return $dados;
            });
            $antes = $foto();
            for ($i = 0; $i < 100; $i++) {
                sj_apostar($n, [$s->item('M', sprintf('%04d', $i), ['valor_centavos' => 100])]);
            }
            assertSameValue($antes, $foto());
        });
    });
});

test('apuração do site: 5 mil itens num sorteio não atrasam o lançamento no painel', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_au8b', 1000);
        $sorteio = $s->sorteio();
        sj_apostar($n, [$s->item()]);
        $lancar = function (int $id, string $numeros) use ($s): float {
            $t = microtime(true);
            $s->lancar($id, $numeros);
            return microtime(true) - $t;
        };
        $vazio = $lancar($s->sorteio(1, 1), SJ_DEZ); // sorteio igual, sem aposta
        $u = sc_id('sc_au8b');
        // Direto no banco: 5 mil apostas de um item, uma em cada cem premiada, com o débito de cada uma.
        fx_pdo()->exec(
            "WITH l AS (INSERT INTO site.carteira_lancamento (usuario_id, tipo, valor_centavos, chave) SELECT {$u}, 'premio', 500000, 'volume' RETURNING 1),
                  d AS (INSERT INTO site.carteira_lancamento (usuario_id, tipo, valor_centavos, chave) SELECT {$u}, 'aposta', -100, 'volume:' || i FROM generate_series(1, 5000) i RETURNING lancamento_id, split_part(chave, ':', 2)::int AS i),
                  j AS (INSERT INTO site.mov_jb (area_id, coletor_id, terminal_id, vendedor_id, bilhete_numero, sorteios_ids, total_bilhete) SELECT {$s->area}, 0, 0, 0, i, 'volume', 1 FROM generate_series(1, 5000) i RETURNING jb_id, bilhete_numero)
             INSERT INTO site.aposta_usuario (jb_id, usuario_id, chave, pedido, lancamento_id) SELECT j.jb_id, {$u}, 'volume-' || d.i, '', d.lancamento_id FROM j JOIN d ON d.i = j.bilhete_numero"
        );
        fx_pdo()->exec(
            "INSERT INTO site.mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, valor_palpites, total_sorteio, comissao_sorteio, sorteado_valor)
             SELECT jb_id, {$sorteio}, {$s->modalidade['M']}, CASE WHEN bilhete_numero % 100 = 0 THEN '4827' ELSE lpad((bilhete_numero % 4000)::text, 4, '0') END, 1, 1, 0, 0
               FROM site.mov_jb WHERE sorteios_ids = 'volume' AND area_id = {$s->area}"
        );
        fx_pdo()->exec('ANALYZE site.mov_jb, site.mov_jb_sorteio, site.mov_jb_sort_palpite, site.aposta_usuario');
        $cheio = $lancar($sorteio, SJ_DEZ);
        $t = microtime(true);
        assertSameValue(['apurados' => 1, 'falhas' => 0], SiteApuracao::rodar());
        $apuracao = microtime(true) - $t;
        printf("[volume] painel sem aposta no site: %.3fs; com 5 mil: %.3fs; apuração do site: %.2fs\n", $vazio, $cheio, $apuracao);
        assertTrue($cheio < $vazio + 0.5, "lançamento {$cheio}s contra {$vazio}s");
        assertTrue($apuracao < 30, "apuração em {$apuracao}s");
        $ganhas = (int) fx_pdo()->query("SELECT count(*) FROM site.aposta_premio WHERE usuario_id = {$u}")->fetchColumn();
        assertTrue($ganhas >= 50, "{$ganhas} premiadas");
    });
});

test('apurar-site.php: apura e avisa pela linha de comando', function () {
    sj_com_jogos(function (SjCenario $s) {
        sj_apostar(sj_conta('sc_au9', 1000), [$s->item('M', '4827')]);
        $s->lancar($s->sorteio(), SJ_DEZ);
        $env = ['DATABASE_NAME' => 'teste'] + sj_ambiente($s->senha) + getenv();
        $proc = proc_open([PHP_BINARY, 'scripts/apurar-site.php'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $canos, dirname(__DIR__, 2), $env);
        $saida = (string) stream_get_contents($canos[1]);
        assertSameValue(0, proc_close($proc), $saida);
        assertContainsText('Sorteios apurados: 1. Falhas: 0. Avisos enviados: 0.', $saida);
        assertSameValue([20800, 0], sw_saldo('sc_au9'));
    });
});
