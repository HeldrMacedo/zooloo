<?php

declare(strict_types=1);

/** Carteira do site: lançamentos, depósito, saque, conferência e tela do operador. Usa sc_*, px_infinitepay(), eg_* e tl_tela(). */

const SW_CPF = '529.982.247-25';

/** Conta com carteira, depósitos abertos, provedor simulado e conferência final sem diferença. */
function sw_com_carteira(callable $fn): void
{
    sc_com_site(function (string $senha) use ($fn) {
        $ambiente = ['SITE_INFINITEPAY_HANDLE' => 'site-teste', 'SITE_INFINITEPAY_URL_AVISO' => 'https://api.exemplo/site-pix.php', 'SITE_URL_PUBLICA' => 'https://site.exemplo/'];
        foreach ($ambiente as $nome => $valor) {
            putenv("{$nome}={$valor}");
        }
        $antes = fx_pdo()->query('SELECT chave, valor FROM site.parametro')->fetchAll(PDO::FETCH_KEY_PAIR);
        sp_parametro('deposito_aberto', 'S');
        InfinitePay::$transporte = $ip = px_infinitepay();
        $ip->check = fn (array $c) => sw_pago($c, 5000);
        try {
            $fn($ip, $senha);
            assertSameValue([], CarteiraConferencia::conferir()['diferencas'], 'conferência no fim');
        } finally {
            InfinitePay::$transporte = null;
            foreach ($antes as $chave => $valor) {
                sp_parametro($chave, $valor);
            }
            foreach (array_keys($ambiente) as $nome) {
                putenv($nome);
            }
        }
    });
}

function sw_pago(array $c, int $centavos, array $troca = []): array
{
    return $troca + ['success' => true, 'paid' => true, 'amount' => $centavos, 'paid_amount' => $centavos, 'installments' => 1, 'capture_method' => 'pix'];
}

function sw_api(array $dados = []): array
{
    return ['class' => 'SiteCarteiraRestService'] + $dados;
}

function sw_creditar(string $login, int $centavos): int
{
    return SiteBanco::transacao(fn (PDO $c) => Carteira::lancar($c, sc_id($login), 'premio', $centavos, 'credito-de-teste-' . bin2hex(random_bytes(4))));
}

/** @return array{int, int} disponível e reservado */
function sw_saldo(string $login): array
{
    return array_values(SiteBanco::transacao(fn (PDO $c) => Carteira::saldo($c, sc_id($login))));
}

function sw_depositar(ScNavegador $n, int $centavos = 5000, ?string $chave = null): array
{
    return $n->ok('depositar', sw_api(['valor_centavos' => $centavos, 'chave' => $chave ?? bin2hex(random_bytes(16))]));
}

function sw_nsu(int $deposito): string
{
    return (string) fx_pdo()->query("SELECT order_nsu FROM site.deposito WHERE deposito_id = {$deposito}")->fetchColumn();
}

function sw_pagamento(int $deposito, string $transacao = 'tx-1'): array
{
    return fx_pdo()->query("SELECT * FROM site.deposito_pagamento WHERE deposito_id = {$deposito} AND transaction_nsu = '{$transacao}'")->fetch(PDO::FETCH_ASSOC) ?: [];
}

function sw_saque(array $troca = []): array
{
    return sw_api($troca + ['valor_centavos' => 2000, 'tipo_chave' => 'cpf', 'chave_pix' => SW_CPF, 'senha' => SC_SENHA, 'chave' => bin2hex(random_bytes(16))]);
}

/** Processos simultâneos sobre a mesma carteira. @return array<string, int> resposta e quantas vezes veio */
function sw_processos(int $quantos, int $usuario, string $senha, string $modo, ?string $chave = null): array
{
    $procs = [];
    for ($i = 0; $i < $quantos; $i++) {
        $procs[] = [proc_open([PHP_BINARY, __DIR__ . '/support/carteira-debito.php', (string) $usuario, $chave ?? "debito-simultaneo-{$i}", $senha, $modo], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $canos), $canos[1]];
    }
    $saidas = array_map(fn ($p) => (string) stream_get_contents($p[1]), $procs);
    array_walk($procs, fn ($p) => proc_close($p[0]));
    return array_count_values($saidas);
}

test('carteira: 20 débitos simultâneos com saldo para 10 efetivam exatamente 10', function () {
    sw_com_carteira(function (object $ip, string $senha) {
        sc_conta('sw_vinte');
        sw_creditar('sw_vinte', 1000);
        $r = sw_processos(20, sc_id('sw_vinte'), $senha, 'debito');
        assertSameValue(['ok' => 10, 'Saldo insuficiente.' => 10], ['ok' => $r['ok'] ?? 0, 'Saldo insuficiente.' => $r['Saldo insuficiente.'] ?? 0], json_encode($r));
        assertSameValue([0, 0], sw_saldo('sw_vinte'));
    });
});

test('carteira: mesma chave ao mesmo tempo é um saque só', function () {
    sw_com_carteira(function (object $ip, string $senha) {
        sc_conta('sw_duplo');
        sw_creditar('sw_duplo', 10000);
        assertSameValue(['ok' => 6], sw_processos(6, sc_id('sw_duplo'), $senha, 'saque', 'mesma-chave-de-saque'));
        assertSameValue([8000, 2000], sw_saldo('sw_duplo'));
        assertSameValue(1, (int) fx_pdo()->query('SELECT count(*) FROM site.saque WHERE usuario_id = ' . sc_id('sw_duplo'))->fetchColumn());
    });
});

test('carteira: chave repetida, estorno único, sinais e movimentos inválidos', function () {
    sw_com_carteira(function () {
        sc_conta('sw_regra');
        $id = sc_id('sw_regra');
        $na = fn (callable $fn) => SiteBanco::transacao($fn);
        assertSameValue([0, 0], sw_saldo('sw_regra'), 'começa em zero');
        $a = $na(fn ($c) => Carteira::lancar($c, $id, 'premio', 500, 'premio:1'));
        assertSameValue($a, $na(fn ($c) => Carteira::lancar($c, $id, 'premio', 500, 'premio:1')), 'repetir devolve o mesmo');
        assertThrows(fn () => $na(fn ($c) => Carteira::lancar($c, $id, 'premio', 600, 'premio:1')), 'outros dados');
        assertThrows(fn () => $na(fn ($c) => Carteira::lancar($c, $id, 'premio', 0, 'premio:0')), 'inválido');
        assertThrows(fn () => $na(fn ($c) => Carteira::lancar($c, $id, 'aposta', -501, 'aposta:1')), 'Saldo insuficiente');
        assertThrows(fn () => $na(fn ($c) => Carteira::lancar($c, $id, 'aposta', 10, 'aposta:1')), 'ck_site_lancamento_sinal');
        assertThrows(fn () => $na(fn ($c) => Carteira::reservar($c, $id, 501)), 'Saldo insuficiente');
        assertThrows(fn () => $na(fn ($c) => Carteira::reservar($c, $id, -1)), 'inválido');
        assertThrows(fn () => $na(fn ($c) => Carteira::liberar($c, $id, 1)), 'inválido');
        assertThrows(fn () => $na(fn ($c) => Carteira::consumir($c, $id, 'saque', 1, 'saque:x')), 'inválido');

        $b = $na(fn ($c) => Carteira::lancar($c, $id, 'aposta', -200, 'aposta:1'));
        $na(fn ($c) => Carteira::devolver($c, $id, $b));
        assertThrows(fn () => $na(fn ($c) => Carteira::devolver($c, $id, $b)), '23505');
        assertThrows(fn () => $na(fn ($c) => Carteira::devolver($c, $id, $a)), 'inválido');
        assertSameValue([500, 0], sw_saldo('sw_regra'));
        assertThrows(fn () => $na(function ($c) use ($id) {
            Carteira::lancar($c, $id, 'premio', 700, 'premio:2');
            throw new RuntimeException('caiu no meio');
        }), 'caiu no meio');
        assertSameValue([500, 0], sw_saldo('sw_regra'), 'falha desfaz tudo');
        foreach ([0, -100, 10.5, '1000', null, [1]] as $valor) {
            assertThrows(fn () => Carteira::centavos($valor), 'valor válido');
        }
        sp_parametro('saque_minimo', 'x');
        assertThrows(fn () => $na(fn ($c) => Carteira::parametro($c, 'saque_minimo')), 'saque_minimo');
        sp_parametro('saque_minimo', '2000');
    });
});

test('site: o papel não altera nem apaga lançamento, e não troca valor de depósito ou saque', function () {
    ss_negado('UPDATE site.carteira_lancamento SET valor_centavos = 1');
    ss_negado('DELETE FROM site.carteira_lancamento');
    ss_negado('UPDATE site.deposito SET valor_centavos = 1');
    ss_negado('UPDATE site.saque SET valor_centavos = 1');
    ss_negado('DELETE FROM site.saque');
    ss_negado("UPDATE site.parametro SET valor = '1'");
});

test('depósito: link com Pix e cartão, crédito só depois da conferência e uma vez só', function () {
    sw_com_carteira(function (object $ip) {
        $n = sc_conta('sw_dep');
        $chave = bin2hex(random_bytes(16));
        $d = sw_depositar($n, 5000, $chave);
        assertSameValue(['deposito', 5000, 'pendente', null], [$d['tipo'], $d['valor_centavos'], $d['situacao'], $d['metodo']]);
        assertTrue(str_starts_with($d['url'], 'https://checkout.infinitepay.io/'));
        [$caminho, $corpo] = $ip->chamadas[0];
        assertSameValue(
            ['/links', 'site-teste', 5000, 'https://api.exemplo/site-pix.php', "https://site.exemplo/carteira/deposito/{$d['id']}"],
            [$caminho, $corpo['handle'], $corpo['items'][0]['price'], $corpo['webhook_url'], $corpo['redirect_url']]
        );
        assertTrue(!isset($corpo['customer']) && !isset($corpo['options']), 'sem dado pessoal; sem chave de API não há options');
        assertSameValue($d, sw_depositar($n, 5000, $chave), 'mesma chave, mesmo pedido');
        assertSameValue(1, $ip->quantas('/links'));
        $n->recusa(422, 'outros dados', 'depositar', sw_api(['valor_centavos' => 6000, 'chave' => $chave]));

        $nsu = sw_nsu($d['id']);
        $certo = $ip->check;
        // Retorno forjado: a InfinitePay não confirma.
        foreach ([['success' => false], ['success' => true, 'paid' => false]] as $negado) {
            $ip->check = fn () => $negado;
            assertSameValue(false, Deposito::avisar($nsu, 'tx-1', 'abc'));
        }
        $ip->check = fn () => throw new RuntimeException('InfinitePay fora do ar');
        assertSameValue(false, Deposito::avisar($nsu, 'tx-1', 'abc'), 'erro do provedor pede reenvio');
        assertSameValue('pendente', $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id'], 'transaction_nsu' => 'forjada', 'slug' => 'abc']))['situacao']);
        assertSameValue([0, 0], sw_saldo('sw_dep'));

        // A consulta do site recupera o aviso que falhou.
        $ip->check = $certo;
        $pago = $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id']]));
        assertSameValue(['concluido', 'pix', null], [$pago['situacao'], $pago['metodo'], $pago['url']]);
        assertSameValue([5000, 0], sw_saldo('sw_dep'));
        $antes = $ip->quantas('/payment_check');
        assertSameValue(true, Deposito::avisar($nsu, 'tx-1', 'abc'), 'aviso repetido');
        $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id']]));
        assertSameValue($antes + 0, $ip->quantas('/payment_check'), 'resolvido não consulta de novo');
        assertSameValue([5000, 0], sw_saldo('sw_dep'));

        foreach ([[null, 'tx', 'a'], [$nsu, ['x'], 'a'], [$nsu, 'tx com espaço', 'a'], ['site-desconhecido', 'tx', 'a']] as $ruim) {
            assertSameValue(false, Deposito::avisar(...$ruim));
        }
        for ($i = 0; $i < 25; $i++) {
            $ip->check = fn () => ['success' => false];
            Deposito::avisar($nsu, "lixo-{$i}", 'abc');
        }
        assertSameValue(20, (int) fx_pdo()->query("SELECT count(*) FROM site.deposito_pagamento WHERE deposito_id = {$d['id']}")->fetchColumn(), 'teto de avisos por pedido');
    });
});

test('depósito: cartão credita o valor do pedido; pago de novo, valor divergente, meio estranho e conta fechada vão para estorno', function () {
    sw_com_carteira(function (object $ip) {
        $n = sc_conta('sw_div');
        $ip->check = fn (array $c) => sw_pago($c, 5000, ['paid_amount' => 5390, 'capture_method' => 'credit_card', 'installments' => 3]);
        $d = sw_depositar($n);
        assertSameValue(true, Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc'));
        assertSameValue([5000, 0], sw_saldo('sw_div'), 'juros do cartão não viram saldo');
        assertSameValue('credit_card', $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id']]))['metodo']);

        assertSameValue(true, Deposito::avisar(sw_nsu($d['id']), 'tx-2', 'abc'), 'segundo pagamento do mesmo link');
        assertSameValue(['estornar', 'Pago de novo: este pedido já tinha sido creditado'], [sw_pagamento($d['id'], 'tx-2')['situacao'], sw_pagamento($d['id'], 'tx-2')['motivo']]);
        assertSameValue('concluido', $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id']]))['situacao']);

        $casos = [
            [['paid_amount' => 4999], 'Valor pago'], [['amount' => 100], 'Valor pago'], [['amount' => null], 'Valor pago'], [['capture_method' => 'boleto'], 'Meio de pagamento'],
        ];
        foreach ($casos as $i => [$troca, $motivo]) {
            $ip->check = fn (array $c) => sw_pago($c, 5000, $troca);
            $x = sw_depositar($n);
            assertSameValue(true, Deposito::avisar(sw_nsu($x['id']), "tx-caso-{$i}", 'abc'));
            assertContainsText($motivo, sw_pagamento($x['id'], "tx-caso-{$i}")['motivo']);
            $o = $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $x['id']]));
            assertSameValue(['em_estorno', null], [$o['situacao'], $o['url']]);
        }
        $ip->check = fn (array $c) => sw_pago($c, 5000);
        // Transação já usada não vale para outro pedido.
        $x = sw_depositar($n);
        assertSameValue(false, Deposito::avisar(sw_nsu($x['id']), 'tx-1', 'abc'));
        assertSameValue('conferir', sw_pagamento($x['id'])['situacao']);
        // Pago depois de vencido credita: o dinheiro chegou.
        fx_pdo()->exec("UPDATE site.deposito SET expira_em = now() - interval '1 day' WHERE deposito_id = {$x['id']}");
        assertSameValue(['vencido', null], array_values(array_intersect_key($n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $x['id']])), ['situacao' => 1, 'url' => 1])));
        assertSameValue(true, Deposito::avisar(sw_nsu($x['id']), 'tx-tarde', 'abc'));
        assertSameValue([10000, 0], sw_saldo('sw_div'));

        sp_parametro('deposito_dia', '900000');
        $y = sw_depositar($n);
        $z = sw_depositar($n);
        sc_sql('sw_div', 'bloqueado_em = now()');
        assertSameValue(true, Deposito::avisar(sw_nsu($y['id']), 'tx-bloq', 'abc'));
        assertSameValue('Conta bloqueada', sw_pagamento($y['id'], 'tx-bloq')['motivo']);
        sc_sql('sw_div', 'bloqueado_em = NULL, excluido_em = now()');
        assertSameValue(true, Deposito::avisar(sw_nsu($z['id']), 'tx-exc', 'abc'));
        assertSameValue('Conta excluída', sw_pagamento($z['id'], 'tx-exc')['motivo']);
        sc_sql('sw_div', 'excluido_em = NULL');
        assertSameValue([10000, 0], sw_saldo('sw_div'));
    });
});

test('depósito: limites, pausa, site e depósito fechados, provedor fora e configuração ausente', function () {
    sw_com_carteira(function (object $ip) {
        $n = sc_conta('sw_lim');
        $pedir = fn (mixed $v, string $chave = 'chave-de-teste-0001') => sw_api(['valor_centavos' => $v, 'chave' => $chave]);
        foreach ([999, 50001] as $v) {
            $n->recusa(422, 'O depósito deve ser de R$ 10,00 a R$ 500,00', 'depositar', $pedir($v));
        }
        foreach ([0, -1000, 10.555, '1000', null] as $v) {
            $n->recusa(422, 'valor válido', 'depositar', $pedir($v));
        }
        $n->recusa(422, 'Pedido inválido', 'depositar', $pedir(1000, 'curta'));

        $ip->links = fn () => throw new RuntimeException('InfinitePay fora do ar');
        $n->recusa(422, 'Não foi possível abrir o pagamento', 'depositar', $pedir(50000));
        $ip->links = fn () => ['url' => 'https://golpe.exemplo/pagar'];
        $n->recusa(422, 'Não foi possível abrir o pagamento', 'depositar', $pedir(50000, 'chave-de-teste-0002'));
        $ip->links = fn (array $c) => ['url' => 'https://checkout.infinitepay.io/x'];
        assertSameValue('vencido', $n->ok('depositar', $pedir(50000))['situacao'], 'pedido sem link venceu e não ocupa o limite');

        sw_depositar($n, 50000);
        sw_depositar($n, 40000);
        $n->recusa(422, 'você ainda pode depositar R$ 100,00 hoje', 'depositar', $pedir(20000, 'chave-de-teste-0003'));
        $s = $n->ok('saldo', sw_api());
        assertSameValue(['bloqueio' => null, 'minimo_centavos' => 1000, 'maximo_centavos' => 10000], $s['deposito']);
        fx_pdo()->exec("UPDATE site.deposito SET criado_em = criado_em - interval '1 day' WHERE usuario_id = " . sc_id('sw_lim'));
        assertSameValue(50000, $n->ok('saldo', sw_api())['deposito']['maximo_centavos'], 'dia novo');

        sp_parametro('deposito_aberto', 'N');
        $n->recusa(422, 'depósitos estão fechados', 'depositar', $pedir(1000, 'chave-de-teste-0004'));
        sp_parametro('deposito_aberto', 'S');
        sp_parametro('site_aberto', 'N');
        $n->recusa(422, 'fechado', 'depositar', $pedir(1000, 'chave-de-teste-0004'));
        assertContainsText('fechado', $n->ok('saldo', sw_api())['deposito']['bloqueio']);
        sp_parametro('site_aberto', 'S');
        foreach (['SITE_INFINITEPAY_HANDLE', 'SITE_URL_PUBLICA'] as $nome) {
            $valor = getenv($nome);
            putenv($nome);
            $n->recusa(422, 'depósitos estão fechados', 'depositar', $pedir(1000, 'chave-de-teste-0004'));
            putenv("{$nome}={$valor}");
        }
        putenv('APP_ENV=production');
        putenv('SITE_INFINITEPAY_URL_AVISO=http://api.exemplo/site-pix.php');
        try {
            assertThrows(fn () => Deposito::criar(sc_id('sw_lim'), [], 1000, 'chave-de-teste-0004'), 'depósitos estão fechados');
        } finally {
            putenv('APP_ENV=test');
        }
        putenv('SITE_INFINITEPAY_URL_AVISO');
        putenv('SITE_INFINITEPAY_API_KEY=inchk_teste');
        $n->ok('depositar', $pedir(1000, 'chave-de-teste-0005'));
        putenv('SITE_INFINITEPAY_API_KEY');
        $corpo = end($ip->chamadas)[1];
        assertSameValue([['pix', 'credit_card'], true], [$corpo['options']['payment_methods_enabled'], $corpo['options']['single_payment']]);
        assertTrue(!isset($corpo['webhook_url']), 'sem endereço de aviso só fora de produção');

        // Em pausa: não deposita, mas consulta e saca.
        sw_creditar('sw_lim', 5000);
        $n->ok('pausar', ['periodo' => '7']);
        $n->recusa(422, 'em pausa', 'depositar', $pedir(1000, 'chave-de-teste-0006'));
        assertContainsText('em pausa', $n->ok('saldo', sw_api())['deposito']['bloqueio']);
        assertTrue(count($n->ok('extrato', sw_api())['itens']) > 0);
        $n->ok('sacar', sw_saque());
    });
});

test('saque: pede a senha, reserva, mascara o destino e respeita saldo, limites e repetição', function () {
    sw_com_carteira(function () {
        $n = sc_conta('sw_saca');
        sw_creditar('sw_saca', 150000);
        assertSameValue(['minimo_centavos' => 2000, 'maximo_centavos' => 100000, 'prazo_dias_uteis' => 1], $n->ok('saldo', sw_api())['saque']);
        $n->recusa(422, 'Senha incorreta', 'sacar', sw_saque(['senha' => 'errada-errada']));
        $n->recusa(422, 'saque mínimo é de R$ 20,00', 'sacar', sw_saque(['valor_centavos' => 1999]));
        $n->recusa(422, 'você ainda pode sacar R$ 1.000,00 hoje', 'sacar', sw_saque(['valor_centavos' => 100001]));
        $ruins = [
            [['chave_pix' => '529.982.247-26'], 'CPF válido'], [['chave_pix' => '111.111.111-11'], 'CPF válido'], [['chave_pix' => ['a']], 'CPF válido'],
            [['tipo_chave' => 'email', 'chave_pix' => 'sem-arroba'], 'e-mail válido'], [['tipo_chave' => 'telefone', 'chave_pix' => ''], 'DDD'],
            [['tipo_chave' => 'telefone', 'chave_pix' => '123'], 'DDD'], [['tipo_chave' => 'aleatoria'], 'tipo da chave'],
        ];
        foreach ($ruins as [$troca, $mensagem]) {
            $n->recusa(422, $mensagem, 'sacar', sw_saque($troca));
        }
        assertSameValue([150000, 0], sw_saldo('sw_saca'));

        $pedido = sw_saque();
        $s = $n->ok('sacar', $pedido);
        assertSameValue(['saque', 2000, 'pendente', '***.982.247-**', null], [$s['tipo'], $s['valor_centavos'], $s['situacao'], $s['destino'], $s['comprovante']]);
        assertTrue(!isset($s['chave_pix']) && preg_match('/^\d{4}-\d\d-\d\d$/', $s['prazo']) === 1);
        assertSameValue($s['id'], $n->ok('sacar', $pedido)['id'], 'toque duplo');
        $n->recusa(422, 'outros dados', 'sacar', ['valor_centavos' => 3000] + $pedido);
        assertSameValue([148000, 2000], sw_saldo('sw_saca'));
        assertSameValue('s***@exemplo.com', $n->ok('sacar', sw_saque(['tipo_chave' => 'email', 'chave_pix' => 'Sofia@exemplo.com']))['destino']);
        assertSameValue('(11) *****-4321', $n->ok('sacar', sw_saque(['tipo_chave' => 'telefone', 'chave_pix' => '(11) 98765-4321']))['destino']);
        $n->recusa(422, 'você ainda pode sacar R$ 940,00 hoje', 'sacar', sw_saque(['valor_centavos' => 94001]));

        assertSameValue('chave apagada', Saque::mascarar('cpf', null));
        assertSameValue('2027-01-04', Saque::prazo('2027-01-01T12:00:00-03:00', 1)->format('Y-m-d'), 'sexta vence na segunda');
        assertSameValue('2026-12-31', Saque::prazo('2026-12-31T01:00:00+00:00', 1)->format('Y-m-d'), 'em São Paulo ainda é dia 30');
    });
});

test('carteira: operação e extrato de outra pessoa são inacessíveis; extrato pagina e filtra', function () {
    sw_com_carteira(function (object $ip) {
        $a = sc_conta('sw_a');
        $b = sc_conta('sw_b');
        $d = sw_depositar($a);
        Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc');
        $s = $a->ok('sacar', sw_saque());
        foreach ([['deposito', $d['id']], ['saque', $s['id']], ['saque', 999999999], ['premio', 1], ['saque', "{$s['id']}"], [null, null]] as [$tipo, $id]) {
            $b->recusa(422, 'Operação não encontrada', 'consultarOperacao', sw_api(['tipo' => $tipo, 'id' => $id, '_site' => ['usuario_id' => sc_id('sw_a')]]));
        }
        assertSameValue(['itens' => [], 'proxima' => null], $b->ok('extrato', sw_api(['usuario_id' => sc_id('sw_a'), 'usuario' => sc_id('sw_a')])));
        (new ScNavegador())->recusa(401, 'Entre na sua conta', 'extrato', sw_api());

        $itens = $a->ok('extrato', sw_api())['itens'];
        assertSameValue([['saque', -2000, 'pendente', 'saque', $s['id']], ['deposito', 5000, 'concluido', 'deposito', $d['id']]],
            array_map(fn ($i) => [$i['tipo'], $i['valor_centavos'], $i['situacao'], $i['operacao'], $i['operacao_id']], $itens));
        sw_depositar($a);
        assertSameValue(['pendente', 'pendente'], array_column($a->ok('extrato', sw_api(['situacao' => 'pendente']))['itens'], 'situacao'));
        assertSameValue(1, count($a->ok('extrato', sw_api(['tipo' => 'deposito', 'situacao' => 'concluido']))['itens']));
        $hoje = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
        assertSameValue(3, count($a->ok('extrato', sw_api(['de' => $hoje, 'ate' => $hoje]))['itens']));
        assertSameValue([], $a->ok('extrato', sw_api(['ate' => '2020-01-01']))['itens']);
        foreach ([['tipo' => 'x'], ['situacao' => ['a']], ['de' => '2026-02-30'], ['ate' => ['x']], ['depois' => "1'--"]] as $ruim) {
            $a->recusa(422, 'válid', 'extrato', sw_api($ruim));
        }

        for ($i = 0; $i < 42; $i++) {
            sw_creditar('sw_b', 100 + $i);
        }
        // Mesmo instante em todos: quem desempata é a referência.
        fx_pdo()->exec('UPDATE site.carteira_lancamento SET criado_em = now() WHERE usuario_id = ' . sc_id('sw_b'));
        [$refs, $soma, $depois, $paginas] = [[], 0, null, 0];
        do {
            $p = $b->ok('extrato', sw_api(['depois' => $depois]));
            array_push($refs, ...array_column($p['itens'], 'ref'));
            $soma += array_sum(array_column($p['itens'], 'valor_centavos'));
            $depois = $p['proxima'];
        } while (++$paginas < 5 && $depois !== null);
        assertSameValue([3, 42, 42, sw_saldo('sw_b')[0]], [$paginas, count($refs), count(array_unique($refs)), $soma]);
    });
});

test('carteira: excluir a conta exige saldo zero, guarda os lançamentos e apaga a chave Pix; exportar traz a carteira', function () {
    sw_com_carteira(function () {
        eg_com_fixture(function (array $f) {
            $n = sc_conta('sw_sai');
            $id = sc_id('sw_sai');
            sw_creditar('sw_sai', 2000);
            $n->recusa(422, 'tem saldo ou saque em andamento', 'excluir', ['senha' => SC_SENHA]);
            $s = $n->ok('sacar', sw_saque());
            $n->recusa(422, 'tem saldo ou saque em andamento', 'excluir', ['senha' => SC_SENHA]);
            eg_como($f['admin'], function () use ($s) {
                Saque::assumir($s['id']);
                Saque::pagar($s['id'], 'E2E-1');
            });
            $x = $n->ok('exportar');
            assertSameValue([['disponivel_centavos' => 0, 'reservado_centavos' => 0], 2, [], '52998224725'],
                [$x['carteira'], count($x['lancamentos']), $x['depositos'], $x['saques'][0]['chave_pix']]);
            $n->ok('excluir', ['senha' => SC_SENHA]);
            assertSameValue([null, 'pago'], array_values(fx_pdo()->query("SELECT chave_pix, situacao FROM site.saque WHERE usuario_id = {$id}")->fetch(PDO::FETCH_ASSOC)));
            assertSameValue(2, (int) fx_pdo()->query("SELECT count(*) FROM site.carteira_lancamento WHERE usuario_id = {$id}")->fetchColumn());
        });
    });
});

test('operador: saque assumido por um só, pago, recusado e devolvido; só Master e Administrador', function () {
    sw_com_carteira(function () {
        eg_com_fixture(function (array $f) {
            $n = sc_conta('sw_op');
            sw_creditar('sw_op', 10000);
            $pedir = fn () => $n->ok('sacar', sw_saque())['id'];
            $ver = fn (int $id) => $n->ok('consultarOperacao', sw_api(['tipo' => 'saque', 'id' => $id]));
            $admin = fn (callable $fn) => eg_como($f['admin'], $fn);

            $a = $pedir();
            assertThrows(fn () => eg_como($f['usuarios'][0], fn () => Saque::assumir($a)), 'Só Master e Administrador');
            assertThrows(fn () => eg_como(null, fn () => Saque::recusar($a, 'x')), 'Só Master e Administrador');
            assertThrows(fn () => $admin(fn () => Saque::pagar($a, 'E2E-1')), 'situação deste saque mudou');
            $admin(fn () => Saque::assumir($a));
            assertThrows(fn () => $admin(fn () => Saque::assumir($a)), 'situação deste saque mudou');
            fx_pdo()->exec("UPDATE site.saque SET operador_id = operador_id + 1000 WHERE saque_id = {$a}");
            foreach ([fn () => Saque::pagar($a, 'E2E-1'), fn () => Saque::soltar($a), fn () => Saque::recusar($a, 'x')] as $deOutro) {
                assertThrows(fn () => $admin($deOutro), 'Outro operador');
            }
            assertThrows(fn () => eg_como($f['master'], fn () => Saque::pagar($a, 'E2E-1')), 'Outro operador');
            eg_como($f['master'], fn () => Saque::soltar($a)); // quem assumiu está ausente
            $admin(fn () => Saque::assumir($a));
            assertThrows(fn () => $admin(fn () => Saque::pagar($a, '  ')), 'comprovante');
            assertSameValue([8000, 2000], sw_saldo('sw_op'), 'nada mudou até o Pix');
            $admin(fn () => Saque::pagar($a, 'E2E-1'));
            assertSameValue([8000, 0], sw_saldo('sw_op'));
            assertThrows(fn () => $admin(fn () => Saque::pagar($a, 'E2E-1')), 'situação deste saque mudou');
            assertSameValue(['concluido', 'E2E-1'], [$ver($a)['situacao'], $ver($a)['comprovante']]);
            $outro = $pedir();
            $admin(fn () => Saque::assumir($outro));
            assertThrows(fn () => $admin(fn () => Saque::pagar($outro, ' e2e-1 ')), "já está no saque {$a}");
            $admin(fn () => Saque::recusar($outro, 'Engano'));

            $admin(fn () => Saque::devolver($a, 'Chave encerrada'));
            assertThrows(fn () => $admin(fn () => Saque::devolver($a, 'Chave encerrada')), 'situação deste saque mudou');
            assertSameValue([10000, 0], sw_saldo('sw_op'));
            assertSameValue(['estornado', 'Chave encerrada'], [$ver($a)['situacao'], $ver($a)['motivo']]);
            $extrato = $n->ok('extrato', sw_api())['itens'];
            assertSameValue(['estorno', 2000, 'saque', $a], [$extrato[0]['tipo'], $extrato[0]['valor_centavos'], $extrato[0]['operacao'], $extrato[0]['operacao_id']]);

            $b = $pedir();
            assertThrows(fn () => $admin(fn () => Saque::recusar($b, '')), 'motivo');
            $admin(fn () => Saque::recusar($b, 'Titular diferente'));
            assertSameValue(['recusado', 'Titular diferente'], [$ver($b)['situacao'], $ver($b)['motivo']]);
            assertSameValue([10000, 0], sw_saldo('sw_op'));
            assertThrows(fn () => $admin(fn () => Saque::assumir(999999999)), 'situação deste saque mudou');
        });
    });
});

test('operador: estorno separa o que resta, mostra a falta, conclui uma vez e pode ser cancelado', function () {
    sw_com_carteira(function (object $ip) {
        eg_com_fixture(function (array $f) use ($ip) {
            $n = sc_conta('sw_est');
            $admin = fn (callable $fn) => eg_como($f['admin'], $fn);
            $d = sw_depositar($n);
            Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc');
            $p = (int) sw_pagamento($d['id'])['pagamento_id'];
            SiteBanco::transacao(fn (PDO $c) => Carteira::lancar($c, sc_id('sw_est'), 'aposta', -2000, 'aposta:9'));

            assertThrows(fn () => eg_como($f['usuarios'][0], fn () => Deposito::pedirEstorno($p, 'x')), 'Só Master e Administrador');
            assertThrows(fn () => $admin(fn () => Deposito::pedirEstorno($p, ' ')), 'motivo');
            assertThrows(fn () => $admin(fn () => Deposito::confirmarEstorno($p)), 'não está aguardando');
            $admin(fn () => Deposito::pedirEstorno($p, 'Contestação do cartão'));
            assertSameValue([0, 3000], sw_saldo('sw_est'), 'o que resta fica separado');
            assertSameValue('em_estorno', $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id']]))['situacao']);
            assertContainsText('faltaram 2000', implode('|', CarteiraConferencia::conferir()['pendencias']));
            $admin(fn () => Deposito::cancelarEstorno($p));
            assertSameValue([3000, 0], sw_saldo('sw_est'));

            $admin(fn () => Deposito::pedirEstorno($p, 'Contestação do cartão'));
            sw_creditar('sw_est', 500); // entrou depois: também cobre a falta
            $admin(fn () => Deposito::confirmarEstorno($p));
            assertSameValue([0, 0], sw_saldo('sw_est'));
            assertSameValue(['estornado', '3500'], [sw_pagamento($d['id'])['situacao'], (string) sw_pagamento($d['id'])['retido_centavos']]);
            assertThrows(fn () => $admin(fn () => Deposito::confirmarEstorno($p)), 'não está aguardando');
            assertThrows(fn () => $admin(fn () => Deposito::pedirEstorno(999999999, 'x')), 'não está creditado');

            sw_creditar('sw_est', 1500);
            assertSameValue([0, 0], sw_saldo('sw_est'), 'quem deve estorno não fica com saldo para sacar');

            // Estorno descoberto segura o saque pendente até alguém decidir.
            $e = sw_depositar($n);
            Deposito::avisar(sw_nsu($e['id']), 'tx-9', 'abc');
            $s = $n->ok('sacar', sw_saque(['valor_centavos' => 5000]))['id'];
            $r = (int) sw_pagamento($e['id'], 'tx-9')['pagamento_id'];
            $admin(fn () => Deposito::pedirEstorno($r, 'Contestação do cartão'));
            assertThrows(fn () => $admin(fn () => Saque::assumir($s)), 'estorno em aberto');
            assertThrows(fn () => $admin(fn () => Deposito::confirmarEstorno($r)), 'Resolva o saque antes');
            assertSameValue([0, 5000], sw_saldo('sw_est'), 'a recusa não separa nada');
            assertContainsText('não faça o Pix', $admin(fn () => tl_tela('SiteCarteiraList', ['fila' => 'saques'], fn ($t) => $t->onSearch([]))));
            $admin(fn () => Saque::recusar($s, 'Compra contestada'));
            $admin(fn () => Deposito::confirmarEstorno($r));
            assertSameValue([0, 0], sw_saldo('sw_est'));

            // Nunca creditado: só resta estornar, sem mexer no saldo. A volta do navegador basta para registrar.
            fx_pdo()->exec("UPDATE site.deposito SET pago_em = pago_em - interval '3 days' WHERE deposito_id = {$d['id']}");
            $volta = $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id'], 'transaction_nsu' => 'tx-2', 'slug' => 'abc']));
            assertSameValue(['estornado', date('Y-m-d')], [$volta['situacao'], substr($volta['concluido_em'], 0, 10)]);
            $gasto = fn () => (int) fx_pdo()->query("SELECT count(*) FROM site.tentativa")->fetchColumn();
            $antes = $gasto();
            $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id'], 'transaction_nsu' => 'tx-2', 'slug' => 'abc']));
            assertSameValue($antes, $gasto(), 'volta já resolvida não gasta o limite');
            $q = (int) sw_pagamento($d['id'], 'tx-2')['pagamento_id'];
            assertThrows(fn () => $admin(fn () => Deposito::cancelarEstorno($q)), 'só resta estornar');
            $ip->check = fn (array $c) => sw_pago($c, 4000);
            $v = sw_depositar($n);
            Deposito::avisar(sw_nsu($v['id']), 'tx-v', 'abc');
            fx_pdo()->exec("UPDATE site.deposito SET expira_em = now() WHERE deposito_id = {$v['id']}");
            $noExtrato = fn () => array_column($n->ok('extrato', sw_api())['itens'], 'situacao', 'ref')['d' . str_pad((string) $v['id'], 12, '0', STR_PAD_LEFT)];
            assertSameValue('pendente', $noExtrato(), 'pago com valor errado não é "não pago"');
            $admin(fn () => Deposito::confirmarEstorno((int) sw_pagamento($v['id'], 'tx-v')['pagamento_id']));
            assertSameValue('estornado', $noExtrato());
            assertSameValue(1, count($n->ok('extrato', sw_api(['situacao' => 'estornado']))['itens']));
            $admin(fn () => Deposito::confirmarEstorno($q));
            assertSameValue([0, 0], sw_saldo('sw_est'));
        });
    });
});

test('dívida de estorno: todo crédito que entra desconta o que faltou, uma vez, até quitar', function () {
    sw_com_carteira(function () {
        eg_com_fixture(function (array $f) {
            $n = sc_conta('sw_div');
            $id = sc_id('sw_div');
            $admin = fn (callable $fn) => eg_como($f['admin'], $fn);
            $lancar = fn (string $tipo, int $v, string $chave) => SiteBanco::transacao(fn (PDO $c) => Carteira::lancar($c, $id, $tipo, $v, $chave));
            $d = sw_depositar($n);
            Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc');
            $p = (int) sw_pagamento($d['id'])['pagamento_id'];
            $lancar('aposta', -4000, 'aposta:1');
            $admin(fn () => Deposito::pedirEstorno($p, 'Contestação'));
            $admin(fn () => Deposito::confirmarEstorno($p));
            $n->recusa(422, 'dívida de R$ 40,00', 'excluir', ['senha' => SC_SENHA]);
            assertSameValue([[0, 0], '1000'], [sw_saldo('sw_div'), (string) sw_pagamento($d['id'])['retido_centavos']]);

            $lancar('premio', 1500, 'premio:1');
            $lancar('premio', 1500, 'premio:1'); // repetido não credita nem desconta de novo
            assertSameValue([[0, 0], '2500'], [sw_saldo('sw_div'), (string) sw_pagamento($d['id'])['retido_centavos']]);
            assertContainsText('faltaram 2500', implode('|', CarteiraConferencia::conferir()['pendencias']));
            assertSameValue([], CarteiraConferencia::conferir()['diferencas']);

            // Depósito novo quita o resto; o que sobra é da pessoa.
            $e = sw_depositar($n);
            Deposito::avisar(sw_nsu($e['id']), 'tx-2', 'abc');
            assertSameValue([[2500, 0], '5000'], [sw_saldo('sw_div'), (string) sw_pagamento($d['id'])['retido_centavos']]);
            $lancar('premio', 700, 'premio:2');
            assertSameValue([3200, 0], sw_saldo('sw_div'), 'quitada, não desconta mais');
            assertSameValue(['diferencas' => [], 'pendencias' => []], CarteiraConferencia::conferir());

            $descontos = array_values(array_filter($n->ok('extrato', sw_api(['tipo' => 'estorno']))['itens'], fn ($i) => $i['operacao_id'] === $d['id']));
            assertSameValue([-2500, -1500, -1000], array_column($descontos, 'valor_centavos'), 'cada desconto aparece no extrato, ligado ao depósito');
            $lancar('aposta', -3200, 'aposta:2');
            assertSameValue(true, $n->ok('excluir', ['senha' => SC_SENHA])['excluida'], 'quitada, a conta pode sair');
        });
    });
});

test('dívida: estorno aberto sem saldo para cobrir também segura a exclusão da conta', function () {
    sw_com_carteira(function () {
        eg_com_fixture(function (array $f) {
            $n = sc_conta('sw_dv3');
            $d = sw_depositar($n);
            Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc');
            SiteBanco::transacao(fn (PDO $c) => Carteira::lancar($c, sc_id('sw_dv3'), 'aposta', -5000, 'aposta:1'));
            eg_como($f['admin'], fn () => Deposito::pedirEstorno((int) sw_pagamento($d['id'])['pagamento_id'], 'Contestação'));
            assertSameValue([0, 0], sw_saldo('sw_dv3'));
            $n->recusa(422, 'dívida de R$ 50,00', 'excluir', ['senha' => SC_SENHA]);
        });
    });
});

test('dívida de estorno: saque devolvido e reserva liberada também descontam', function () {
    sw_com_carteira(function () {
        eg_com_fixture(function (array $f) {
            $n = sc_conta('sw_dv2');
            $admin = fn (callable $fn) => eg_como($f['admin'], $fn);
            $d = sw_depositar($n);
            Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc');
            $s = $n->ok('sacar', sw_saque(['valor_centavos' => 5000]))['id'];
            $admin(fn () => Saque::assumir($s));
            $admin(fn () => Saque::pagar($s, 'E2E-DV'));
            $e = sw_depositar($n);
            Deposito::avisar(sw_nsu($e['id']), 'tx-2', 'abc');
            $p2 = (int) sw_pagamento($e['id'], 'tx-2')['pagamento_id'];
            $admin(fn () => Deposito::pedirEstorno($p2, 'Contestação')); // separa os 50
            $p1 = (int) sw_pagamento($d['id'])['pagamento_id'];
            $admin(fn () => Deposito::pedirEstorno($p1, 'Contestação'));
            $admin(fn () => Deposito::confirmarEstorno($p1));
            assertSameValue([[0, 5000], '0'], [sw_saldo('sw_dv2'), (string) sw_pagamento($d['id'])['retido_centavos']]);
            $admin(fn () => Deposito::cancelarEstorno($p2));
            assertSameValue([[0, 0], '5000'], [sw_saldo('sw_dv2'), (string) sw_pagamento($d['id'])['retido_centavos']], 'reserva liberada paga a dívida');
            $admin(fn () => Saque::devolver($s, 'Conta encerrada'));
            assertSameValue([5000, 0], sw_saldo('sw_dv2'), 'sem dívida, o saque devolvido volta inteiro');
        });
    });
});

test('estorno informado antes do aviso: o pagamento que chega depois não vira saldo', function () {
    sw_com_carteira(function () {
        $n = sc_conta('sw_ant');
        try {
            CarteiraConferencia::devolver(['tx-cedo', 'tx-cedo', str_repeat('x', 200), 'com espaço']);
            $d = sw_depositar($n);
            assertSameValue(true, Deposito::avisar(sw_nsu($d['id']), 'tx-cedo', 'abc'));
            assertSameValue([0, 0], sw_saldo('sw_ant'));
            assertSameValue(['estornado', null], [sw_pagamento($d['id'], 'tx-cedo')['situacao'], sw_pagamento($d['id'], 'tx-cedo')['lancamento_id']]);
            assertSameValue('estornado', $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d['id']]))['situacao']);
            assertSameValue([], CarteiraConferencia::conferir(['tx-cedo'])['diferencas']);
            assertSameValue(true, Deposito::avisar(sw_nsu($d['id']), 'tx-novo', 'abc'), 'outro pagamento do mesmo pedido credita');
            assertSameValue([5000, 0], sw_saldo('sw_ant'));
        } finally {
            fx_pdo()->exec("DELETE FROM site.transacao_estornada");
        }
    });
});

test('operador: tela mostra chave Pix e valor, exige o formulário da tela e registra cada ação', function () {
    sw_com_carteira(function () {
        eg_com_fixture(function (array $f) {
            $n = sc_conta('sw_tela');
            sc_sql('sw_tela', "nome = '<b>Ana</b>'");
            sw_creditar('sw_tela', 10000);
            $d = sw_depositar($n);
            Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc');
            $s = $n->ok('sacar', sw_saque(['valor_centavos' => 4300]))['id'];
            $p = (int) sw_pagamento($d['id'])['pagamento_id'];
            $sessao = \Adianti\Registry\TSession::class;
            $ver = fn (string $fila) => tl_tela('SiteCarteiraList', ['fila' => $fila], fn ($t) => $t->onSearch([]));
            $agir = function (string $acao, int $id, string $texto = '', ?string $token = null, string $verbo = 'POST') use ($sessao) {
                $_SERVER['REQUEST_METHOD'] = $verbo;
                $aberta = eg_saida(fn () => SiteCarteiraList::onAbrir(['acao' => $acao, 'registro' => $id]));
                assertTrue($aberta !== '', "diálogo de {$acao}");
                return eg_saida(fn () => SiteCarteiraList::onConfirmar(['acao' => $acao, 'registro' => $id, 'texto' => $texto, 'token' => $token ?? $sessao::getValue('OperadorSite_token')]));
            };
            try {
                assertContainsText('Só Master e Administrador', eg_como($f['usuarios'][0], fn () => eg_saida(fn () => (new SiteCarteiraList())->show())));
                eg_como($f['admin'], function () use ($ver, $agir, $s, $p) {
                    $html = $ver('saques');
                    foreach (['CPF: ***.982.247-**', '43,00', '&lt;b&gt;Ana', 'Aguardando', 'Assumir pagamento'] as $texto) {
                        assertContainsText($texto, $html);
                    }
                    assertTrue(!str_contains($html, '<b>Ana') && !str_contains($html, 'Registrar Pix feito'));
                    assertContainsText('Confirme a ação pela tela', $agir('assumir', $s, '', 'forjado'));
                    assertContainsText('Confirme a ação pela tela', $agir('assumir', $s, '', null, 'GET'));
                    assertSameValue('', eg_saida(fn () => SiteCarteiraList::onAbrir(['acao' => 'outra'])));
                    assertContainsText('Registrado', $agir('assumir', $s));
                    assertContainsText('Registrar Pix feito', $ver('saques'));
                    assertContainsText('CPF: 52998224725', $ver('saques'), 'quem assumiu precisa da chave inteira');
                    assertContainsText('Registrado', $agir('soltar', $s));
                    $agir('assumir', $s);
                    assertContainsText('comprovante', $agir('pagar', $s));
                    assertContainsText('Registrado', $agir('pagar', $s, 'E2E-9'));
                    assertContainsText('Comprovante E2E-9', $ver('saques_pagos'));
                    assertContainsText('Registrado', $agir('devolver', $s, 'Voltou'));
                    assertContainsText('Voltou', $ver('saques_recusados'));
                    assertContainsText('situação deste saque mudou', $agir('recusar', $s, 'x'));

                    assertContainsText('Pix tx-1', $ver('depositos'));
                    assertContainsText('Registrado', $agir('pedir_estorno', $p, 'Pediu de volta'));
                    assertContainsText('Pediu de volta', $ver('estornos'));
                    assertContainsText('Registrado', $agir('cancelar_estorno', $p));
                    $agir('pedir_estorno', $p, 'Pediu de volta');
                    assertContainsText('Registrado', $agir('estornar', $p));
                    assertContainsText('Estornado', $ver('estornados'));
                });
            } finally {
                foreach (['SiteCarteiraList_fila', 'SiteCarteiraList_busca', 'OperadorSite_token'] as $k) {
                    $sessao::setValue($k, null);
                }
            }
        });
    });
});

test('conferência: acha diferença plantada, estorno ausente, atraso e recupera pagamento avisado', function () {
    sw_com_carteira(function (object $ip) {
        eg_com_fixture(function (array $f) use ($ip) {
            $n = sc_conta('sw_conf');
            $id = sc_id('sw_conf');
            $pdo = fx_pdo();
            $certo = $ip->check;
            $d = sw_depositar($n);
            $ip->check = fn () => throw new RuntimeException('fora do ar');
            Deposito::avisar(sw_nsu($d['id']), 'tx-1', 'abc');
            $pdo->exec("UPDATE site.deposito_pagamento SET avisado_em = now() - interval '2 hours' WHERE deposito_id = {$d['id']}");
            assertContainsText("não confirmado há mais de 1 hora: depósito {$d['id']}", implode('|', CarteiraConferencia::conferir()['pendencias']));
            assertSameValue(0, CarteiraConferencia::recuperar());
            $ip->check = $certo;
            assertSameValue(1, CarteiraConferencia::recuperar());
            assertSameValue([5000, 0], sw_saldo('sw_conf'));
            $s = $n->ok('sacar', sw_saque())['id'];
            assertSameValue(['diferencas' => [], 'pendencias' => []], CarteiraConferencia::conferir());
            assertContainsText("fora do prazo: saque {$s}", implode('|', CarteiraConferencia::conferir([], new DateTimeImmutable('+10 days'))['pendencias']));
            $prazo = Saque::prazo(date('c'), 1);
            assertContainsText("vence hoje: saque {$s}", implode('|', CarteiraConferencia::conferir([], $prazo->setTime(8, 0))['pendencias']));
            $pdo->exec("UPDATE site.usuario SET excluido_em = now() WHERE usuario_id = {$id}");
            assertContainsText("Conta excluída com saldo: conta {$id}", implode('|', CarteiraConferencia::conferir()['pendencias']));
            $pdo->exec("UPDATE site.usuario SET excluido_em = NULL WHERE usuario_id = {$id}");

            // Pago sem aviso e sem volta: entra pela lista do aplicativo, com a mesma consulta.
            $d2 = sw_depositar($n);
            $nsu = sw_nsu($d2['id']);
            $ip->check = fn (array $c) => $c['slug'] === 'certo' ? sw_pago($c, 5000) : ['success' => false];
            assertSameValue(1, count(CarteiraConferencia::receber(["{$nsu} tx-app errado", 'linha-incompleta'])) - 1);
            assertSameValue([], CarteiraConferencia::receber(["{$nsu} tx-app certo"]), 'o slug errado do primeiro aviso não prende o pagamento');
            assertSameValue([8000, 2000], sw_saldo('sw_conf'));
            $ip->check = $certo;

            // Devolvido lá antes do crédito: nem a próxima execução nem outro aviso o transformam em saldo.
            $d5 = sw_depositar($n);
            // O mesmo aviso no pedido errado, que a InfinitePay não confirma, não leva a marca de estornado.
            $pdo->exec("INSERT INTO site.deposito_pagamento (deposito_id, transaction_nsu, slug) VALUES ({$d2['id']}, 'tx-dev', 'abc'), ({$d5['id']}, 'tx-dev', 'abc')");
            $ip->check = fn (array $c) => $c['order_nsu'] === sw_nsu($d5['id']) ? sw_pago($c, 5000) : ['success' => false];
            CarteiraConferencia::devolver(['tx-dev', 'tx-1', 'tx-nunca-vista']);
            CarteiraConferencia::recuperar();
            assertSameValue(['conferir', 'estornado'], [sw_pagamento($d2['id'], 'tx-dev')['situacao'], sw_pagamento($d5['id'], 'tx-dev')['situacao']]);
            $ip->check = $certo;
            assertSameValue([8000, 2000], sw_saldo('sw_conf'));
            assertSameValue('creditado', sw_pagamento($d['id'])['situacao'], 'o já creditado segue para a tela de estorno');
            assertSameValue([], array_filter(CarteiraConferencia::conferir(['tx-dev'])['diferencas'], fn ($x) => str_contains($x, 'tx-dev')));
            $pdo->exec("DELETE FROM site.deposito_pagamento WHERE transaction_nsu = 'tx-dev' AND situacao = 'conferir'");
            $pdo->exec('DELETE FROM site.transacao_estornada');

            // Avisos forjados em quantidade não barram a lista do operador.
            $d4 = sw_depositar($n);
            $pdo->exec("INSERT INTO site.deposito_pagamento (deposito_id, transaction_nsu, slug) SELECT {$d4['id']}, 'falso-' || g, 'x' FROM generate_series(1, 20) g");
            assertSameValue(false, Deposito::avisar(sw_nsu($d4['id']), 'tx-20', 'abc'));
            assertSameValue([], CarteiraConferencia::receber([sw_nsu($d4['id']) . ' tx-20 abc']));
            assertSameValue([13000, 2000], sw_saldo('sw_conf'));
            $pdo->exec("DELETE FROM site.deposito_pagamento WHERE transaction_nsu LIKE 'falso-%'");

            // Conta da InfinitePay retirada do ambiente: a conferência e a consulta seguem.
            $d3 = sw_depositar($n);
            putenv('SITE_INFINITEPAY_HANDLE=');
            assertSameValue(false, Deposito::avisar(sw_nsu($d3['id']), 'tx-sem-loja', 'abc'));
            assertSameValue([0, 'pendente'], [CarteiraConferencia::recuperar(), $n->ok('consultarOperacao', sw_api(['tipo' => 'deposito', 'id' => $d3['id']]))['situacao']]);
            putenv('SITE_INFINITEPAY_HANDLE=site-teste');

            assertContainsText('não registrado aqui: transação tx-1', implode('|', CarteiraConferencia::conferir(['tx-1'])['diferencas']));
            assertContainsText('transação tx-nunca-vista', implode('|', CarteiraConferencia::conferir(['tx-nunca-vista'])['diferencas']));

            // Cada adulteração aparece e, desfeita, some.
            $plantar = [
                ["UPDATE site.carteira SET disponivel_centavos = disponivel_centavos + 1 WHERE usuario_id = {$id}", "UPDATE site.carteira SET disponivel_centavos = disponivel_centavos - 1 WHERE usuario_id = {$id}", 'soma dos lançamentos'],
                ["UPDATE site.carteira SET disponivel_centavos = disponivel_centavos + 1, reservado_centavos = reservado_centavos - 1 WHERE usuario_id = {$id}", "UPDATE site.carteira SET disponivel_centavos = disponivel_centavos - 1, reservado_centavos = reservado_centavos + 1 WHERE usuario_id = {$id}", 'Reserva diferente'],
                ["UPDATE site.deposito SET pago_em = NULL WHERE deposito_id = {$d['id']}", "UPDATE site.deposito SET pago_em = now() WHERE deposito_id = {$d['id']}", 'sem o crédito certo'],
                ["UPDATE site.saque SET situacao = 'pago', comprovante = 'x' WHERE saque_id = {$s}", "UPDATE site.saque SET situacao = 'solicitado', comprovante = NULL WHERE saque_id = {$s}", 'Saque sem o débito'],
                ["UPDATE site.deposito_pagamento SET situacao = 'estornado', retido_centavos = 5000 WHERE deposito_id = {$d['id']}", "UPDATE site.deposito_pagamento SET situacao = 'creditado', retido_centavos = 0 WHERE deposito_id = {$d['id']}", 'Estorno de depósito sem o débito'],
            ];
            foreach ($plantar as [$faz, $desfaz, $texto]) {
                $pdo->exec($faz);
                $achadas = implode('|', CarteiraConferencia::conferir()['diferencas']);
                $pdo->exec($desfaz);
                assertContainsText($texto, $achadas);
            }
        });
    });
});

test('site-pix.php e conferir-carteira.php: aviso forjado pede reenvio, sem expor nada; o script roda e aponta diferença', function () {
    sw_com_carteira(function (object $ip, string $senha) {
        $n = sc_conta('sw_http');
        $d = sw_depositar($n);
        $env = ['SITE_DATABASE_USER' => SP_LOGIN, 'SITE_DATABASE_PASS' => $senha, 'APP_ENV' => 'test', 'SITE_INFINITEPAY_BASE' => 'http://127.0.0.1:9'];
        seg_com_servidor($env, function ($pedir) use ($d) {
            foreach ([[], ['order_nsu' => sw_nsu($d['id']), 'transaction_nsu' => 'tx-1', 'invoice_slug' => 'abc'], ['order_nsu' => ['x']]] as $corpo) {
                $r = $pedir('site-pix.php', $corpo);
                assertSameValue([400, '{"success":false}'], [$r['http'], $r['corpo']]);
            }
        });
        assertSameValue('conferir', sw_pagamento($d['id'])['situacao'], 'referência guardada para tentar de novo');
        $rodar = function (string $arquivo = '') use ($env): array {
            exec(implode(' ', array_map(fn ($k, $v) => "{$k}=" . escapeshellarg($v), array_keys($env), $env)) . ' DATABASE_NAME=teste ' . PHP_BINARY . ' scripts/conferir-carteira.php ' . $arquivo . ' 2>/dev/null', $linhas, $codigo);
            return [$codigo, implode("\n", $linhas)];
        };
        [$codigo, $texto] = $rodar();
        assertSameValue(0, $codigo, $texto);
        assertContainsText('sem diferença', $texto);
        $lista = tempnam(sys_get_temp_dir(), 'sw');
        file_put_contents($lista, "tx-perdida\n\n");
        [$codigo, $texto] = $rodar($lista);
        unlink($lista);
        assertSameValue(1, $codigo);
        assertContainsText('DIFERENÇA Estornado na InfinitePay', $texto);
        assertSameValue(2, $rodar('/nao/existe')[0]);
        file_put_contents($lista, 'pedido tx abc');
        [$codigo, $texto] = $rodar('/dev/null ' . $lista);
        unlink($lista);
        assertSameValue(1, $codigo);
        assertContainsText('DIFERENÇA Recebido na InfinitePay', $texto);
        $rodar(); // sem arquivo: não apaga o que o arquivo mostrou
        $tarefas = fx_pdo()->query('SELECT nome, falhas FROM site.tarefa WHERE nome <> \'apurar-site\' ORDER BY nome')->fetchAll(PDO::FETCH_KEY_PAIR);
        assertSameValue(['arquivo-estornados' => 0, 'arquivo-recebidos' => 1, 'conferir-carteira' => 0, 'vigiar' => 0], $tarefas);
        fx_pdo()->exec('DELETE FROM site.tarefa');
    });
});
