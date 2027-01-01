<?php

declare(strict_types=1);

/** Painel do site: permissão, parâmetros, pessoas, ajuste de saldo, saúde, suporte e auditoria. Usa sw_*, sc_*, sn_*, eg_* e tl_tela(). */

/** Pessoa com carteira e operadores: `$f` traz master, admin e gerente (usuarios[0]). */
function pn_com_painel(callable $fn): void
{
    sw_com_carteira(fn (object $ip) => eg_com_fixture(function (array $f) use ($fn, $ip) {
        $f['admin2'] = eg_usuario('pn_admin2_' . uniqid(), [SystemGroup::ADMIN_GROUP_ID]);
        $verbo = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            $fn($f, $ip);
        } finally {
            $_SERVER['REQUEST_METHOD'] = $verbo;
            fx_pdo()->exec("DELETE FROM system_user_group WHERE system_user_id = {$f['admin2']}");
            fx_pdo()->exec("DELETE FROM system_users WHERE id = {$f['admin2']}");
        }
    }));
}

/** @return list<array<string, mixed>> */
function pn_auditoria(string $evento): array
{
    $st = fx_pdo()->prepare('SELECT operador_id, usuario_id, alvo, antes, depois, motivo FROM site.auditoria_operador WHERE evento = ? ORDER BY registro_id DESC');
    $st->execute([$evento]);
    return $st->fetchAll();
}

/** Chave nova a cada pedido; o reenvio repete a do primeiro. */
function pn_suporte(array $dados = []): array
{
    return ['class' => 'SiteSuporteRestService'] + $dados + ['chave' => bin2hex(random_bytes(16))];
}

/** @return list<string> */
function pn_telas(): array
{
    return array_map(fn (string $a) => basename($a, '.php'), glob(dirname(__DIR__, 2) . '/app/control/site/*.php') ?: []);
}

test('painel do site: toda tela é só de Master e Administrador, no cadastro e no servidor', function () {
    pn_com_painel(function (array $f) {
        $telas = pn_telas();
        assertTrue(count($telas) >= 9, implode(', ', $telas));
        foreach ($telas as $classe) {
            $grupos = fx_pdo()->query("SELECT gp.system_group_id FROM system_group_program gp JOIN system_program p ON p.id = gp.system_program_id WHERE p.controller = '{$classe}' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
            assertSameValue([1, 6], array_map('intval', $grupos), "grupos de {$classe}");
        }
        $vendedor = eg_usuario('pn_vend_' . uniqid(), [SystemGroup::VENDEDOR_GROUP_ID]);
        try {
            foreach ([$f['usuarios'][0], $vendedor] as $uid) {
                eg_como($uid, function () use ($telas) {
                    foreach ($telas as $classe) {
                        assertTrue(!SystemPermission::checkPermission($classe), "{$classe} pelo endereço");
                        // Mesmo com a tela liberada por engano, o servidor recusa cada método público.
                        assertContainsText('Só Master e Administrador', eg_saida(fn () => (new $classe())->show()), $classe);
                        foreach ((new ReflectionClass($classe))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                            if ($m->getDeclaringClass()->getName() !== $classe || !str_starts_with($m->getName(), 'on')) {
                                continue;
                            }
                            $param = ['acao' => 'assumir', 'registro' => 1, 'id' => 1, 'token' => OperadorSite::token(), 'texto' => 'x', 'motivo' => 'x'];
                            $saida = eg_saida(fn () => $m->isStatic() ? $m->invoke(null, $param) : $m->invoke(new $classe(), $param));
                            assertContainsText('Só Master e Administrador', $saida, "{$classe}::{$m->getName()}");
                        }
                    }
                });
            }
        } finally {
            fx_pdo()->exec("DELETE FROM system_user_group WHERE system_user_id = {$vendedor}");
            fx_pdo()->exec("DELETE FROM system_users WHERE id = {$vendedor}");
        }
    });
});

test('painel do site: o papel do site não alcança auditoria do operador, ajuste, parâmetro nem bloqueio', function () {
    ss_negado('SELECT 1 FROM site.auditoria_operador');
    ss_negado("INSERT INTO site.auditoria_operador (operador_id, evento) VALUES (1, 'x')");
    ss_negado('SELECT motivo FROM site.ajuste');
    ss_negado("INSERT INTO site.ajuste (usuario_id, valor_centavos, motivo, evidencia, pedido_por) VALUES (1, 1, 'x', 'x', 1)");
    ss_negado("UPDATE site.ajuste SET situacao = 'aprovado'");
    ss_negado('UPDATE site.usuario SET bloqueado_em = NULL');
    ss_negado("INSERT INTO site.chamado_mensagem (chamado_id, texto, operador_id) VALUES (1, 'x', 1)");
    ss_negado("UPDATE site.chamado_mensagem SET texto = 'x'");
    foreach (['UPDATE site.auditoria_operador SET motivo = NULL', 'DELETE FROM site.auditoria_operador', 'TRUNCATE site.auditoria_operador'] as $sql) {
        assertThrows(fn () => fx_pdo()->exec($sql), 'só aceita inserção');
    }
});

test('parâmetros do site: muda só o que é válido, guarda antigo e novo, e só o Master abre', function () {
    pn_com_painel(function (array $f) {
        $ler = fn () => SiteBanco::painel(fn (PDO $c) => SiteParametro::ler($c));
        $antes = eg_como($f['admin'], $ler);
        $salvar = fn (array $troca) => SiteParametro::salvar($troca + $ler(), SiteParametro::versao($ler()));
        eg_como($f['usuarios'][0], fn () => assertThrows(fn () => $salvar(['saque_dia' => '100']), 'Só Master e Administrador'));
        eg_como($f['admin'], function () use ($salvar, $ler, $f, $antes) {
            $total = count(pn_auditoria('parametro'));
            $salvar([]);
            assertSameValue($total, count(pn_auditoria('parametro')), 'sem mudança não audita');
            $salvar(['deposito_maximo' => '60000', 'aposta_quininha' => 'S']);
            assertSameValue(['60000', 'S'], [$ler()['deposito_maximo'], $ler()['aposta_quininha']]);
            $a = pn_auditoria('parametro');
            assertSameValue($total + 2, count($a));
            $maximo = array_values(array_filter($a, fn ($l) => $l['alvo'] === 'deposito_maximo'))[0];
            assertSameValue([$f['admin'], $antes['deposito_maximo'], '60000'], [$maximo['operador_id'], $maximo['antes'], $maximo['depois']]);
            foreach ([
                ['deposito_minimo' => '99'], ['deposito_minimo' => '60001'], ['deposito_dia' => '59999'], ['saque_minimo' => '0'], ['saque_dia' => '1'],
                ['saque_prazo_dias' => '0'], ['saque_prazo_dias' => '31'], ['deposito_dia' => '1000000000'], ['deposito_dia' => '-5'], ['deposito_dia' => 'x'], ['aposta_seninha' => 'talvez'],
            ] as $ruim) {
                assertThrows(fn () => $salvar($ruim), '');
            }
            assertThrows(fn () => SiteParametro::salvar($ler(), 'antiga'), 'mudaram');
            // Fechar é urgência e qualquer operador faz; abrir é do Master.
            $salvar(['site_aberto' => 'N', 'deposito_aberto' => 'N']);
            assertThrows(fn () => $salvar(['site_aberto' => 'S']), 'Só o Master');
            assertThrows(fn () => $salvar(['deposito_aberto' => 'S']), 'Só o Master');
            assertSameValue('N', $ler()['site_aberto']);
            assertThrows(fn () => SiteParametro::salvar(['aposta_vendedor' => '1'] + $ler(), SiteParametro::versao($ler())), 'inválido');
        });
        eg_como($f['master'], function () use ($salvar, $ler) {
            $salvar(['site_aberto' => 'S', 'deposito_aberto' => 'S']);
            assertSameValue(['S', 'S'], [$ler()['site_aberto'], $ler()['deposito_aberto']]);
        });
    });
});

test('pessoas do site: bloquear encerra as sessões na chamada seguinte, com motivo na auditoria', function () {
    pn_com_painel(function (array $f) {
        $n = sc_conta('pn_bloq');
        $id = sc_id('pn_bloq');
        $n->ok('me');
        eg_como($f['usuarios'][0], fn () => assertThrows(fn () => PessoaSite::bloquear($id, 'x'), 'Só Master e Administrador'));
        eg_como($f['admin'], function () use ($n, $id, $f) {
            assertThrows(fn () => PessoaSite::bloquear($id, ' '), 'motivo');
            PessoaSite::bloquear($id, 'Fraude');
            $n->recusa(401, 'Entre na sua conta', 'me');
            $n->recusa(422, 'Conta bloqueada', 'entrar', ['login' => 'pn_bloq', 'senha' => SC_SENHA]);
            assertThrows(fn () => PessoaSite::bloquear($id, 'De novo'), 'já está bloqueada');
            assertSameValue([$f['admin'], $id, 'Fraude'], [pn_auditoria('bloqueou')[0]['operador_id'], pn_auditoria('bloqueou')[0]['usuario_id'], pn_auditoria('bloqueou')[0]['motivo']]);
            PessoaSite::desbloquear($id, 'Engano');
            assertThrows(fn () => PessoaSite::desbloquear($id, 'x'), 'não está bloqueada');
            $n->recusa(401, 'Entre na sua conta', 'me');
            $n->ok('entrar', ['login' => 'pn_bloq', 'senha' => SC_SENHA]);
            PessoaSite::encerrarSessoes($id, 'Aparelho perdido');
            $n->recusa(401, 'Entre na sua conta', 'me');
            assertSameValue('Engano', pn_auditoria('desbloqueou')[0]['motivo']);
            assertSameValue('Aparelho perdido', pn_auditoria('encerrou_sessoes')[0]['motivo']);
            assertThrows(fn () => PessoaSite::bloquear(0, 'x'), 'não encontrada');
        });
    });
});

test('pessoas do site: reenviar código só para quem não confirmou, sem mostrar o código', function () {
    pn_com_painel(function (array $f) {
        sc_conta('pn_conf');
        (new ScNavegador())->ok('cadastrar', sc_dados('pn_novo'));
        $id = sc_id('pn_novo');
        eg_como($f['admin'], function () use ($id) {
            assertThrows(fn () => PessoaSite::reenviarCodigo(sc_id('pn_conf')), 'já confirmou');
            assertThrows(fn () => PessoaSite::reenviarCodigo($id), 'Aguarde');
            fx_pdo()->exec("UPDATE site.codigo_email SET criado_em = now() - interval '2 minutes' WHERE usuario_id = {$id}");
            $enviados = count(ScNavegador::$emails);
            PessoaSite::reenviarCodigo($id);
            assertSameValue($enviados + 1, count(ScNavegador::$emails));
            $codigo = ScNavegador::codigo();
            assertTrue(!str_contains((string) json_encode(pn_auditoria('reenviou_codigo')), $codigo));
        });
    });
});

test('ajuste de saldo: um pede, outro aprova; vira lançamento uma vez só e aparece no extrato', function () {
    pn_com_painel(function (array $f) {
        $n = sc_conta('pn_aj');
        $id = sc_id('pn_aj');
        eg_como($f['usuarios'][0], fn () => assertThrows(fn () => AjusteSaldo::pedir($id, 100, 'a', 'b'), 'Só Master e Administrador'));
        [$a, $b] = eg_como($f['admin'], function () use ($id) {
            assertThrows(fn () => AjusteSaldo::pedir($id, 0, 'a', 'b'), 'valor');
            assertThrows(fn () => AjusteSaldo::pedir($id, 100, '', 'b'), 'motivo');
            assertThrows(fn () => AjusteSaldo::pedir($id, 100, 'a', ''), 'evidência');
            $a = AjusteSaldo::pedir($id, 1500, 'Prêmio não lançado', 'Chamado 9');
            assertThrows(fn () => AjusteSaldo::aprovar($a), 'Outro operador');
            return [$a, AjusteSaldo::pedir($id, -2000, 'Crédito em dobro', 'Lançamento 3')];
        });
        assertSameValue([0, 0], sw_saldo('pn_aj'), 'pedir não movimenta');
        eg_como($f['admin2'], function () use ($a, $b, $id, $f) {
            AjusteSaldo::aprovar($a);
            assertThrows(fn () => AjusteSaldo::aprovar($a), 'já foi decidido');
            assertThrows(fn () => AjusteSaldo::recusar($a, 'x'), 'já foi decidido');
            assertSameValue([1500, 0], sw_saldo('pn_aj'));
            assertThrows(fn () => AjusteSaldo::aprovar($b), 'Saldo insuficiente');
            AjusteSaldo::recusar($b, 'Sem prova');
            assertSameValue([1500, 0], sw_saldo('pn_aj'));
            assertSameValue([$f['admin2'], $id, 'Prêmio não lançado'], [pn_auditoria('ajuste_aprovado')[0]['operador_id'], pn_auditoria('ajuste_aprovado')[0]['usuario_id'], pn_auditoria('ajuste_aprovado')[0]['motivo']]);
        });
        // O Master que pediu também não aprova.
        $c = eg_como($f['master'], fn () => AjusteSaldo::pedir($id, -500, 'Correção', 'Doc'));
        eg_como($f['master'], fn () => assertThrows(fn () => AjusteSaldo::aprovar($c), 'Outro operador'));
        eg_como($f['admin'], fn () => AjusteSaldo::aprovar($c));
        assertSameValue([1000, 0], sw_saldo('pn_aj'));
        $itens = $n->ok('extrato', sw_api(['tipo' => 'ajuste']))['itens'];
        assertSameValue([[-500, null], [1500, null]], array_map(fn ($i) => [$i['valor_centavos'], $i['operacao']], $itens));
        assertSameValue([], CarteiraConferencia::conferir()['diferencas']);
        assertThrows(fn () => SiteBanco::transacao(fn (PDO $c) => Carteira::lancar($c, $id, 'ajuste', 700, 'forjado:0')), 'só pelo painel');
        assertSameValue([1000, 0], sw_saldo('pn_aj'));
        // Lançamento de ajuste sem aprovação é diferença.
        SiteBanco::painel(fn (PDO $c) => Carteira::lancar($c, $id, 'ajuste', 700, 'forjado:1'));
        assertContainsText('Ajuste sem aprovação', implode(' ', CarteiraConferencia::conferir()['diferencas']));
        fx_pdo()->exec("DELETE FROM site.carteira_lancamento WHERE chave = 'forjado:1'");
        fx_pdo()->exec("UPDATE site.carteira SET disponivel_centavos = 1000 WHERE usuario_id = {$id}");
    });
});

test('carteira no painel: ação de saque e de estorno entra na auditoria do operador', function () {
    pn_com_painel(function (array $f) {
        $n = sc_conta('pn_aud');
        sw_creditar('pn_aud', 10000);
        $d = sw_depositar($n);
        Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc');
        $s = $n->ok('sacar', sw_saque())['id'];
        eg_como($f['admin'], function () use ($s, $d, $f) {
            Saque::assumir($s);
            Saque::recusar($s, 'Titular diferente');
            $r = pn_auditoria('saque_recusado')[0];
            assertSameValue([$f['admin'], "saque {$s}", 'pagando', 'recusado', 'Titular diferente'], [$r['operador_id'], $r['alvo'], $r['antes'], $r['depois'], $r['motivo']]);
            Deposito::pedirEstorno((int) sw_pagamento($d['id'])['pagamento_id'], 'Pediu de volta');
            $r = pn_auditoria('estorno')[0];
            assertSameValue(["depósito {$d['id']}", 'creditado', 'estornar', 'Pediu de volta'], [$r['alvo'], $r['antes'], $r['depois'], $r['motivo']]);
            Deposito::cancelarEstorno((int) sw_pagamento($d['id'])['pagamento_id']);
        });
    });
});

test('saúde do site: tarefa parada vira alerta em 5 minutos; erro e medição sem dado da pessoa', function () {
    pn_com_painel(function (array $f) {
        $guardadas = fx_pdo()->query('SELECT * FROM site.tarefa')->fetchAll();
        fx_pdo()->exec('DELETE FROM site.tarefa');
        fx_pdo()->exec('DELETE FROM site.erro_hora');
        fx_pdo()->exec('DELETE FROM site.medicao');
        try {
            $agora = new DateTimeImmutable();
            $alertas = fn (string $daqui = '+0 seconds') => implode(' | ', eg_como($f['admin'], fn () => SiteSaude::quadro($agora->modify($daqui)))['alertas']);
            assertContainsText('Apuração das apostas nunca rodou', $alertas());
            SiteSaude::bater('apurar-site');
            SiteSaude::bater('conferir-carteira');
            assertTrue(!str_contains($alertas(), 'Apuração das apostas'), $alertas());
            assertContainsText('Apuração das apostas parada', $alertas('+211 seconds'));
            assertTrue(!str_contains($alertas('+301 seconds'), 'Conferência da carteira'));
            SiteSaude::bater('apurar-site', 2);
            assertContainsText('2 sorteio(s) com falha', $alertas());
            assertContainsText('Comunidade: pontos e ranking nunca rodou', $alertas());
            SiteSaude::bater('fechar-ranking', 1);
            assertContainsText('Comunidade: 1 falha(s)', $alertas());
            SiteSaude::bater('arquivo-recebidos', 3);
            SiteSaude::bater('conferir-carteira');
            assertContainsText('recebidos da InfinitePay: 3 diferença(s)', $alertas(), 'a execução seguinte, sem arquivo, não apaga');
            SiteSaude::bater('arquivo-recebidos');
            SiteSaude::bater('conferir-carteira', 201, ['diferencas' => array_fill(0, 201, 'Saldo diferente'), 'pendencias' => ['Saque vence hoje']]);
            $q = eg_como($f['admin'], fn () => SiteSaude::quadro($agora));
            assertSameValue([200, ['Saque vence hoje']], [count($q['conferencia']['diferencas']), $q['conferencia']['pendencias']], 'a tela mostra o que a tarefa guardou');
            assertContainsText('201 diferença(s) na carteira', $alertas());
            SiteSaude::bater('conferir-carteira');

            $mapa = ['SiteStatusRestService' => ['info' => 'publico'], 'PnQuebra' => ['cair' => 'publico']];
            assertSameValue(500, SitePorta::atender(['class' => 'PnQuebra', 'method' => 'cair'], $mapa)[0]);
            SitePorta::atender(['class' => 'PnQuebra', 'method' => 'cair'], $mapa);
            assertSameValue([['PnQuebra::cair', 2]], fx_pdo()->query('SELECT origem, contagem FROM site.erro_hora')->fetchAll(PDO::FETCH_NUM));

            $v = new ScNavegador();
            $medir = fn (array $d) => ['class' => 'SiteSaudeRestService'] + $d;
            foreach (range(1, 4) as $i) {
                $v->ok('medir', $medir(['tela' => '/apostas/:id', 'lcp_ms' => $i * 1000, 'inp_ms' => null, 'cls' => 0.05]));
            }
            foreach ([['tela' => '/apostas/12', 'lcp_ms' => 1], ['tela' => 'x', 'lcp_ms' => 1], ['tela' => '/', 'lcp_ms' => -1], ['tela' => '/', 'lcp_ms' => '1'], ['tela' => '/', 'cls' => 'x'], ['tela' => '/'], ['tela' => ['/'], 'lcp_ms' => 1]] as $ruim) {
                $v->recusa(422, 'inválida', 'medir', $medir($ruim));
            }
            $v->ok('medir', $medir(['tela' => '/suporte/joaosantos', 'inp_ms' => 10]));
            assertSameValue(['/apostas/:id', '/outra'], fx_pdo()->query('SELECT DISTINCT tela FROM site.medicao ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN));
            $relatar = fn (array $troca = []) => $medir($troca + ['tela' => '/apostas/:id', 'nome' => 'TypeError', 'onde' => 'assets/index-Ab_1.js:1:234']);
            $v->ok('relatar', $relatar());
            $v->ok('relatar', $relatar(['tela' => '/maria', 'nome' => 'TempoEsgotado', 'onde' => 'SiteApostaRestService::registrar']));
            $v->ok('relatar', $relatar(['onde' => null]));
            foreach ([['tela' => '/apostas/12'], ['nome' => 'MariaSilva'], ['nome' => null], ['onde' => 'https://x.com/a.js:1:1'], ['onde' => 'SiteSaude::limpar'], ['onde' => ['x']]] as $troca) {
                $v->recusa(422, 'inválido', 'relatar', $relatar($troca));
            }
            assertSameValue(
                ['Tela /apostas/:id: TypeError', 'Tela /apostas/:id: TypeError em assets/index-Ab_1.js:1:234', 'Tela /outra: TempoEsgotado em SiteApostaRestService::registrar'],
                fx_pdo()->query("SELECT origem FROM site.erro_hora WHERE origem LIKE 'Tela%' ORDER BY origem COLLATE \"C\"")->fetchAll(PDO::FETCH_COLUMN)
            );
            $q = eg_como($f['admin'], fn () => SiteSaude::quadro($agora));
            assertSameValue([3000, 10, 0.05], [$q['medicoes']['lcp_ms'], $q['medicoes']['inp_ms'], round($q['medicoes']['cls'], 2)]);
            assertContainsText('LCP', implode(' ', $q['alertas']));
            assertSameValue(['medicao_id', 'tela', 'lcp_ms', 'inp_ms', 'cls', 'criado_em'], fx_pdo()->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'site' AND table_name = 'medicao' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN));

            fx_pdo()->exec("UPDATE site.medicao SET criado_em = now() - interval '31 days'");
            fx_pdo()->exec("UPDATE site.erro_hora SET hora = hora - interval '31 days'");
            SiteSaude::limpar();
            assertSameValue([0, 0], fx_pdo()->query('SELECT (SELECT count(*) FROM site.medicao), (SELECT count(*) FROM site.erro_hora)')->fetch(PDO::FETCH_NUM));
        } finally {
            fx_pdo()->exec('DELETE FROM site.tarefa');
            foreach ($guardadas as $t) {
                fx_pdo()->prepare('INSERT INTO site.tarefa (nome, rodou_em, falhas, resultado) VALUES (?, ?, ?, ?)')->execute(array_values($t));
            }
        }
    });
});

test('alerta do site: um aviso no sino do Master por alerta, e o painel aberto recebe a lista', function () {
    pn_com_painel(function (array $f) {
        $c = fx_pdo();
        $guardadas = $c->query('SELECT * FROM site.tarefa')->fetchAll();
        $antes = (int) $c->query('SELECT COALESCE(max(id), 0) FROM system_notification')->fetchColumn();
        $doMaster = fn (int $uid) => $c->query("SELECT message FROM system_notification WHERE id > {$antes} AND system_user_to_id = {$uid} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $c->exec('DELETE FROM site.tarefa; DELETE FROM site.alerta; DELETE FROM site.medicao');
        try {
            $agora = new DateTimeImmutable();
            SiteSaude::bater('apurar-site');
            SiteSaude::bater('fechar-ranking');
            SiteSaude::bater('conferir-carteira', 2);
            SiteSaude::vigiar($agora);
            SiteSaude::bater('conferir-carteira', 3);
            assertSameValue(['carteira' => '3 diferença(s) na carteira'], array_intersect_key(SiteSaude::vigiar($agora), ['carteira' => 1]));
            assertSameValue(['2 diferença(s) na carteira'], preg_grep('/carteira/', $doMaster($f['master'])), 'o mesmo alerta avisa uma vez');
            assertSameValue([], $doMaster($f['admin']), 'o Administrador não tem o sino');
            SiteSaude::bater('conferir-carteira');
            assertTrue(!isset(SiteSaude::vigiar($agora)['carteira']));
            SiteSaude::bater('conferir-carteira', 1);
            SiteSaude::vigiar($agora);
            assertSameValue(2, count(preg_grep('/carteira/', $doMaster($f['master'])) ?: []), 'resolvido e de volta, avisa de novo');

            SiteSaude::bater('conferir-carteira', 9);
            assertSameValue('1 diferença(s) na carteira', SiteSaude::vigiar($agora, 50)['carteira'], 'leitura recente serve a todos os painéis');
            $painel = json_decode(eg_como($f['admin'], fn () => eg_saida(fn () => SiteSaudeView::onAlertas())), true);
            $lida = preg_grep('/^carteira /', array_keys($painel));
            assertSameValue('1 diferença(s) na carteira', $painel[reset($lida)]);

            $c->exec('ALTER TABLE site.medicao RENAME TO medicao_fora');
            try {
                SiteBanco::painel(fn (PDO $p) => $p->exec("DELETE FROM tarefa WHERE nome = 'vigiar'"));
                eg_como($f['admin'], function () {
                    assertContainsText('Não foi possível ler', (string) implode(json_decode(eg_saida(fn () => SiteSaudeView::onAlertas()), true)));
                    assertContainsText('Nova tentativa em um minuto', eg_saida(fn () => (new SiteSaudeView())->show()));
                });
            } finally {
                $c->exec('ALTER TABLE site.medicao_fora RENAME TO medicao');
            }
        } finally {
            $c->exec("DELETE FROM system_notification WHERE id > {$antes}");
            $c->exec('DELETE FROM site.tarefa; DELETE FROM site.alerta');
            foreach ($guardadas as $t) {
                $c->prepare('INSERT INTO site.tarefa (nome, rodou_em, falhas, resultado) VALUES (?, ?, ?, ?)')->execute(array_values($t));
            }
        }
    });
});

class PnQuebra
{
    public static function cair(array $p): never
    {
        throw new RuntimeException('caiu');
    }
}

test('suporte: a pessoa abre e responde, a equipe responde e encerra, e ninguém vê o chamado do outro', function () {
    pn_com_painel(function (array $f) {
        $n = sc_conta('pn_sup');
        $outro = sc_conta('pn_outro');
        $pedido = pn_suporte(['assunto' => 'saque', 'texto' => "  Meu saque\nnão chegou  "]);
        $c = $n->ok('abrir', $pedido);
        assertSameValue(['saque', 'aberto', [["Meu saque\nnão chegou", false]]], [$c['assunto'], $c['situacao'], array_map(fn ($m) => [$m['texto'], $m['da_equipe']], $c['mensagens'])]);
        assertSameValue($c['id'], $n->ok('abrir', $pedido)['id'], 'reenvio depois de resposta perdida');
        foreach ([['assunto' => 'x'], ['texto' => ' '], ['texto' => str_repeat('a', 2001)], ['texto' => ['x']], ['texto' => "\xff"], ['chave' => 'curta'], ['chave' => null]] as $troca) {
            $n->recusa(422, '', 'abrir', $troca + $pedido);
        }
        foreach (['detalhe' => [], 'responder' => ['texto' => 'oi']] as $metodo => $dados) {
            $outro->recusa(422, 'Chamado não encontrado', $metodo, pn_suporte(['id' => $c['id']] + $dados));
        }
        $n->recusa(422, 'outros dados', 'abrir', ['assunto' => 'conta'] + $pedido);
        $n->recusa(422, 'outros dados', 'responder', ['id' => $c['id']] + $pedido);
        assertSameValue([], $outro->ok('lista', pn_suporte()));
        $outroChamado = $n->ok('abrir', pn_suporte(['assunto' => 'conta', 'texto' => 'b']))['id'];
        $n->ok('abrir', pn_suporte(['assunto' => 'conta', 'texto' => 'c']));
        $n->recusa(422, '3 chamados abertos', 'abrir', pn_suporte(['assunto' => 'conta', 'texto' => 'd']));

        eg_como($f['usuarios'][0], fn () => assertThrows(fn () => SiteSuporte::atender($c['id'], 'x'), 'Só Master e Administrador'));
        eg_como($f['admin'], function () use ($c) {
            assertThrows(fn () => SiteSuporte::atender($c['id'], ''), 'mensagem');
            SiteSuporte::atender($c['id'], 'Já pagamos.');
        });
        $visto = $n->ok('detalhe', pn_suporte(['id' => $c['id']]));
        assertSameValue(['respondido', ['texto' => 'Já pagamos.', 'da_equipe' => true]], [$visto['situacao'], array_diff_key($visto['mensagens'][1], ['id' => 1, 'criada_em' => 1])]);
        $aviso = $n->ok('lista', SN)[0];
        assertSameValue(['suporte', "/suporte/{$c['id']}"], [$aviso['tipo'], $aviso['destino']]);
        assertTrue(!str_contains($aviso['texto'], 'pagamos'), 'o texto não vai para a tela bloqueada');
        $resposta = pn_suporte(['id' => $c['id'], 'texto' => 'Obrigado']);
        $r = $n->ok('responder', $resposta);
        assertSameValue(['aberto', 3], [$r['situacao'], count($r['mensagens'])]);
        eg_como($f['admin'], fn () => SiteSuporte::atender($c['id'], 'De nada.'));
        $r = $n->ok('responder', $resposta);
        assertSameValue(['respondido', 4], [$r['situacao'], count($r['mensagens'])], 'reenvio não repete nem depois da resposta da equipe');
        $n->recusa(422, 'outros dados', 'responder', ['texto' => 'Outro'] + $resposta);
        $n->recusa(422, 'outros dados', 'responder', ['texto' => $pedido['texto'], 'chave' => $pedido['chave'], 'id' => $outroChamado] + $resposta);
        assertSameValue(5, count($n->ok('responder', pn_suporte(['id' => $c['id'], 'texto' => 'Obrigado']))['mensagens']), 'o mesmo texto, com outra chave, é outra mensagem');
        eg_como($f['admin'], function () use ($c) {
            SiteSuporte::encerrar($c['id'], 'Resolvido');
            assertThrows(fn () => SiteSuporte::encerrar($c['id'], 'x'), 'encerrado');
            assertThrows(fn () => SiteSuporte::atender($c['id'], 'x'), 'encerrado');
            assertSameValue(["chamado {$c['id']}", 'Resolvido'], [pn_auditoria('encerrou_chamado')[0]['alvo'], pn_auditoria('encerrou_chamado')[0]['motivo']]);
            assertSameValue("chamado {$c['id']}", pn_auditoria('respondeu_chamado')[0]['alvo']);
        });
        $n->recusa(422, 'encerrado', 'responder', pn_suporte(['id' => $c['id'], 'texto' => 'E agora?']));
        assertSameValue('encerrado', $n->ok('responder', $resposta)['situacao'], 'a mensagem gravada antes do encerramento não vira erro');
        assertSameValue(7, count($n->ok('exportar')['chamados']), 'uma linha por mensagem');
        $n->ok('excluir', ['senha' => SC_SENHA]);
        assertSameValue(0, (int) fx_pdo()->query("SELECT count(*) FROM site.chamado_mensagem WHERE chamado_id = {$c['id']}")->fetchColumn());
    });
});

test('suporte: aviso por push só no aparelho que ligou o tipo', function () {
    sn_com_push(function (SnServidor $servidor) {
        $n = sc_conta('pn_push');
        assertSameValue(['suporte'], $n->ok('inscrever', sn_dados('p', ['suporte']))['tipos']);
        assertSameValue(1, sn_enviar('pn_push', 'suporte'));
        assertSameValue(0, sn_enviar('pn_push', 'seguranca'));
        assertSameValue([], $n->ok('cancelar', SN)['tipos']);
    });
});

test('painel do site: telas mostram dados mascarados e escapados, e cada ação exige o formulário', function () {
    pn_com_painel(function (array $f) {
        $n = sc_conta('pn_tela');
        $id = sc_id('pn_tela');
        sc_sql('pn_tela', "nome = '<b>Ana</b>'");
        sw_creditar('pn_tela', 10000);
        $d = sw_depositar($n);
        Deposito::avisar(sw_nsu($d['id']), 'tx-tela', 'abc');
        $semPagamento = sw_nsu(sw_depositar($n)['id']);
        $s = $n->ok('sacar', sw_saque())['id'];
        $chamado = $n->ok('abrir', pn_suporte(['assunto' => 'conta', 'texto' => '<script>x</script>']))['id'];
        $sessao = \Adianti\Registry\TSession::class;
        $confirmar = fn (string $classe, array $p) => eg_saida(fn () => $classe::onConfirmar($p + ['token' => OperadorSite::token()]));
        try {
            eg_como($f['admin'], function () use ($id, $s, $d, $chamado, $confirmar, $semPagamento) {
                $lista = tl_tela('SiteUsuarioList', ['busca' => 'pn_tela', 'situacao' => ''], fn ($t) => $t->onSearch([]));
                foreach (['pn_tela', 'p***@sc.teste', '(11) *****-4321', '&lt;b&gt;Ana'] as $texto) {
                    assertContainsText($texto, $lista);
                }
                assertTrue(!str_contains($lista, 'pn_tela@sc.teste') && !str_contains($lista, '98765') && !str_contains($lista, '<b>Ana'));
                foreach (['PN_TELA@sc.teste', '11987654321', (string) $id] as $busca) {
                    assertContainsText('p***@sc.teste', tl_tela('SiteUsuarioList', ['busca' => $busca, 'situacao' => 'ativa'], fn ($t) => $t->onSearch([])), $busca);
                }
                assertTrue(!str_contains(tl_tela('SiteUsuarioList', ['busca' => 'pn_tela', 'situacao' => 'bloqueada'], fn ($t) => $t->onSearch([])), 'p***@'));

                $pessoa = tl_tela('SiteUsuarioView', [], fn ($t) => $t->onVer(['id' => $id]));
                assertSameValue(1, substr_count($pessoa, 'Encerrar sessões'), 'rodapé uma vez só');
                foreach (['***.982.247-**', 'Abrir estorno', 'tx-tela', 'Navegador de teste', sw_nsu($d['id'])] as $texto) {
                    assertContainsText($texto, $pessoa);
                }
                $hash = fx_pdo()->query("SELECT senha_hash FROM site.usuario WHERE usuario_id = {$id}")->fetchColumn();
                assertTrue(!str_contains($pessoa, '52998224725') && !str_contains($pessoa, $hash) && !str_contains($pessoa, '<b>Ana'));

                // Chave Pix inteira só para quem assumiu.
                $fila = fn () => tl_tela('SiteCarteiraList', ['fila' => 'saques', 'busca' => 'pn_tela'], fn ($t) => $t->onSearch([]));
                assertTrue(!str_contains($fila(), '52998224725'));
                Saque::assumir($s);
                assertContainsText('CPF: 52998224725', $fila());
                assertTrue(!str_contains(tl_tela('SiteCarteiraList', ['fila' => 'saques', 'busca' => 'ninguem'], fn ($t) => $t->onSearch([])), 'pn_tela'));

                assertContainsText($semPagamento, tl_tela('SiteCarteiraList', ['fila' => 'pendentes', 'busca' => $semPagamento], fn ($t) => $t->onSearch([])));

                assertContainsText($semPagamento, tl_tela('SiteCarteiraList', ['fila' => 'depositos_todos', 'busca' => '#' . fx_pdo()->query("SELECT deposito_id FROM site.deposito WHERE order_nsu = '{$semPagamento}'")->fetchColumn()], fn ($t) => $t->onSearch([])));
                $suporte = tl_tela('SiteSuporteView', [], fn ($t) => $t->onVer(['id' => $chamado]));
                assertContainsText('&lt;script&gt;x', $suporte);
                assertContainsText('pn_tela', tl_tela('SiteSuporteList', ['situacao' => 'aberto'], fn ($t) => $t->onSearch([])));

                assertContainsText('Debitar', eg_saida(fn () => SiteUsuarioView::onAbrir(['acao' => 'ajustar', 'id' => $id])));
                assertContainsText('textarea', eg_saida(fn () => SiteSuporteView::onAbrir(['acao' => 'responder', 'id' => $chamado])));
                assertContainsText('Ação inválida', $confirmar('SiteSuporteView', ['acao' => 'outra', 'id' => $chamado]));
                foreach (['SiteUsuarioView' => 'bloquear', 'SiteSuporteView' => 'encerrar', 'SiteAjusteList' => 'recusar'] as $classe => $acao) {
                    assertContainsText('Confirme a ação pela tela', $confirmar($classe, ['token' => 'x', 'acao' => $acao, 'id' => 1, 'motivo' => 'x']), $classe);
                    $_SERVER['REQUEST_METHOD'] = 'GET';
                    assertContainsText('Confirme a ação pela tela', $confirmar($classe, ['acao' => $acao, 'id' => 1, 'motivo' => 'x']), $classe);
                    $_SERVER['REQUEST_METHOD'] = 'POST';
                    assertTrue(eg_saida(fn () => $classe::onAbrir(['acao' => $acao, 'id' => 1])) !== '', "diálogo de {$classe}");
                    assertSameValue('', eg_saida(fn () => $classe::onAbrir(['acao' => 'outra', 'id' => 1])));
                }
                assertContainsText('Registrado', $confirmar('SiteSuporteView', ['acao' => 'responder', 'id' => $chamado, 'texto' => 'Olá']));
                assertContainsText('valor', $confirmar('SiteUsuarioView', ['acao' => 'ajustar', 'id' => $id, 'valor' => 'abc', 'motivo' => 'm', 'evidencia' => 'e']));
                assertContainsText('Registrado', $confirmar('SiteUsuarioView', ['acao' => 'ajustar', 'id' => $id, 'valor' => '1.010,50', 'sentido' => 'debito', 'motivo' => 'm', 'evidencia' => 'e']));
                $ajustes = tl_tela('SiteAjusteList', ['situacao' => 'pedido'], fn ($t) => $t->onSearch([]));
                assertContainsText('R$ -1.010,50', $ajustes);
                assertContainsText('Registrado', $confirmar('SiteUsuarioView', ['acao' => 'bloquear', 'id' => $id, 'motivo' => 'Motivo visível']));

                $auditoria = tl_tela('SiteAuditoriaList', ['pessoa' => 'pn_tela', 'evento' => '', 'de' => '', 'ate' => ''], fn ($t) => $t->onSearch([]));
                foreach (['Motivo visível', 'Bloqueou a conta', "chamado {$chamado}"] as $texto) {
                    assertContainsText($texto, $auditoria);
                }
                assertContainsText('Saúde do site', tl_tela('SiteSaudeView', [], fn ($t) => $t->onReload([])));
                $form = tl_tela('SiteParametroForm', [], fn ($t) => $t->onReload([]));
                assertTrue(!str_contains($form, 'token=') && str_contains($form, OperadorSite::token()), 'token no corpo, não no endereço');
                assertContainsText('500,00', $form);
            });
            eg_como($f['admin2'], fn () => assertTrue(!str_contains(tl_tela('SiteCarteiraList', ['fila' => 'saques', 'busca' => 'pn_tela'], fn ($t) => $t->onSearch([])), '52998224725'), 'outro operador não vê a chave'));
        } finally {
            foreach (['SiteUsuarioList_filtro', 'SiteCarteiraList_fila', 'SiteCarteiraList_busca', 'SiteSuporteList_situacao', 'SiteAjusteList_situacao', 'SiteAuditoriaList_filtro', 'OperadorSite_token'] as $k) {
                $sessao::setValue($k, null);
            }
        }
    });
});

test('parâmetros do site: a tela converte reais em centavos e recusa formulário de fora', function () {
    pn_com_painel(function (array $f) {
        eg_como($f['admin'], function () {
            $atual = SiteBanco::painel(fn (PDO $c) => SiteParametro::ler($c));
            $post = ['versao' => SiteParametro::versao($atual)] + SiteParametroForm::paraTela($atual);
            $salvar = fn (array $p) => eg_post('SiteParametroForm', $p + ['token' => OperadorSite::token()]);
            assertContainsText('Confirme a ação pela tela', $salvar(['token' => 'x'] + $post));
            $saida = $salvar(['deposito_maximo' => '1.234,56', 'deposito_dia' => '1.234,56'] + $post);
            assertContainsText('salvos', $saida, mb_substr(strip_tags($saida), 0, 600));
            $atual = SiteBanco::painel(fn (PDO $c) => SiteParametro::ler($c));
            $post = ['versao' => SiteParametro::versao($atual)] + SiteParametroForm::paraTela($atual);
            assertContainsText('e-mail válido', $salvar(['suporte_email' => 'x'] + $post));
            assertContainsText('0800', $salvar(['suporte_telefone' => '123'] + $post));
            assertContainsText('salvos', $salvar(['suporte_email' => 'ajuda@site.teste', 'suporte_telefone' => '(11) 98888-7777'] + $post));
            $info = SiteStatusRestService::info([]);
            assertSameValue(['ajuda@site.teste', '11988887777'], [$info['suporte_email'], $info['suporte_telefone']]);
            assertSameValue('123456', fx_pdo()->query("SELECT valor FROM site.parametro WHERE chave = 'deposito_maximo'")->fetchColumn());
        });
    });
});
