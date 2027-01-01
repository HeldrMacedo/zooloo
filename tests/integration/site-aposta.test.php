<?php

declare(strict_types=1);

/** Aposta no site: registro, chave, travas, cancelamento, repetição e consultas. Usa sc_*, sw_*, bd_*, bm_* e seg_com_servidor(). */

const SJ = ['class' => 'SiteApostaRestService'];
const SJ_CINCO = '4827,1364,9050,7788,0241';
const SJ_DEZ = SJ_CINCO . ',1111,2222,3333,4444,5555';
/** Sigla, palpite, colocação inicial e final. Todos ganham com SJ_DEZ. */
const SJ_PREMIADAS = [
    ['M', '4827', 1, 5], ['C', '827', 1, 5], ['D', '27', 1, 5], ['G', '07', 1, 5], ['MC', '4827', 1, 5], ['MCD', '4827', 1, 5], ['CD', '827', 1, 5],
    ['MI', '7284', 1, 5], ['CI', '728', 1, 5], ['MCI', '7284', 1, 5], ['DG1/5', '07x16', 1, 5], ['DG1/2', '07x16', 1, 2], ['TG1/5', '07x16x13', 1, 5],
    ['TG1/3', '07x16x13', 1, 3], ['TG1/10', '07x16x13', 1, 10], ['PS1/2', '07x16', 1, 2], ['GCOMB', '12x07', 1, 5], ['DD', '27x64', 1, 5],
    ['TD', '27x64x50', 1, 5], ['DD3L', '27x64', 1, 5], ['TD3L', '27x64x50', 1, 5], ['DD3Li', '48x27', 1, 5], ['TD3Li', '48x82x27', 1, 5],
    ['DD3La', '48x36', 1, 5], ['TD3La', '48x36x50', 1, 5], ['MBP', '4827', 1, 1],
];

/** Área do site com uma extração de JB (10 prêmios) e uma de cada loteria, todas as modalidades e tudo ligado. */
final class SjCenario
{
    /** @var array<int, int> extração por filtro_banca */
    public array $extracao = [];
    /** @var array<string, int> modalidade por sigla do JB */
    public array $modalidade = [];
    public int $area = 0;
    /** Vendedor SITE do teste. */
    public int $vendedor = 0;
    public int $gerente = 0;
    public int $terminal = 0;
    public string $senha = '';

    /** Sorteio aberto da extração do jogo; $n 0 é o mais próximo. */
    public function sorteio(int $jogo = 1, int $n = 0): int
    {
        return (int) fx_abertos(fx_pdo(), $this->extracao[$jogo])[$n]['sorteio_id'];
    }

    /** @return array<string, mixed> */
    public function item(string $sigla = 'M', array|string $palpites = '1234', array $troca = []): array
    {
        $item = $troca + [
            'sorteio_id' => $this->sorteio(), 'modalidade_id' => $this->modalidade[$sigla], 'palpites' => (array) $palpites,
            'colocacao_inicial' => 1, 'colocacao_final' => 1, 'valor_centavos' => 200, 'rateado' => true,
        ];
        return isset($troca['ratear_sorteios']) ? array_diff_key($item, ['sorteio_id' => 1]) : $item;
    }

    /** Cartela de Quininha, Seninha ou Lotinha com as primeiras dezenas. @return array<string, mixed> */
    public function cartela(int $jogo, int $sorteio, int $centavos = 200): array
    {
        $m = fx_pdo()->query("SELECT m.modalidade_id, m.multiplicador::int AS qtd FROM cad_modalidade m JOIN int_jogo j USING (jogo_id) WHERE j.filtro_banca = {$jogo} AND m.ativo = 'S' ORDER BY 1 LIMIT 1")->fetch();
        return $this->item('M', array_map(fn ($n) => sprintf('%02d', $n), range(1, $m['qtd'])), ['modalidade_id' => $m['modalidade_id'], 'sorteio_id' => $sorteio, 'valor_centavos' => $centavos]);
    }

    /** Lança (ou corrige) o resultado em public, como o painel. */
    public function lancar(int $sorteio, string $numeros): void
    {
        fx_pdo()->prepare('UPDATE public.mov_sorteio SET numeros_sorteados = ? WHERE sorteio_id = ?')->execute([$numeros, $sorteio]);
        fx_pdo()->exec("UPDATE public.mov_sorteio SET situacao = 'F' WHERE sorteio_id = {$sorteio}");
    }
}

/** $fn(SjCenario). A conferência da carteira no fim vale para todos os testes. */
function sj_com_jogos(callable $fn): void
{
    sw_com_carteira(function (object $ip, string $senha) use ($fn) {
        $pdo = fx_pdo();
        $s = new SjCenario();
        $s->senha = $senha;
        $s->area = eg_id('cad_area', 'area_id');
        $s->gerente = eg_id('cad_coletor', 'coletor_id');
        $s->vendedor = eg_id('cad_vendedor', 'vendedor_id');
        $s->terminal = eg_id('cad_terminal', 'terminal_id');
        // Como a migration cria: comissão zero na área, que vence a do cadastro (10%, de propósito) e a geral da modalidade.
        $pdo->exec("INSERT INTO cad_area (area_id, descricao, ativo) VALUES ({$s->area}, 'EG-SITE', 'S')");
        $pdo->exec("INSERT INTO cad_coletor (coletor_id, nome, area_id, ativo) VALUES ({$s->gerente}, 'EG-SITE', {$s->area}, 'S')");
        $pdo->exec("INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo) VALUES ({$s->gerente}, {$s->area}, true)");
        $pdo->exec("INSERT INTO cad_vendedor (vendedor_id, area_id, coletor_id, nome, comissao, pode_cancelar, limite_venda, exibe_comissao, exibe_premiacao, treinamento, ativo)
                    VALUES ({$s->vendedor}, {$s->area}, {$s->gerente}, 'EG-SITE', 10, 'N', 0, 'N', 'N', 'N', 'S')");
        $pdo->exec("INSERT INTO cad_terminal (terminal_id, vendedor_id, tipo, serial, multi_usuario, ativo) VALUES ({$s->terminal}, {$s->vendedor}, 'SITE', 'EG-SITE', 'N', 'S')");
        $pdo->exec("INSERT INTO cfg_vendedor_mod_comissao (comissao, area_id) VALUES (0, {$s->area})");
        $criadas = [];
        try {
            ['mapa' => $s->modalidade, 'criadas' => $criadas] = bm_garantir_modalidades($pdo, [...array_column(SJ_PREMIADAS, 0), 'MB', 'PS']);
            foreach ([1, 2, 3, 4] as $jogo) {
                [$s->extracao[$jogo]] = bm_abrir_sorteio($pdo, ['area_id' => $s->area], ['filtro_banca' => $jogo, 'premiacao_maxima' => $jogo === 1 ? 10 : 5]);
            }
            sp_parametro('aposta_vendedor', (string) $s->vendedor);
            foreach (['quininha', 'seninha', 'lotinha'] as $jogo) {
                sp_parametro("aposta_{$jogo}", 'S');
            }
            bd_com_parametros(
                ['ativo_quininha' => 'S', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'S', 'ativo_milharpremiada' => 'N', 'valor_milhar_brinde' => '20', 'valor_milharpremiada' => '500'],
                function () use ($fn, $s) {
                    $fn($s);
                    assertSameValue([], CarteiraConferencia::conferir()['diferencas'], 'conferência antes da limpeza');
                }
            );
        } finally {
            if (\Adianti\Database\TTransaction::get()) {
                \Adianti\Database\TTransaction::rollback();
            }
            sc_limpar();
            foreach ($s->extracao as $extracao) {
                fx_limpar_extracao($pdo, $extracao);
            }
            $pdo->exec("DELETE FROM cad_terminal WHERE vendedor_id = {$s->vendedor}");
            foreach (['cfg_area_cotacao', 'cfg_area_limite', 'cfg_vendedor_mod_comissao', 'cad_vendedor', 'cfg_coletor_area', 'cad_coletor', 'cad_area'] as $tabela) {
                $pdo->exec("DELETE FROM {$tabela} WHERE area_id = {$s->area}");
            }
            bm_remover_modalidades($pdo, $criadas);
        }
    });
}

/** Conta com saldo. */
function sj_conta(string $login, int $centavos = 100000): ScNavegador
{
    $n = sc_conta($login);
    if ($centavos > 0) {
        sw_creditar($login, $centavos);
    }
    return $n;
}

function sj_apostar(ScNavegador $n, array $itens, ?string $chave = null): array
{
    return $n->ok('registrar', SJ + ['itens' => $itens, 'chave' => $chave ?? bin2hex(random_bytes(16))]);
}

function sj_apostas(string $login): int
{
    return (int) fx_pdo()->query('SELECT count(*) FROM site.aposta_usuario WHERE usuario_id = ' . sc_id($login))->fetchColumn();
}

/** Ambiente do servidor embutido, com a porta do site ligada ao banco `teste`. */
function sj_ambiente(string $senha): array
{
    return ['APP_ENV' => 'test', 'SITE_DATABASE_USER' => SP_LOGIN, 'SITE_DATABASE_PASS' => $senha, 'SITE_JWT_SECRET' => SC_SEGREDO, 'PHP_CLI_SERVER_WORKERS' => '6'];
}

/**
 * Chamadas simultâneas a SiteApostaRestService, ou à classe que vier em cada uma. Com $segura, a conexão que prende a trava, $solta() roda quando uma das
 * chamadas parar nela. @return list<array{int, mixed}>
 */
function sj_http(int $porta, ScNavegador $n, array $chamadas, ?PDO $segura = null, ?callable $solta = null): array
{
    $multi = curl_multi_init();
    $chs = array_map(function (array $dados) use ($porta, $n, $multi) {
        $ch = curl_init("http://127.0.0.1:{$porta}/site.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POSTFIELDS => json_encode($dados + SJ), CURLOPT_HTTPHEADER => ["Authorization: Bearer {$n->acesso}"]]);
        curl_multi_add_handle($multi, $ch);
        return $ch;
    }, $chamadas);
    $parou = $segura === null;
    do {
        curl_multi_exec($multi, $rodando);
        if (!$parou && $segura->query('SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)) LIMIT 1')->fetchColumn()) {
            $parou = true;
            $solta();
        }
        curl_multi_select($multi, 0.05);
    } while ($rodando);
    assertTrue($parou, 'a chamada espera a trava');
    return array_map(fn ($ch) => [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode((string) curl_multi_getcontent($ch), true)['data'] ?? null], $chs);
}

test('aposta do site: é um bilhete do vendedor SITE, sem comissão, ligado à pessoa e pago com o saldo', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap1', 5000);
        $sorteios = fn () => fx_pdo()->query("SELECT md5(string_agg(t::text, '|')) FROM (SELECT * FROM public.mov_sorteio ORDER BY sorteio_id) t")->fetchColumn();
        $antes = $sorteios();
        fx_pdo()->exec("INSERT INTO cfg_vendedor_mod_comissao (comissao, modalidade_id) VALUES (15, {$s->modalidade['M']})");
        $itens = [$s->item('M', ['1234', '5678'], ['colocacao_final' => 5, 'rateado' => false, 'valor_centavos' => 10]), $s->cartela(2, $s->sorteio(2))];

        $v = $n->ok('validar', SJ + ['itens' => $itens]);
        assertSameValue(['valida' => true, 'total_centavos' => 300, 'erro_geral' => null, 'erros' => []], $v);
        $a = sj_apostar($n, $itens);
        assertSameValue([300, 'aberta', 0, true, 2], [$a['total_centavos'], $a['situacao'], $a['premio_centavos'], $a['pode_cancelar'], count($a['itens'])]);
        assertSameValue([100, 200], array_column($a['itens'], 'total_centavos'));
        assertSameValue([4700, 0], sw_saldo('sc_ap1'));
        fx_pdo()->exec("DELETE FROM cfg_vendedor_mod_comissao WHERE area_id IS NULL AND modalidade_id = {$s->modalidade['M']}");
        assertSameValue($antes, $sorteios());

        $jb = fx_pdo()->query(
            "SELECT area_id, coletor_id, terminal_id, vendedor_id, bilhete_numero, meio_pagamento, comissao_valor, data_hora_servidor IS NOT NULL AS hora, chave_idempotencia, nome_cliente,
                    (SELECT sum(comissao_sorteio) FROM mov_jb_sorteio js WHERE js.jb_id = j.jb_id) AS comissao_itens,
                    (SELECT array_agg(usuario_id)::text FROM site.aposta_usuario a WHERE a.jb_id = j.jb_id) AS dono
               FROM public.mov_jb j WHERE jb_id = {$a['id']}"
        )->fetch();
        assertSameValue([$s->area, $s->gerente, $s->terminal, $s->vendedor, $a['id'], 'SALDO', '0.00', true, null, null, '0.00', '{' . sc_id('sc_ap1') . '}'], array_values($jb));
        assertTrue(abs(time() - strtotime($a['criada_em'])) < 60, 'hora de São Paulo');
    });
});

test('aposta do site: recusas não gravam nem debitam', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap2', 500);
        $ok = $s->item();
        $dia = $s->sorteio(1, 1);
        fx_pdo()->exec("UPDATE public.mov_sorteio SET data_sorteio = data_sorteio - 30 WHERE sorteio_id = {$dia}");
        $recusas = [
            ['Escolha pelo menos uma', []], ['Escolha pelo menos uma', 'x'], ['Escolha pelo menos uma', ['a' => $ok]],
            ['valor válido', [['valor_centavos' => 1.5] + $ok]], ['valor válido', [['valor_centavos' => '200'] + $ok]], ['valor válido', [['valor_centavos' => -1] + $ok]],
            ['Aposta inválida', [['valor_centavos' => PHP_INT_MAX] + $ok]], ['Aposta inválida', [['palpites' => []] + $ok]], ['Aposta inválida', [['palpites' => [['1']]] + $ok]],
            ['Aposta inválida', [['palpites' => ["1234\n"]] + $ok]], ['Aposta inválida', [['rateado' => 'sim'] + $ok]], ['Aposta inválida', [['sorteio_id' => '1'] + $ok]],
            ['até 150 itens', array_fill(0, 151, $ok)], ['até 150 itens', array_fill(0, 76, $s->item('M', '1234', ['ratear_sorteios' => [$s->sorteio(), $s->sorteio(1, 2)]]))],
            ['Extrações do rateio', [$s->item('M', '1234', ['ratear_sorteios' => [1, 1]])]],
            ['4 dígitos', [['palpites' => ['123']] + $ok]], ['Palpite repetido', [['palpites' => ['1234', '1234']] + $ok]], ['Colocação inválida', [['colocacao_final' => 11] + $ok]],
            ['não disponível para esta área ou já encerrado', [['sorteio_id' => $dia] + $ok]], ['não disponível para esta área', [['sorteio_id' => 999999999] + $ok]],
            ['não está disponível no site', [['modalidade_id' => 999999999] + $ok]], ['não é deste jogo', [['sorteio_id' => $s->sorteio(2)] + $ok]],
            ['não pode ser vendida', [['modalidade_id' => $s->modalidade['PS'], 'palpites' => ['01x02'], 'colocacao_final' => 5] + $ok]],
            ['Saldo insuficiente', [['valor_centavos' => 501] + $ok]],
            ['o prêmio seria R$ 0,00', [['colocacao_final' => 10, 'valor_centavos' => 2] + $ok]],
        ];
        foreach ($recusas as [$mensagem, $itens]) {
            $n->recusa(422, $mensagem, 'registrar', SJ + ['itens' => $itens, 'chave' => bin2hex(random_bytes(16))]);
        }
        $n->recusa(422, 'Pedido inválido', 'registrar', SJ + ['itens' => [$ok]]);
        $n->acesso = '';
        assertSameValue(401, $n->chamar('registrar', SJ + ['itens' => [$ok], 'chave' => bin2hex(random_bytes(16))])[0]);
        assertSameValue([0, [500, 0]], [sj_apostas('sc_ap2'), sw_saldo('sc_ap2')]);
        assertSameValue(0, (int) fx_pdo()->query("SELECT count(*) FROM public.mov_jb WHERE vendedor_id = {$s->vendedor}")->fetchColumn());
    });
});

test('aposta do site: validar aponta o item errado e o motivo geral sem gravar', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap3', 0);
        $v = $n->ok('validar', SJ + ['itens' => [$s->item(), $s->item('M', '12'), $s->item('D', '12')]]);
        assertSameValue([false, 400, null, [1]], [$v['valida'], $v['total_centavos'], $v['erro_geral'], array_column($v['erros'], 'indice')]);
        assertContainsText('4 dígitos', $v['erros'][0]['mensagem']);
        sc_sql('sc_ap3', "pausado_ate = now() + interval '1 day'");
        assertContainsText('em pausa', $n->ok('validar', SJ + ['itens' => [$s->item()]])['erro_geral']);
        assertSameValue(0, sj_apostas('sc_ap3'));
    });
});

test('aposta do site: conta em pausa não aposta, mas consulta, recupera pela chave e cancela', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap4');
        $chave = bin2hex(random_bytes(16));
        $a = sj_apostar($n, [$s->item()], $chave);
        sc_sql('sc_ap4', "pausado_ate = now() + interval '1 day'");
        $n->recusa(422, 'em pausa', 'registrar', SJ + ['itens' => [$s->item()], 'chave' => bin2hex(random_bytes(16))]);
        assertSameValue($a['id'], sj_apostar($n, [$s->item()], $chave)['id'], 'reenvio da que já valia');
        assertSameValue($a['id'], $n->ok('porChave', SJ + ['chave' => $chave])['id']);
        assertSameValue(null, $n->ok('porChave', SJ + ['chave' => bin2hex(random_bytes(16))]));
        assertSameValue('cancelada', $n->ok('cancelar', SJ + ['id' => $a['id']])['situacao']);
        assertSameValue([100000, 0], sw_saldo('sc_ap4'));

        sc_sql('sc_ap4', 'pausado_ate = NULL');
        sp_parametro('site_aberto', 'N');
        $n->recusa(422, 'fechado', 'registrar', SJ + ['itens' => [$s->item()], 'chave' => bin2hex(random_bytes(16))]);
    });
});

test('aposta do site: a mesma chave em 6 envios simultâneos grava uma aposta e um débito; com outros dados, recusa', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap5');
        $outra = sj_conta('sc_ap5b');
        $chave = bin2hex(random_bytes(16));
        $dados = ['method' => 'registrar', 'itens' => [$s->item()], 'chave' => $chave];
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($n, $dados) {
            $r = sj_http($porta, $n, array_fill(0, 6, $dados));
            assertSameValue([200], array_values(array_unique(array_column($r, 0))), json_encode($r, JSON_UNESCAPED_UNICODE));
            assertSameValue(1, count(array_unique(array_column(array_column($r, 1), 'id'))));
        });
        assertSameValue([1, [99800, 0]], [sj_apostas('sc_ap5'), sw_saldo('sc_ap5')]);
        $n->recusa(422, 'outros dados', 'registrar', ['itens' => [$s->item('M', '9999')]] + SJ + $dados);
        sj_apostar($outra, [$s->item()], $chave); // a chave é de cada pessoa
        assertSameValue(1, sj_apostas('sc_ap5b'));
    });
});

test('aposta do site: 6 apostas simultâneas com saldo para 3 efetivam exatamente 3', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap6', 600);
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($n, $s) {
            $r = sj_http($porta, $n, array_map(fn (int $i) => ['method' => 'registrar', 'itens' => [$s->item()], 'chave' => "aposta-simultanea-{$i}"], range(1, 6)));
            $codigos = array_column($r, 0);
            sort($codigos);
            assertSameValue([200, 200, 200, 422, 422, 422], $codigos);
        });
        assertSameValue([3, [0, 0]], [sj_apostas('sc_ap6'), sw_saldo('sc_ap6')]);
    });
});

test('aposta do site: contra o encerramento, ou entra e é apurada, ou é recusada', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap7');
        $sorteio = $s->sorteio();
        $item = $s->item('M', '4827');
        $painel = fd_outra_conexao();

        // Aposta na frente: o resultado espera por ela.
        $aposta = SiteBanco::transacao(function (PDO $c) use ($item, $painel, $sorteio): int {
            SiteConta::travar($c, sc_id('sc_ap7'));
            $id = SiteAposta::registrar($c, sc_id('sc_ap7'), [$item], 'aposta-na-frente-1');
            $painel->exec("SET lock_timeout = '200ms'");
            assertThrows(fn () => $painel->exec("SELECT 1 FROM public.mov_sorteio WHERE sorteio_id = {$sorteio} FOR NO KEY UPDATE"), 'lock timeout');
            return $id;
        });

        // Resultado na frente: a aposta espera e encontra o sorteio encerrado.
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($n, $item, $painel, $sorteio) {
            $painel->exec('SET lock_timeout = 0');
            $painel->beginTransaction();
            $painel->exec("SELECT 1 FROM public.mov_sorteio WHERE sorteio_id = {$sorteio} FOR NO KEY UPDATE");
            $r = sj_http($porta, $n, [['method' => 'registrar', 'itens' => [$item], 'chave' => 'aposta-atrasada-01']], $painel, function () use ($painel, $sorteio) {
                $painel->exec("UPDATE public.mov_sorteio SET situacao = 'F', numeros_sorteados = '" . SJ_DEZ . "' WHERE sorteio_id = {$sorteio}");
                $painel->commit();
            });
            assertSameValue(422, $r[0][0]);
            assertContainsText('já encerrado', $r[0][1]);
        });
        assertSameValue(1, sj_apostas('sc_ap7'));
        assertSameValue('premiada', $n->ok('detalhe', SJ + ['id' => $aposta])['situacao']);
    });
});

test('aposta do site: cancelar devolve tudo uma vez, só com todos os sorteios abertos e só a própria', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap8', 10000);
        $outro = sj_conta('sc_ap8b', 0);
        [$a, $b] = [$s->sorteio(), $s->sorteio(1, 1)];
        $dupla = sj_apostar($n, [$s->item('M', '4827', ['ratear_sorteios' => [$a, $b], 'valor_centavos' => 1001])]);
        assertSameValue([501, 500], array_column($dupla['itens'], 'total_centavos'));
        $outro->recusa(422, 'não encontrada', 'cancelar', SJ + ['id' => $dupla['id']]);
        $outro->recusa(422, 'não encontrada', 'detalhe', SJ + ['id' => $dupla['id']]);
        $outro->recusa(422, 'não encontrada', 'repetir', SJ + ['id' => $dupla['id']]);
        $outro->recusa(422, 'não encontrada', 'cancelar', SJ + ['id' => (string) $dupla['id']]);

        $c = $n->ok('cancelar', SJ + ['id' => $dupla['id']]);
        assertSameValue(['cancelada', false], [$c['situacao'], $c['pode_cancelar']]);
        $n->ok('cancelar', SJ + ['id' => $dupla['id']]);
        assertSameValue([10000, 0], sw_saldo('sc_ap8'));

        $dupla = sj_apostar($n, [$s->item('M', '4827', ['ratear_sorteios' => [$a, $b], 'valor_centavos' => 1000])]);
        fx_pdo()->exec("UPDATE public.mov_sorteio SET data_sorteio = data_sorteio - 30 WHERE sorteio_id = {$a}");
        assertSameValue(false, $n->ok('detalhe', SJ + ['id' => $dupla['id']])['pode_cancelar']);
        $n->recusa(422, 'não pode mais ser cancelada', 'cancelar', SJ + ['id' => $dupla['id']]);
        assertSameValue([9000, 0], sw_saldo('sc_ap8'));

        // Cancelada não concorre, mesmo com o palpite sorteado.
        fx_pdo()->exec("UPDATE public.mov_sorteio SET data_sorteio = data_sorteio + 30 WHERE sorteio_id = {$a}");
        $s->lancar($a, SJ_DEZ);
        $s->lancar($b, SJ_DEZ);
        SiteApuracao::rodar();
        assertSameValue(0, $n->ok('detalhe', SJ + ['id' => $c['id']])['premio_centavos']);
        assertTrue($n->ok('detalhe', SJ + ['id' => $dupla['id']])['premio_centavos'] > 0, 'a mesma aposta, sem cancelar, ganha');
    });
});

test('aposta do site: desativar o vendedor SITE fecha os jogos e não prende quem quer cancelar', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap11', 1000);
        $id = sj_apostar($n, [$s->item()])['id'];
        fx_pdo()->exec("UPDATE cad_vendedor SET ativo = 'N' WHERE vendedor_id = {$s->vendedor}");
        $n->recusa(422, 'não está disponível no site', 'registrar', SJ + ['itens' => [$s->item()], 'chave' => bin2hex(random_bytes(16))]);
        assertSameValue(true, $n->ok('detalhe', SJ + ['id' => $id])['pode_cancelar']);
        assertSameValue('cancelada', $n->ok('cancelar', SJ + ['id' => $id])['situacao']);
        assertSameValue([1000, 0], sw_saldo('sc_ap11'));
    });
});

test('aposta do site: nem com usuário ligado ao vendedor SITE o app cancela o bilhete, e o painel não cria esse usuário', function () {
    sj_com_jogos(function (SjCenario $s) {
        eg_com_fixture(function (array $f) use ($s) {
            $n = sj_conta('sc_ap20', 1000);
            $id = sj_apostar($n, [$s->item()])['id'];
            $salvar = fn () => eg_como($f['master'], fn () => eg_saida(function () use ($s) {
                $_POST = $campos = ['vendedor_id' => (string) $s->vendedor, 'nome' => 'EG-SITE', 'login' => 'eg_site_login', 'area_id' => (string) $s->area, 'ativo' => 'S',
                    'password' => 'senha-de-teste', 'repassword' => 'senha-de-teste', 'pode_cancelar' => 'S'];
                (new VendedorForm())->onSave($campos);
            }));
            $post = $_POST;
            $saida = $salvar();
            $_POST = $post;
            assertContainsText('Vendedor do site', $saida);
            assertSameValue(0, (int) fx_pdo()->query("SELECT count(*) FROM system_users WHERE login = 'eg_site_login'")->fetchColumn());

            fx_pdo()->exec("UPDATE cad_vendedor SET usuario_id = {$f['admin']}, pode_cancelar = 'S' WHERE vendedor_id = {$s->vendedor}");
            try {
                assertThrows(fn () => BilheteRestService::cancelar(['_auth' => ['id' => $f['admin']], 'bilhete_id' => $id, 'data' => ['bilhete_id' => $id, 'motivo' => 'teste de cancelamento']]), 'só a pessoa cancela');
            } finally {
                fx_pdo()->exec("UPDATE cad_vendedor SET usuario_id = NULL WHERE vendedor_id = {$s->vendedor}");
            }
            assertSameValue([800, 0], sw_saldo('sc_ap20'));
        });
    });
});

test('aposta do site: cadastro SITE desativado durante a espera recusa sem debitar', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap21', 1000);
        $item = $s->item();
        sj_apostar($n, [$item]);
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($n, $item, $s) {
            $c = fd_outra_conexao();
            $c->beginTransaction();
            $c->exec("SELECT 1 FROM site.sorteio_apurado WHERE sorteio_id = {$item['sorteio_id']} FOR UPDATE");
            $r = sj_http($porta, $n, [['method' => 'registrar', 'itens' => [$item], 'chave' => 'cadastro-mudou-na-espera']], $c, function () use ($c, $s) {
                fx_pdo()->exec("UPDATE cad_vendedor SET ativo = 'N' WHERE vendedor_id = {$s->vendedor}");
                $c->commit();
            });
            assertSameValue([422, 'Este jogo não está disponível no site.'], $r[0]);
        });
        assertSameValue([800, 0], sw_saldo('sc_ap21'));
    });
});

test('aposta do site: extração fora da área não prende o dinheiro, e o sorteio com aposta do site não é apagado', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap13', 1000);
        $id = sj_apostar($n, [$s->item()])['id'];
        fx_pdo()->exec("DELETE FROM cfg_area_extracao WHERE area_id = {$s->area} AND extracao_id = {$s->extracao[1]}");
        assertSameValue('cancelada', $n->ok('cancelar', SJ + ['id' => $id])['situacao']);
        $id = sj_apostar($n, [$s->cartela(2, $s->sorteio(2))])['id'];
        // O painel tira da extração o dia da semana dos dois próximos sorteios: só sai o que não tem aposta.
        [$aberto, $depois] = [$s->sorteio(2), $s->sorteio(2, 1)];
        $dias = array_map(fn (array $x) => ['domingo', 'segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado'][(int) date('w', strtotime($x['data_sorteio']))], array_slice(fx_abertos(fx_pdo(), $s->extracao[2]), 0, 2));
        fx_pdo()->exec("UPDATE cad_extracao SET {$dias[0]} = 'N', {$dias[1]} = 'N' WHERE extracao_id = {$s->extracao[2]}");
        $ficou = fn (int $sorteio) => (int) fx_pdo()->query("SELECT count(*) FROM public.mov_sorteio WHERE sorteio_id = {$sorteio}")->fetchColumn();
        assertSameValue([1, 0], [$ficou($aberto), $ficou($depois)]);
        $d = $n->ok('detalhe', SJ + ['id' => $id]);
        assertSameValue([true, 1], [$d['pode_cancelar'], count($d['itens'])]);
        assertSameValue('cancelada', $n->ok('cancelar', SJ + ['id' => $id])['situacao']);
        assertSameValue([1000, 0], sw_saldo('sc_ap13'));
    });
});

test('aposta do site: com aposta aberta no site a maior cartela da banca não muda', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap14', 1000);
        $cartela = $s->cartela(2, $s->sorteio(2));
        $mod = fx_pdo()->query("SELECT * FROM cad_modalidade WHERE modalidade_id = {$cartela['modalidade_id']}")->fetch(PDO::FETCH_ASSOC);
        try {
            $id = sj_apostar($n, [$cartela])['id'];
            assertContainsText('apostas em aberto', mf_salvar_quininha($mod, ['qtd_dezenas_grade' => '81']));
            $n->ok('cancelar', SJ + ['id' => $id]);
            assertContainsText('salva com sucesso', mf_salvar_quininha($mod, ['qtd_dezenas_grade' => '81']));
        } finally { // a cartela maior mudaria os outros testes e a próxima rodada
            $colunas = array_diff(array_keys($mod), ['modalidade_id']);
            fx_pdo()->prepare('UPDATE cad_modalidade SET ' . implode(' = ?, ', $colunas) . " = ? WHERE modalidade_id = {$mod['modalidade_id']}")
                ->execute(array_values(array_intersect_key($mod, array_flip($colunas))));
        }
    });
});

test('aposta do site: a hora limite que passa durante a espera por uma trava recusa a aposta', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap12');
        sj_apostar($n, [$s->item()]); // cria a linha do sorteio em site.sorteio_apurado
        $outra = fd_outra_conexao();
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($n, $s, $outra) {
            $item = $s->item();
            $outra->exec("UPDATE public.cad_extracao SET hora_limite = CAST(clock_timestamp() AT TIME ZONE 'America/Sao_Paulo' + interval '3 seconds' AS time) WHERE extracao_id = {$s->extracao[1]}");
            $outra->beginTransaction();
            $outra->exec("SELECT 1 FROM site.sorteio_apurado WHERE sorteio_id = {$item['sorteio_id']} FOR UPDATE");
            $r = sj_http($porta, $n, [['method' => 'registrar', 'itens' => [$item], 'chave' => 'aposta-que-esperou-1']], $outra, function () use ($outra) {
                sleep(4);
                $outra->commit();
            });
            assertSameValue(422, $r[0][0]);
            assertContainsText('já encerrado', $r[0][1]);
        });
        assertSameValue([1, [99800, 0]], [sj_apostas('sc_ap12'), sw_saldo('sc_ap12')]);
    });
});

test('aposta do site: sorteio remarcado mostra a data nova', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap9');
        [$a, $b] = [$s->sorteio(), $s->sorteio(1, 1)];
        sj_apostar($n, [$s->item()]);
        fx_pdo()->exec("UPDATE public.mov_sorteio SET data_sorteio = data_sorteio + 60 WHERE sorteio_id = {$a}");
        fx_pdo()->exec("UPDATE public.mov_sorteio SET data_sorteio = data_sorteio - 1 WHERE sorteio_id = {$b}");
        sj_apostar($n, [$s->item('M', '1234', ['sorteio_id' => $b])]);
        $r = sj_apostar($n, [$s->item('M', '1234', ['sorteio_id' => $a])]);
        $data = fx_pdo()->query("SELECT data_sorteio::text FROM public.mov_sorteio WHERE sorteio_id = {$a}")->fetchColumn();
        assertContainsText($data, $r['itens'][0]['limite']);
    });
});

test('aposta do site: repetir devolve os itens como foram feitos, também no rateio', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap10');
        $sorteios = [$s->sorteio(), $s->sorteio(1, 1), $s->sorteio(1, 2)];
        $item = $s->item('C', ['123', '456'], ['ratear_sorteios' => $sorteios, 'colocacao_final' => 5, 'rateado' => false, 'valor_centavos' => 100]);
        $r = $n->ok('repetir', SJ + ['id' => sj_apostar($n, [$item])['id']]);
        assertSameValue([true, 0, []], [$r['ratear_extracoes'], $r['ignorados'], $r['avisos']]);
        assertSameValue([['jogo' => 1] + array_intersect_key($item, array_flip(['modalidade_id', 'palpites', 'colocacao_inicial', 'colocacao_final', 'valor_centavos', 'rateado']))], array_map(fn ($i) => array_merge(['jogo' => 1], array_intersect_key($item, $i), $i), $r['itens']));

        fx_pdo()->exec("INSERT INTO cfg_area_limite (area_id, modalidade_id, limite_palpite) VALUES ({$s->area}, {$s->modalidade['C']}, 0.1)");
        $aviso = $n->ok('repetir', SJ + ['id' => (int) fx_pdo()->query('SELECT max(jb_id) FROM site.aposta_usuario WHERE usuario_id = ' . sc_id('sc_ap10'))->fetchColumn()])['avisos'][0];
        assertContainsText('Ajuste o valor antes de apostar.', $aviso);

        foreach ([2, 3, 4] as $jogo) {
            $cartela = $s->cartela($jogo, $s->sorteio($jogo));
            $r = $n->ok('repetir', SJ + ['id' => sj_apostar($n, [$cartela])['id']]);
            assertSameValue([$jogo, $cartela['palpites'], 200, false], [$r['itens'][0]['jogo'], $r['itens'][0]['palpites'], $r['itens'][0]['valor_centavos'], $r['ratear_extracoes']]);
        }
        fx_pdo()->exec("UPDATE cad_modalidade SET ativo = 'N' WHERE modalidade_id = {$s->modalidade['C']}");
        $id = (int) fx_pdo()->query('SELECT min(jb_id) FROM site.aposta_usuario WHERE usuario_id = ' . sc_id('sc_ap10'))->fetchColumn();
        assertSameValue([[], 1], array_slice(array_values(array_intersect_key($n->ok('repetir', SJ + ['id' => $id]), ['itens' => 1, 'ignorados' => 1])), 0, 2));
    });
});

test('aposta do site: JB só com APP_ENV=test, loteria só com o parâmetro, e nada sem área', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap11');
        $jogo = ['class' => 'SiteJogoRestService'];
        $jogos = fn () => array_column((new ScNavegador())->ok('catalogo', $jogo)['jogos'], 'jogo');
        assertSameValue([1, 2, 3, 4], $jogos());
        $cartela = $s->cartela(2, $s->sorteio(2));
        $recusa = fn (array $item) => $n->recusa(422, 'não está disponível no site', 'registrar', SJ + ['itens' => [$item], 'chave' => bin2hex(random_bytes(16))]);
        putenv('APP_ENV=production');
        try {
            assertSameValue([2, 3, 4], $jogos());
            $recusa($s->item());
            assertSameValue([], $n->ok('modalidades', $jogo + ['jogo' => 1])['modalidades']);
            assertSameValue([], $n->ok('sorteios', $jogo + ['jogo' => 1])['sorteios']);
        } finally {
            putenv('APP_ENV=test');
        }
        sp_parametro('aposta_quininha', 'N');
        assertSameValue([1, 3, 4], $jogos());
        $recusa($cartela);
        sp_parametro('aposta_quininha', 'S');
        fx_pdo()->exec("UPDATE cfg_parametros SET ativo_quininha = 'N'");
        assertSameValue([1, 3, 4], $jogos(), 'desligada na banca');
        $recusa($cartela);
        sp_parametro('aposta_vendedor', '0');
        assertSameValue([], $jogos());
        $recusa($s->item());
    });
});

test('aposta do site: catálogo, sorteios e modalidades vêm do painel', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = new ScNavegador();
        $jogo = ['class' => 'SiteJogoRestService'];
        $c = $n->ok('catalogo', $jogo);
        assertSameValue(['Jogo do Bicho', $s->sorteio()], [$c['jogos'][0]['nome'], $c['jogos'][0]['proximo']['sorteio_id']]);
        assertTrue(abs(time() - strtotime($c['atualizado_em'])) < 60);
        fx_pdo()->exec("UPDATE int_jogo SET ativo = 'N' WHERE filtro_banca = 3");
        try {
            assertSameValue([1, 2, 4], array_column($n->ok('catalogo', $jogo)['jogos'], 'jogo'), 'jogo sem modalidade ativa não aparece');
        } finally {
            fx_pdo()->exec("UPDATE int_jogo SET ativo = 'S' WHERE filtro_banca = 3");
        }
        // Com a 2ª faixa zerada, a trigger paga a 3ª a quem acerta todas menos uma.
        $quininha = $s->cartela(2, $s->sorteio(2))['modalidade_id'];
        $faixas = fx_pdo()->query("SELECT multiplicador_colocacao_01 AS a, multiplicador_colocacao_02 AS b, multiplicador_colocacao_03 AS c FROM cad_modalidade WHERE modalidade_id = {$quininha}")->fetch();
        fx_pdo()->exec("UPDATE cad_modalidade SET multiplicador_colocacao_02 = 0, multiplicador_colocacao_03 = 7 WHERE modalidade_id = {$quininha}");
        try {
            assertSameValue([(float) $faixas['a'], 7.0, 7.0], array_map('floatval', array_column($n->ok('modalidades', $jogo + ['jogo' => 2])['modalidades'], 'premios', 'modalidade_id')[$quininha]));
        } finally {
            fx_pdo()->prepare('UPDATE cad_modalidade SET multiplicador_colocacao_02 = ?, multiplicador_colocacao_03 = ? WHERE modalidade_id = ?')->execute([$faixas['b'], $faixas['c'], $quininha]);
        }
        $abertos = $n->ok('sorteios', $jogo + ['jogo' => 1])['sorteios'];
        assertSameValue(array_column(fx_abertos(fx_pdo(), $s->extracao[1]), 'sorteio_id'), array_column($abertos, 'sorteio_id'));
        assertSameValue([10, fx_hoje() . 'T23:59:59-03:00'], [$abertos[0]['premios'], $abertos[0]['limite']]);
        foreach ([null, '1', 5, 99] as $errado) {
            $n->recusa(422, 'Jogo não encontrado', 'sorteios', $jogo + ['jogo' => $errado]);
        }

        $ler = fn (int $j = 1) => array_column($n->ok('modalidades', $jogo + ['jogo' => $j])['modalidades'], null, 'sigla');
        assertTrue(!isset($ler()['PS']), 'sem apuração não aparece');
        assertSameValue([4, 100, null, []], [$ler()['M']['digitos'], (int) $ler()['M']['multiplicador'], $ler()['M']['dezenas'], $ler()['M']['extracoes_recusadas']]);
        $m = $s->modalidade['M'];
        fx_pdo()->exec("INSERT INTO cfg_area_cotacao (area_id, modalidade_id, extracao_id, multiplicador) VALUES ({$s->area}, {$m}, {$s->extracao[1]}, 90)");
        assertSameValue(null, $ler()['M']['multiplicador'], 'muda conforme a extração');
        fx_pdo()->exec("INSERT INTO cfg_area_cotacao (area_id, modalidade_id, multiplicador) VALUES ({$s->area}, {$m}, 80)");
        assertSameValue(80, (int) $ler()['M']['multiplicador'], 'a da área vence');
        fx_pdo()->exec("INSERT INTO cfg_extracao_modalidade (extracao_id, modalidade_id) VALUES ({$s->extracao[1]}, {$s->modalidade['C']})");
        assertSameValue([[$s->extracao[1]], []], [$ler()['M']['extracoes_recusadas'], $ler()['C']['extracoes_recusadas']]);
        fx_pdo()->exec("INSERT INTO cfg_area_limite (area_id, modalidade_id, limite_palpite) VALUES ({$s->area}, {$m}, 12.5)");
        assertSameValue(1250, $ler()['M']['limite_centavos']);
        $quina = $ler(2)['QUI'];
        assertSameValue([null, 3], [$quina['multiplicador'], count($quina['premios'])]);
        assertTrue($quina['dezenas']['marcar'] >= 13 && $quina['dezenas']['grade'] === 80);
    });
});

test('aposta do site: lista filtra por situação e pagina; exportar e excluir conhecem as apostas', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap12', 10000);
        $ids = [];
        for ($i = 0; $i < 22; $i++) {
            $ids[] = sj_apostar($n, [$s->item('M', '4827', ['valor_centavos' => 100])])['id'];
        }
        $pagina = $n->ok('lista', SJ);
        assertSameValue([20, $ids[2]], [count($pagina['itens']), $pagina['proxima']]);
        assertSameValue([[$ids[1], $ids[0]], null], [array_column(($fim = $n->ok('lista', SJ + ['depois' => $pagina['proxima']]))['itens'], 'id'), $fim['proxima']]);
        $n->ok('cancelar', SJ + ['id' => $ids[0]]);
        assertSameValue([$ids[0]], array_column($n->ok('lista', SJ + ['situacao' => 'cancelada'])['itens'], 'id'));
        assertSameValue([], $n->ok('lista', SJ + ['situacao' => 'premiada'])['itens']);
        $n->recusa(422, 'Filtro inválido', 'lista', SJ + ['situacao' => 'x']);
        assertSameValue(22, count($n->ok('exportar')['apostas']));

        fx_pdo()->exec('UPDATE site.carteira SET disponivel_centavos = 0 WHERE usuario_id = ' . sc_id('sc_ap12'));
        $n->recusa(422, 'esperando resultado', 'excluir', ['senha' => SC_SENHA]);
        fx_pdo()->exec('UPDATE site.carteira SET disponivel_centavos = 7900 WHERE usuario_id = ' . sc_id('sc_ap12'));
        $s->lancar($s->sorteio(), SJ_DEZ);
        assertSameValue(20, count($n->ok('lista', SJ + ['situacao' => 'premiada'])['itens']));
        assertSameValue([7900 + 21 * 10000, 0], sw_saldo('sc_ap12'));
    });
});

test('aposta do site: milhar brinde segue o painel e não é cobrada', function () {
    sj_com_jogos(function (SjCenario $s) {
        $n = sj_conta('sc_ap13');
        fx_pdo()->exec("UPDATE cfg_parametros SET ativo_milharpremiada = 'S'");
        assertSameValue([false], array_column(sj_apostar($n, [$s->item('M', '1234', ['valor_centavos' => 1999])])['itens'], 'brinde'));
        $a = sj_apostar($n, [$s->item('M', '1234', ['valor_centavos' => 2000])]);
        assertSameValue([[false, true], [2000, 0], 50000], [array_column($a['itens'], 'brinde'), array_column($a['itens'], 'total_centavos'), $a['itens'][1]['previsao_centavos']]);
        assertSameValue([100000 - 3999, 0], sw_saldo('sc_ap13'));
        assertSameValue(1, count($n->ok('repetir', SJ + ['id' => $a['id']])['itens']), 'o brinde não se repete');
        $s->lancar($s->sorteio(), $a['itens'][1]['palpites'][0] . ',0001,0002,0003,0004,0005,0006,0007,0008,0009');
        assertSameValue(50000, $n->ok('detalhe', SJ + ['id' => $a['id']])['itens'][1]['premio_centavos']);
    });
});
