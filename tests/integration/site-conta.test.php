<?php

declare(strict_types=1);

/** Conta do usuário final do site: cadastro, código, sessão, limites e dados pessoais. Usa sp_com_login() e seg_com_servidor(). */

const SC_SEGREDO = 'segredo-de-teste-do-site-com-32-caracteres';
const SC_SENHA = 'senha-de-teste';

/** Navegador de mentira: guarda o cookie e o token de acesso e chama a porta no mesmo processo. */
class ScNavegador
{
    /** @var list<array{string, string, string}> destino, assunto e texto */
    public static array $emails = [];
    public string $cookie = '';
    public string $acesso = '';
    public string $origem = 'http://site.teste';
    public string $aparelho = 'Navegador de teste';
    /** Tempo da resposta, sem o envio de e-mail, que vem depois. */
    public float $ms = 0;

    /** @return array{int, mixed} */
    public function chamar(string $metodo, array $dados = [], string $endereco = '10.0.0.1'): array
    {
        $_SERVER['REMOTE_ADDR'] = $endereco;
        $_SERVER['HTTP_HOST'] = 'site.teste';
        $_SERVER['HTTP_ORIGIN'] = $this->origem;
        $_SERVER['HTTP_USER_AGENT'] = $this->aparelho;
        $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$this->acesso}";
        $_COOKIE = $this->cookie === '' ? [] : [SiteCookie::NOME => $this->cookie];
        SiteCookie::$gravador = function (string $nome, string $valor, array $opcoes): void {
            assertSameValue([true, 'Strict'], [$opcoes['httponly'], $opcoes['samesite']]);
            $this->cookie = $valor;
        };
        $inicio = hrtime(true);
        [$http, $corpo] = SitePorta::atender(['method' => $metodo] + $dados + ['class' => 'SiteContaRestService']);
        $this->ms = (hrtime(true) - $inicio) / 1e6;
        SiteEmail::enviarPendentes(); // como site.php, depois da resposta
        $resposta = json_decode($corpo, true)['data'];
        $this->acesso = $resposta['acesso'] ?? $this->acesso;
        return [$http, $resposta];
    }

    public function ok(string $metodo, array $dados = [], string $endereco = '10.0.0.1'): mixed
    {
        [$http, $resposta] = $this->chamar($metodo, $dados, $endereco);
        assertSameValue(200, $http, $metodo . ' ' . json_encode($resposta, JSON_UNESCAPED_UNICODE));
        return $resposta;
    }

    public function recusa(int $http, string $mensagem, string $metodo, array $dados = [], string $endereco = '10.0.0.1'): void
    {
        [$veio, $resposta] = $this->chamar($metodo, $dados, $endereco);
        assertSameValue($http, $veio, $metodo . ' ' . json_encode($resposta, JSON_UNESCAPED_UNICODE));
        assertContainsText($mensagem, $resposta);
    }

    public static function codigo(): string
    {
        $email = end(self::$emails);
        assertTrue($email !== false && preg_match('/\b(\d{6})\b/', $email[2], $m) === 1, 'e-mail com código');
        return $m[1];
    }
}

function sc_limpar(): void
{
    $pdo = fx_pdo();
    $ids = "SELECT usuario_id FROM site.usuario WHERE email LIKE '%@sc.teste' OR (excluido_em IS NOT NULL AND nome = 'Conta excluída')";
    $pdo->exec("UPDATE site.deposito_pagamento SET lancamento_id = NULL WHERE deposito_id IN (SELECT deposito_id FROM site.deposito WHERE usuario_id IN ({$ids}))");
    $pdo->exec("DELETE FROM site.deposito_pagamento WHERE deposito_id IN (SELECT deposito_id FROM site.deposito WHERE usuario_id IN ({$ids}))");
    foreach (['brinde', 'ranking_semana', 'palpiteiro'] as $tabela) { // palpites, curtidas e denúncias saem com o perfil
        $pdo->exec("DELETE FROM site.{$tabela} WHERE usuario_id IN ({$ids})");
    }
    $pdo->exec('DELETE FROM site.ranking_fechamento f WHERE NOT EXISTS (SELECT 1 FROM site.ranking_semana r WHERE r.semana = f.semana)');
    $pdo->exec('DELETE FROM site.palpite_sorteio s WHERE NOT EXISTS (SELECT 1 FROM site.palpite p WHERE p.sorteio_id = s.sorteio_id)');
    $apostas = "SELECT jb_id FROM site.aposta_usuario WHERE usuario_id IN ({$ids})";
    $lista = implode(',', $pdo->query($apostas)->fetchAll(PDO::FETCH_COLUMN)) ?: '0';
    foreach (['aposta_premio', 'aposta_usuario'] as $tabela) {
        $pdo->exec("DELETE FROM site.{$tabela} WHERE usuario_id IN ({$ids})");
    }
    $pdo->exec("DELETE FROM public.mov_jb WHERE jb_id IN ({$lista})");
    $pdo->exec('DELETE FROM site.sorteio_apurado s WHERE NOT EXISTS (SELECT 1 FROM site.aposta_usuario a JOIN public.mov_jb_sorteio js USING (jb_id) WHERE js.sorteio_id = s.sorteio_id)');
    $pdo->exec('ALTER TABLE site.auditoria_operador DISABLE TRIGGER trg_auditoria_operador_fixa');
    $pdo->exec("DELETE FROM site.auditoria_operador WHERE usuario_id IN ({$ids})");
    $pdo->exec('ALTER TABLE site.auditoria_operador ENABLE TRIGGER trg_auditoria_operador_fixa');
    $pdo->exec("DELETE FROM site.rodada_parada WHERE rodada_id IN (SELECT rodada_id FROM site.rodada WHERE usuario_id IN ({$ids}))");
    foreach (['rodada', 'chamado', 'ajuste', 'deposito', 'saque', 'carteira_lancamento', 'carteira'] as $tabela) {
        $pdo->exec("DELETE FROM site.{$tabela} WHERE usuario_id IN ({$ids})");
    }
    $pdo->exec("DELETE FROM site.auditoria WHERE usuario_id IN ({$ids}) OR usuario_id IS NULL");
    $pdo->exec("DELETE FROM site.usuario WHERE usuario_id IN ({$ids})");
    $pdo->exec('DELETE FROM site.tentativa');
    $pdo->prepare('DELETE FROM site.pausa_excluida WHERE email_hash = ?')->execute([SiteConta::hashEmail('sc_foge@sc.teste')]);
}

/** Roda $fn com a conexão do papel do site, segredo e e-mail de teste; limpa antes e depois. */
function sc_com_site(callable $fn): void
{
    $conexao = \Adianti\Database\TConnection::getDatabaseInfo('site');
    $servidor = $_SERVER;
    sp_com_login(function (string $senha) use ($fn, $conexao, $servidor) {
        putenv('SITE_JWT_SECRET=' . SC_SEGREDO);
        \Adianti\Database\TConnection::setDatabaseInfo('site', ['user' => SP_LOGIN, 'pass' => $senha] + $conexao);
        ScNavegador::$emails = [];
        SiteEmail::$enviador = function (string ...$email): void { ScNavegador::$emails[] = $email; };
        sc_limpar();
        $aberto = fx_pdo()->query("SELECT valor FROM site.parametro WHERE chave = 'site_aberto'")->fetchColumn();
        sp_parametro('site_aberto', 'S');
        try {
            $fn($senha);
        } finally {
            sc_limpar();
            sp_parametro('site_aberto', $aberto === false ? null : $aberto);
            SiteEmail::$enviador = SiteCookie::$gravador = null;
            \Adianti\Database\TConnection::setDatabaseInfo('site', $conexao);
            putenv('SITE_JWT_SECRET');
            $_SERVER = $servidor;
            $_COOKIE = [];
        }
    });
}

function sc_dados(string $login, array $troca = []): array
{
    return $troca + [
        'nome' => 'Pessoa de Teste', 'email' => "{$login}@sc.teste", 'telefone' => '(11) 98765-4321', 'login' => $login,
        'nascimento' => '1990-05-20', 'senha' => SC_SENHA, 'aceite' => true,
    ];
}

/** Cadastra, confirma e devolve o navegador com a sessão aberta. */
function sc_conta(string $login): ScNavegador
{
    $n = new ScNavegador();
    $n->ok('cadastrar', sc_dados($login));
    $n->ok('confirmarEmail', ['login' => $login, 'codigo' => ScNavegador::codigo()]);
    fx_pdo()->exec('DELETE FROM site.tentativa');
    return $n;
}

/** Chamadas HTTP simultâneas. Com $durante, ele roda quando todas já saíram e antes de esperar a resposta. */
function sc_simultaneas(int $porta, array $pedidos, ?callable $durante = null): array
{
    $multi = curl_multi_init();
    $chs = [];
    foreach ($pedidos as [$metodo, $dados, $headers]) {
        $chs[] = $ch = curl_init("http://127.0.0.1:{$porta}/site.php");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 15, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['class' => 'SiteContaRestService', 'method' => $metodo] + $dados),
            CURLOPT_HTTPHEADER => ["Origin: https://127.0.0.1:{$porta}", ...$headers],
        ]);
        curl_multi_add_handle($multi, $ch);
    }
    do {
        curl_multi_exec($multi, $rodando);
        if ($durante !== null && $durante()) {
            $durante = null;
        }
        curl_multi_select($multi, 0.05);
    } while ($rodando);
    return array_map(fn ($ch) => [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) curl_multi_getcontent($ch)], $chs);
}

/** Segura a linha da conta, espera a chamada HTTP parar na trava, roda $sql e solta. Devolve a resposta da chamada. */
function sc_no_meio(int $porta, array $pedido, int $usuarioId, string $sql): array
{
    $c = fx_pdo();
    $c->beginTransaction();
    $c->exec("SELECT 1 FROM site.usuario WHERE usuario_id = {$usuarioId} FOR UPDATE");
    $soltou = false;
    $resposta = sc_simultaneas($porta, [$pedido], function () use ($c, $sql, &$soltou): bool {
        $parado = $c->query('SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))')->fetchColumn(); // pg_stat_activity fica congelada dentro da transação
        if ($parado) {
            $c->exec($sql);
            $c->commit();
        }
        return $soltou = (bool) $parado;
    })[0];
    if (!$soltou) {
        $c->rollBack();
    }
    assertTrue($soltou, "{$pedido[0]} espera a trava da conta");
    return $resposta;
}

function sc_sql(string $login, string $atribuicao): void
{
    fx_pdo()->prepare("UPDATE site.usuario SET {$atribuicao} WHERE login = ?")->execute([$login]);
}

function sc_id(string $login): int
{
    $s = fx_pdo()->prepare('SELECT usuario_id FROM site.usuario WHERE login = ?');
    $s->execute([$login]);
    return (int) $s->fetchColumn();
}

/** Envelhece o código para liberar reenvio ou vencer. */
function sc_codigo(string $login, string $atribuicao): void
{
    fx_pdo()->exec("UPDATE site.codigo_email SET {$atribuicao} WHERE usuario_id = " . sc_id($login));
}

/** Envelhece as trocas de refresh da pessoa para além da tolerância de `SiteToken::renovar`. */
function sc_passar_tolerancia(string $login): void
{
    fx_pdo()->exec("UPDATE site.token SET trocado_em = trocado_em - interval '11 seconds' WHERE usuario_id = " . sc_id($login));
}

test('conta: idade no dia do aniversário, na véspera e em 29 de fevereiro', function () {
    $maior = fn (string $nascimento, string $agora) => SiteConta::maiorDeIdade(new DateTimeImmutable($nascimento), new DateTimeImmutable($agora));
    assertTrue($maior('2008-12-30', '2026-12-30T00:00:00-03:00'), '18 anos hoje');
    assertTrue(!$maior('2008-12-31', '2026-12-30T23:59:59-03:00'), '18 anos amanhã');
    assertTrue(!$maior('2008-12-31', '2026-12-31T02:00:00+00:00'), 'em São Paulo ainda é véspera');
    assertTrue($maior('2008-12-31', '2026-12-31T03:00:00+00:00'), 'virou o dia em São Paulo');
    assertTrue(!$maior('2008-02-29', '2026-02-28T12:00:00-03:00'), '29/02 em ano comum: ainda não');
    assertTrue($maior('2008-02-29', '2026-03-01T00:00:00-03:00'), '29/02 em ano comum: 1º de março');
});

test('conta: validação dos campos do cadastro', function () {
    $agora = new DateTimeImmutable('2026-12-30T12:00:00-03:00');
    $ok = SiteConta::validarCadastro(sc_dados(' Fulana.1 ', ['email' => ' Fulana@SC.teste ', 'nome' => " Fulana   de  Tal "]), $agora);
    assertSameValue(['Fulana de Tal', 'fulana@sc.teste', '11987654321', 'fulana.1'], [$ok['nome'], $ok['email'], $ok['telefone'], $ok['login']]);
    assertSameValue(null, SiteConta::telefone(''));
    $recusas = [
        [['aceite' => 'true'], 'Aceite os termos'], [['login' => 'ab'], '3 a 20'], [['login' => 'joão'], '3 a 20'],
        [['login' => str_repeat('a', 21)], '3 a 20'], [['login' => ['a']], '3 a 20'],
        [['email' => 'semarroba'], 'e-mail válido'], [['nome' => 'Jo'], 'nome completo'], [['nome' => '<b>Ana</b>'], 'nome completo'],
        [['nome' => "\xff\xfe\xfd"], 'nome completo'], [['telefone' => '123'], 'DDD'], [['senha' => '1234567'], '8 a 72'],
        [['senha' => str_repeat('a', 73)], '8 a 72'], [['senha' => "12345678\0"], '8 a 72'], [['nascimento' => '2008-12-31'], '18 anos'],
        [['nascimento' => '1990-02-30'], 'data de nascimento'], [['nascimento' => '1890-01-01'], 'data de nascimento'], [['nascimento' => null], 'data de nascimento'],
    ];
    foreach ($recusas as [$troca, $mensagem]) {
        assertThrows(fn () => SiteConta::validarCadastro(sc_dados('fulana', $troca), $agora), $mensagem);
    }
});

test('conta: cadastro, código e entrada', function () {
    sc_com_site(function () {
        $n = new ScNavegador();
        assertSameValue(['login' => 'sc_ana', 'email' => 's***@sc.teste'], $n->ok('cadastrar', sc_dados('SC_Ana')));
        assertSameValue('', $n->cookie, 'cadastro não abre sessão');
        $codigo = ScNavegador::codigo();
        assertTrue(!str_contains(json_encode(fx_pdo()->query('SELECT * FROM site.codigo_email')->fetchAll()), $codigo), 'código só com hash');

        $n->recusa(422, 'Este usuário já existe', 'cadastrar', sc_dados('sc_ana', ['email' => 'outra@sc.teste']));
        $n->recusa(422, 'já tem conta', 'cadastrar', sc_dados('sc_outra', ['email' => 'SC_ANA@sc.teste']));

        // Senha certa sem e-mail confirmado: pede o código, sem sessão.
        assertSameValue(['confirmar' => true, 'login' => 'sc_ana', 'email' => 's***@sc.teste'], $n->ok('entrar', ['login' => 'sc_ana', 'senha' => SC_SENHA]));
        $n->recusa(422, 'Código incorreto', 'confirmarEmail', ['login' => 'sc_ana', 'codigo' => $codigo === '000000' ? '000001' : '000000']);

        $s = $n->ok('confirmarEmail', ['login' => 'SC_ANA', 'codigo' => " {$codigo} "]);
        assertSameValue(['acesso', 'usuario', 'expira_em_segundos'], array_keys($s), 'refresh só no cookie');
        assertSameValue(64, strlen($n->cookie));
        assertTrue(!str_contains(json_encode(fx_pdo()->query('SELECT * FROM site.token')->fetchAll()), $n->cookie), 'refresh só com hash');
        $n->recusa(422, 'Código incorreto', 'confirmarEmail', ['login' => 'sc_ana', 'codigo' => $codigo]);

        $me = $n->ok('me');
        assertSameValue(['sc_ana', '11987654321', 'pendente', null, null], [$me['login'], $me['telefone'], $me['verificacao'], $me['pausada'], $me['pausada_ate']]);

        $outro = new ScNavegador();
        $outro->ok('entrar', ['login' => 'SC_Ana', 'senha' => SC_SENHA]);
        $outro->recusa(422, 'Usuário ou senha incorretos', 'entrar', ['login' => 'sc_ana', 'senha' => 'errada-errada']);
        $outro->recusa(422, 'Usuário ou senha incorretos', 'entrar', ['login' => 'sc_ninguem', 'senha' => SC_SENHA]);
        $outro->recusa(422, 'Usuário ou senha incorretos', 'entrar', ['login' => ['x'], 'senha' => ['y']]);

        // Cadastro abandonado há mais de um dia libera o usuário e o e-mail.
        $n->ok('cadastrar', sc_dados('sc_abandono'));
        $n->recusa(422, 'já existe', 'cadastrar', sc_dados('sc_abandono'));
        sc_sql('sc_abandono', "criado_em = now() - interval '25 hours', bloqueado_em = now()");
        $n->recusa(422, 'já existe', 'cadastrar', sc_dados('sc_abandono')); // bloqueada não se libera
        sc_sql('sc_abandono', 'bloqueado_em = NULL');
        sc_sql('sc_ana', "criado_em = now() - interval '25 hours', confirmado_em = NULL"); // nem apagando a confirmação
        $n->recusa(422, 'já existe', 'cadastrar', sc_dados('sc_ana'));
        $n->ok('cadastrar', sc_dados('sc_abandono'));
    });
});

test('conta: código vencido, esgotado, trocado e de outra finalidade', function () {
    sc_com_site(function () {
        $n = new ScNavegador();
        $n->ok('cadastrar', sc_dados('sc_cod'));
        $primeiro = ScNavegador::codigo();
        $usar = fn (string $codigo) => $n->chamar('confirmarEmail', ['login' => 'sc_cod', 'codigo' => $codigo])[0];

        // Reenvio antes de 60 segundos responde igual e não manda nada.
        $n->ok('reenviarCodigo', ['login' => 'sc_cod']);
        $n->ok('reenviarCodigo', ['login' => 'sc_ninguem']);
        assertSameValue(1, count(ScNavegador::$emails));

        sc_codigo('sc_cod', "expira_em = now() - interval '1 second'");
        assertSameValue(422, $usar($primeiro), 'vencido');

        sc_codigo('sc_cod', "criado_em = now() - interval '61 seconds'");
        $n->ok('reenviarCodigo', ['login' => 'sc_cod']);
        $segundo = ScNavegador::codigo();
        assertSameValue(2, count(ScNavegador::$emails));
        $errado = $segundo === '111111' ? '222222' : '111111';
        for ($i = 0; $i < SiteCodigo::TENTATIVAS; $i++) {
            assertSameValue(422, $usar($errado));
        }
        assertSameValue(422, $usar($segundo), 'esgotado: nem o certo vale');

        sc_codigo('sc_cod', "criado_em = now() - interval '61 seconds'");
        $n->ok('reenviarCodigo', ['login' => 'sc_cod']);
        assertSameValue(200, $usar(ScNavegador::codigo()));

        // Dois códigos vigentes ao mesmo tempo: o de uma finalidade não serve na outra.
        fx_pdo()->exec('DELETE FROM site.codigo_email WHERE usuario_id = ' . sc_id('sc_cod'));
        SiteBanco::transacao(function (PDO $c) {
            $id = sc_id('sc_cod');
            [$confirmar, $senha] = [SiteCodigo::criar($c, $id, SiteCodigo::CONFIRMAR), SiteCodigo::criar($c, $id, SiteCodigo::SENHA)];
            assertTrue($confirmar === $senha || !SiteCodigo::usar($c, $id, SiteCodigo::CONFIRMAR, $senha), 'de senha não confirma');
            assertTrue($confirmar === $senha || !SiteCodigo::usar($c, $id, SiteCodigo::SENHA, $confirmar), 'de confirmação não troca senha');
            assertTrue(SiteCodigo::usar($c, $id, SiteCodigo::CONFIRMAR, $confirmar) && SiteCodigo::usar($c, $id, SiteCodigo::SENHA, $senha));
            assertTrue(!SiteCodigo::usar($c, $id, SiteCodigo::SENHA, $senha), 'usado');
        });
        // Mesmo número nas duas finalidades gera hash diferente.
        $hash = new ReflectionMethod(SiteCodigo::class, 'hash');
        assertTrue($hash->invoke(null, 1, SiteCodigo::CONFIRMAR, '123456') !== $hash->invoke(null, 1, SiteCodigo::SENHA, '123456'));
    });
});

test('conta: recuperação responde igual com e sem conta, e a senha nova encerra as sessões', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_rec');
        $enviados = count(ScNavegador::$emails);
        $enviador = SiteEmail::$enviador;
        SiteEmail::$enviador = function (string ...$email) use ($enviador): void {
            usleep(800000); // SMTP lento
            $enviador(...$email);
        };
        $tempos = $totais = [];
        foreach (['sc_rec@sc.teste', 'ninguem@sc.teste'] as $email) {
            $inicio = hrtime(true);
            assertSameValue([200, ['enviado' => true]], $n->chamar('recuperarSenha', ['email' => $email]));
            $tempos[] = $n->ms;
            $totais[] = (hrtime(true) - $inicio) / 1e6;
        }
        assertTrue(max($tempos) < 400, 'a resposta não espera o envio: ' . implode(' e ', $tempos));
        assertTrue(abs($totais[0] - $totais[1]) < 300, 'o script dura o mesmo: ' . implode(' e ', $totais));
        assertSameValue($enviados + 1, count(ScNavegador::$emails));

        $codigo = ScNavegador::codigo();
        $n->recusa(422, 'Código incorreto', 'redefinirSenha', ['email' => 'ninguem@sc.teste', 'codigo' => $codigo, 'senha' => 'outra-senha']);
        $n->ok('redefinirSenha', ['email' => 'sc_rec@sc.teste', 'codigo' => $codigo, 'senha' => 'outra-senha']);
        $n->recusa(401, 'Entre na sua conta', 'me');
        $n->recusa(422, 'incorretos', 'entrar', ['login' => 'sc_rec', 'senha' => SC_SENHA]);
        $n->ok('entrar', ['login' => 'sc_rec', 'senha' => 'outra-senha']);
    });
});

test('sessão: renova com rotação, e refresh repetido derruba a família', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_ses');
        $antigo = $n->cookie;
        $n->ok('renovar');
        assertTrue($n->cookie !== $antigo, 'refresh trocado');
        $n->ok('me');

        $ladrao = new ScNavegador();
        $ladrao->cookie = $antigo;
        sc_passar_tolerancia('sc_ses');
        $ladrao->recusa(401, 'Entre na sua conta', 'renovar');
        assertSameValue('', $ladrao->cookie, 'cookie apagado');
        $n->recusa(401, 'Entre na sua conta', 'me');
        $n->recusa(401, 'Entre na sua conta', 'renovar');
        assertSameValue(1, (int) fx_pdo()->query("SELECT count(*) FROM site.auditoria WHERE evento = 'refresh_repetido' AND usuario_id = " . sc_id('sc_ses'))->fetchColumn());

        // Sem cookie, vencido, de conta bloqueada ou de outra origem.
        (new ScNavegador())->recusa(401, 'Entre na sua conta', 'renovar');
        $n->ok('entrar', ['login' => 'sc_ses', 'senha' => SC_SENHA]);
        foreach (['http://outro.teste', 'http://site.teste:81', 'null', ''] as $origem) {
            $n->origem = $origem;
            $n->recusa(401, 'Entre na sua conta', 'renovar');
            $n->recusa(401, 'Entre na sua conta', 'sair');
            $n->recusa(401, 'Entre na sua conta', 'entrar', ['login' => 'sc_ses', 'senha' => SC_SENHA]);
        }
        $n->origem = 'http://site.teste';
        $n->ok('renovar');
        fx_pdo()->exec("UPDATE site.token SET expira_em = now() - interval '1 second' WHERE usuario_id = " . sc_id('sc_ses'));
        $n->recusa(401, 'Entre na sua conta', 'renovar');

        $n->ok('entrar', ['login' => 'sc_ses', 'senha' => SC_SENHA]);
        sc_sql('sc_ses', 'bloqueado_em = now()');
        $n->recusa(401, 'Entre na sua conta', 'me');
        $n->recusa(401, 'Entre na sua conta', 'renovar');
        $n->recusa(422, 'Conta bloqueada', 'entrar', ['login' => 'sc_ses', 'senha' => SC_SENHA]);
    });
});

test('sessão: resposta perdida da renovação não derruba a pessoa, e a cópia continua sendo descoberta', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_tol');
        $id = sc_id('sc_tol');
        $vivos = fn () => (int) fx_pdo()->query("SELECT count(*) FROM site.token WHERE usuario_id = {$id} AND trocado_em IS NULL AND revogado_em IS NULL")->fetchColumn();
        $antigo = $n->cookie;
        $n->ok('renovar');
        $perdido = $n->cookie; // a resposta com ele não chegou
        $n->cookie = $antigo;
        $n->ok('renovar');
        $n->ok('me');
        assertSameValue(1, $vivos(), 'um só refresh vivo por sessão');

        // O refresh recebido na segunda tentativa é o que vale dali em diante.
        sc_passar_tolerancia('sc_tol');
        $n->ok('renovar');

        // Quem ficou com o sucessor aposentado é descoberto assim que passa a tolerância.
        $copia = new ScNavegador();
        $copia->cookie = $perdido;
        $copia->recusa(401, 'Entre na sua conta', 'renovar');
        $n->recusa(401, 'Entre na sua conta', 'renovar');
        assertSameValue(0, $vivos());

        // Sessão encerrada não volta pela tolerância.
        $n->ok('entrar', ['login' => 'sc_tol', 'senha' => SC_SENHA]);
        $antigo = $n->cookie;
        $n->ok('renovar');
        $n->ok('sair');
        $n->cookie = $antigo;
        $n->recusa(401, 'Entre na sua conta', 'renovar');

        // Nem a de conta bloqueada.
        $n->ok('entrar', ['login' => 'sc_tol', 'senha' => SC_SENHA]);
        $antigo = $n->cookie;
        $n->ok('renovar');
        sc_sql('sc_tol', 'bloqueado_em = now()');
        $n->cookie = $antigo;
        $n->recusa(401, 'Entre na sua conta', 'renovar');
    });
});

test('sessão: sair, sair de todos e trocar a senha', function () {
    sc_com_site(function () {
        $a = sc_conta('sc_sair');
        $b = new ScNavegador();
        $b->ok('entrar', ['login' => 'sc_sair', 'senha' => SC_SENHA]);

        $a->recusa(422, 'Senha incorreta', 'trocarSenha', ['senha' => 'errada-errada', 'nova' => 'nova-senha-1']);
        $a->ok('recuperarSenha', ['email' => 'sc_sair@sc.teste']);
        $a->ok('trocarSenha', ['senha' => SC_SENHA, 'nova' => 'nova-senha-1']);
        // Código pedido antes da troca não desfaz a troca.
        $b->recusa(422, 'Código incorreto', 'redefinirSenha', ['email' => 'sc_sair@sc.teste', 'codigo' => ScNavegador::codigo(), 'senha' => 'senha-ladra']);
        $a->ok('me');
        $b->recusa(401, 'Entre na sua conta', 'me');

        $b->ok('entrar', ['login' => 'sc_sair', 'senha' => 'nova-senha-1']);
        $b->ok('sair');
        assertSameValue('', $b->cookie);
        $b->ok('sair'); // sem sessão, não reclama
        $b->recusa(401, 'Entre na sua conta', 'me');
        $a->ok('me');

        // Entrar de novo no mesmo navegador encerra a sessão que estava no cookie.
        $b->ok('entrar', ['login' => 'sc_sair', 'senha' => 'nova-senha-1']);
        $outraAba = clone $b;
        $b->ok('entrar', ['login' => 'sc_sair', 'senha' => 'nova-senha-1']);
        $outraAba->recusa(401, 'Entre na sua conta', 'me');
        $b->ok('sairDeTodos');
        $a->recusa(401, 'Entre na sua conta', 'me');
        $b->recusa(401, 'Entre na sua conta', 'me');
    });
});

test('sessão: token do app, de outra audiência, adulterado ou vencido é recusado', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_tok');
        $bom = (array) \Firebase\JWT\JWT::decode($n->acesso, new \Firebase\JWT\Key(SC_SEGREDO, 'HS256'));
        $assinar = fn (array $troca) => \Firebase\JWT\JWT::encode($troca + $bom, SC_SEGREDO, 'HS256');
        $ruins = [
            seg_access((string) getenv('APP_SEED')), $assinar(['aud' => 'app']), $assinar(['exp' => time() - 1]),
            $assinar(['sub' => (string) ($bom['sub'] + 1)]), $n->acesso . 'x', 'lixo', '',
            rtrim(strtr(base64_encode('{"alg":["HS256"]}'), '+/', '-_'), '=') . strstr($n->acesso, '.'),
        ];
        foreach ($ruins as $i => $token) {
            assertSameValue(null, SiteToken::autenticar($token), "token {$i}");
        }
        $n->ok('me');

        putenv('SITE_JWT_SECRET=curto');
        assertThrows(fn () => SiteToken::segredo(), 'SITE_JWT_SECRET');
        putenv('SITE_JWT_SECRET=' . SC_SEGREDO);
    });
});

test('sessão: o corpo não escolhe a pessoa, e cada um só vê o que é seu', function () {
    sc_com_site(function () {
        $a = sc_conta('sc_um');
        $b = sc_conta('sc_dois');
        $b->aparelho = 'Celular do dois';
        $b->ok('entrar', ['login' => 'sc_dois', 'senha' => SC_SENHA]);
        $forjado = ['_site' => ['usuario_id' => sc_id('sc_um'), 'familia' => 'x'], 'usuario_id' => sc_id('sc_um')];
        assertSameValue('sc_dois', $b->ok('me', $forjado)['login']);
        $b->ok('atualizar', $forjado + ['nome' => 'Nome Novo', 'telefone' => '']);
        assertSameValue(['Pessoa de Teste', '11987654321'], array_values(array_intersect_key($a->ok('me'), ['nome' => 1, 'telefone' => 1])));

        $dados = $b->ok('exportar', $forjado);
        assertSameValue(['conta', 'sessoes', 'avisos_ligados', 'avisos', 'carteira', 'lancamentos', 'depositos', 'saques', 'apostas', 'rodadas', 'palpiteiro', 'palpites', 'curtidas', 'seguindo', 'denuncias', 'ranking', 'brindes', 'chamados', 'historico'], array_keys($dados));
        assertSameValue(['sc_dois', 'Nome Novo'], [$dados['conta']['login'], $dados['conta']['nome']]);
        $texto = json_encode($dados);
        foreach (['sc_um', 'senha_hash', 'hash'] as $proibido) {
            assertTrue(!str_contains($texto, $proibido), "exportação sem {$proibido}");
        }
        assertSameValue(['Navegador de teste', 'Celular do dois'], array_column($dados['sessoes'], 'aparelho'), 'só as sessões dela');
        assertSameValue(['cadastrou', 'confirmou_email', 'entrou', 'saiu', 'atualizou_perfil', 'exportou'], array_column($dados['historico'], 'evento'));

        // Coluna nova em usuario precisa ir para a exportação ou para esta lista.
        $fora = ['usuario_id', 'senha_hash', 'bloqueado_em', 'excluido_em', 'verificacao_referencia'];
        $colunas = fx_pdo()->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'site' AND table_name = 'usuario'")->fetchAll(PDO::FETCH_COLUMN);
        assertSameValue([], array_values(array_diff($colunas, $fora, array_keys($dados['conta']))));
        // Tabela nova ligada à pessoa também.
        $tabelas = fx_pdo()->query("SELECT table_name FROM information_schema.columns WHERE table_schema = 'site' AND column_name = 'usuario_id' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
        // `ajuste` e `auditoria_operador` são registro interno: a pessoa vê o lançamento do ajuste.
        assertSameValue(['ajuste', 'aposta_premio', 'aposta_usuario', 'auditoria', 'auditoria_operador', 'brinde', 'carteira', 'carteira_lancamento', 'chamado', 'codigo_email', 'curtida', 'denuncia', 'deposito', 'notificacao',
            'palpite', 'palpiteiro', 'push_inscricao', 'ranking_semana', 'rodada', 'saque', 'seguidor', 'token', 'usuario'], $tabelas, 'tabela nova: incluir em exportar() e excluir()');
    });
});

test('conta: pausa não encurta, barra aposta e mantém a consulta', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_pausa');
        $liberada = fn () => SiteBanco::transacao(fn (PDO $c) => SiteConta::exigirLiberada($c, sc_id('sc_pausa')));
        $liberada(); // sem verificação de CPF, por decisão do responsável
        sc_sql('sc_pausa', "verificacao = 'recusada'");
        assertThrows($liberada, 'verificação de identidade');
        sc_sql('sc_pausa', "verificacao = 'aprovada'");
        $liberada();
        sp_parametro('site_aberto', 'N');
        assertThrows($liberada, 'fechado');
        $n->recusa(422, 'fechado', 'cadastrar', sc_dados('sc_fechado'));
        $n->ok('entrar', ['login' => 'sc_pausa', 'senha' => SC_SENHA]); // quem tem conta entra para consultar e sacar
        sp_parametro('site_aberto', 'S');

        $n->recusa(422, 'períodos', 'pausar', ['periodo' => '2']);
        $n->recusa(422, 'períodos', 'pausar', ['periodo' => 7]);
        $trinta = $n->ok('pausar', ['periodo' => '30']);
        assertTrue($trinta['pausada'] && abs(strtotime($trinta['pausada_ate']) - time() - 30 * 86400) < 60);
        assertSameValue($trinta['pausada_ate'], $n->ok('pausar', ['periodo' => '1'])['pausada_ate'], 'não encurta');
        assertThrows($liberada, 'em pausa');
        $n->ok('me');
        $n->ok('exportar');

        $sempre = $n->ok('pausar', ['periodo' => 'indeterminada']);
        assertSameValue([true, null], [$sempre['pausada'], $sempre['pausada_ate']]);
        assertSameValue(true, $n->ok('pausar', ['periodo' => '7'])['pausada']);
        assertThrows($liberada, 'em pausa');
        $n->ok('sair');

        sc_sql('sc_pausa', 'pausado_ate = NULL, bloqueado_em = now()');
        assertThrows($liberada, 'não pode depositar');
    });
});

test('conta: exclusão apaga os dados pessoais, encerra a sessão e libera usuário e e-mail', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_fim');
        $id = sc_id('sc_fim');
        $n->recusa(422, 'Senha incorreta', 'excluir', ['senha' => 'errada-errada']);
        $n->ok('excluir', ['senha' => SC_SENHA]);
        $n->recusa(401, 'Entre na sua conta', 'me');
        $n->recusa(422, 'incorretos', 'entrar', ['login' => 'sc_fim', 'senha' => SC_SENHA]);
        $linha = fx_pdo()->query("SELECT * FROM site.usuario WHERE usuario_id = {$id}")->fetch();
        assertSameValue([null, null, ''], [$linha['telefone'], $linha['nascimento'], $linha['senha_hash']]);
        foreach (['sc_fim', 'Pessoa', '98765'] as $dado) {
            assertTrue(!str_contains(json_encode($linha), $dado), "sem {$dado}");
        }
        sc_conta('sc_fim');
    });
});

test('conta: reenviar o código e trocar de endereço não renovam as tentativas', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_forca');
        foreach (['sc_forca@sc.teste', 'sc_ninguem@sc.teste'] as $email) {
            $troca = ['email' => $email, 'codigo' => '000000', 'senha' => 'outra-senha-boa-1'];
            for ($i = 0; $i < 20; $i++) {
                $n->recusa(422, 'ódigo', 'redefinirSenha', $troca, "10.1.0.{$i}");
            }
            $n->recusa(429, 'Muitas tentativas', 'redefinirSenha', $troca, '10.1.0.99'); // igual com e sem conta
        }
        $n->ok('cadastrar', sc_dados('sc_forca2'));
        for ($i = 0; $i < 20; $i++) {
            $n->recusa(422, 'ódigo', 'confirmarEmail', ['login' => 'sc_forca2', 'codigo' => '000000'], "10.1.1.{$i}");
        }
        $n->recusa(429, 'Muitas tentativas', 'confirmarEmail', ['login' => 'SC_forca2', 'codigo' => '000000'], '10.1.1.99');
    });
});

test('conta: cadastro não confirmado não prende o e-mail de outra pessoa', function () {
    sc_com_site(function () {
        $n = new ScNavegador();
        $n->ok('cadastrar', sc_dados('sc_intruso', ['email' => 'sc_dona@sc.teste']));
        $n->recusa(422, 'já tem conta', 'cadastrar', sc_dados('sc_dona'));
        sc_sql('sc_intruso', "criado_em = now() - interval '16 minutes'");
        $n->recusa(422, 'já existe', 'cadastrar', sc_dados('sc_intruso', ['email' => 'sc_outra@sc.teste'])); // o usuário segue preso por 24 h
        $n->ok('cadastrar', sc_dados('sc_dona'));
        assertSameValue(0, (int) fx_pdo()->query("SELECT count(*) FROM site.usuario WHERE login = 'sc_intruso'")->fetchColumn());

        sc_conta('sc_firme');
        sc_sql('sc_firme', "criado_em = now() - interval '2 days'");
        $n->recusa(422, 'já tem conta', 'cadastrar', sc_dados('sc_outro', ['email' => 'sc_firme@sc.teste'])); // confirmado nunca sai
    });
});

test('conta: excluir a conta não encerra a pausa', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_foge');
        $n->ok('pausar', ['periodo' => '7']);
        $n->ok('excluir', ['senha' => SC_SENHA]);
        $n->recusa(422, 'com este e-mail', 'cadastrar', sc_dados('sc_foge2', ['email' => 'SC_foge@sc.teste']));
        $guardado = json_encode(fx_pdo()->query('SELECT * FROM site.pausa_excluida')->fetchAll());
        assertTrue(!str_contains($guardado, 'sc_foge'), 'só o hash do e-mail');

        $hash = SiteConta::hashEmail('sc_foge@sc.teste');
        fx_pdo()->prepare("UPDATE site.pausa_excluida SET pausado_ate = now() - interval '1 second' WHERE email_hash = ?")->execute([$hash]);
        sc_conta('sc_foge'); // pausa vencida libera
        sc_sql('sc_foge', "pausado_ate = now() - interval '1 second'");
        $m = new ScNavegador();
        $m->ok('entrar', ['login' => 'sc_foge', 'senha' => SC_SENHA]);
        $m->ok('excluir', ['senha' => SC_SENHA]);
        sc_conta('sc_foge'); // sem pausa em curso, nada fica guardado
    });
    ss_negado('DELETE FROM site.pausa_excluida');
    ss_negado('UPDATE site.pausa_excluida SET pausado_ate = now()');
});

test('conta: limites por conta e por endereço, sem confiar no X-Forwarded-For', function () {
    sc_com_site(function () {
        $n = sc_conta('sc_lim');
        $errada = ['login' => 'sc_lim', 'senha' => 'errada-errada'];
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
        for ($i = 0; $i < 5; $i++) {
            $_SERVER['HTTP_X_FORWARDED_FOR'] = "1.2.3.{$i}";
            $n->recusa(422, 'incorretos', 'entrar', $errada);
        }
        $n->recusa(429, 'Muitas tentativas', 'entrar', ['senha' => SC_SENHA] + $errada);
        $n->ok('entrar', ['login' => 'sc_lim', 'senha' => SC_SENHA], '10.0.0.2');

        // Janela vencida recomeça a contagem; entrada certa zera a da conta.
        fx_pdo()->exec("UPDATE site.tentativa SET expira_em = now() - interval '1 second'");
        for ($i = 0; $i < 8; $i++) { // passa das 30 da conta
            for ($j = 0; $j < 4; $j++) {
                $n->recusa(422, 'incorretos', 'entrar', $errada);
            }
            $n->ok('entrar', ['login' => 'sc_lim', 'senha' => SC_SENHA]);
        }
        // Ataque espalhado: 30 endereços diferentes esgotam a conta.
        for ($i = 0; $i < 30; $i++) {
            $n->recusa(422, 'incorretos', 'entrar', $errada, "10.0.1.{$i}");
        }
        $n->recusa(429, 'Muitas tentativas', 'entrar', ['senha' => SC_SENHA] + $errada, '10.0.1.99');
        for ($i = 0; $i < 10; $i++) {
            $n->chamar('cadastrar', ['nome' => 'x'], '10.0.0.9');
        }
        $n->recusa(429, 'Muitas tentativas', 'cadastrar', sc_dados('sc_onze'), '10.0.0.9');

        // A faxina, sorteada em 1% das chamadas, apaga só o que venceu há mais de um dia.
        fx_pdo()->exec("INSERT INTO site.tentativa VALUES (repeat('a', 64), 1, now() - interval '2 days')");
        for ($i = 0; $i < 3000 && fx_pdo()->query("SELECT 1 FROM site.tentativa WHERE chave = repeat('a', 64)")->fetchColumn(); $i++) {
            SiteLimite::consumir('faxina', 'x', 9999, 60);
        }
        assertTrue($i < 3000, 'tentativa vencida apagada');
    });
});

test('conta: falha no e-mail não derruba o cadastro e fica registrada sem o endereço', function () {
    sc_com_site(function () {
        $log = tempnam(sys_get_temp_dir(), 'site');
        $antes = ini_set('error_log', $log);
        try {
            SiteEmail::$enviador = null; // SMTP sem configuração
            putenv('SITE_SMTP_HOST');
            (new ScNavegador())->ok('cadastrar', sc_dados('sc_mail'));
            putenv('SITE_SMTP_HOST=127.0.0.1');
            putenv('SITE_SMTP_PORT=1');
            putenv('SITE_EMAIL_REMETENTE=site@sc.teste');
            SiteEmail::enviarCodigo(sc_id('sc_mail'), 'sc_mail@sc.teste', SiteCodigo::SENHA, '123456');
            SiteEmail::enviarPendentes();
            SiteEmail::$enviador = fn () => throw new RuntimeException('550 <SC_MAIL@sc.teste>: recusado (corpo: 123456)');
            SiteEmail::enviarCodigo(sc_id('sc_mail'), 'sc_mail@sc.teste', SiteCodigo::SENHA, '123456');
            SiteEmail::enviarPendentes();
            try {
                fx_pdo()->exec("INSERT INTO site.usuario (login, email, nome, nascimento, senha_hash, aceite_em) SELECT login, email, nome, nascimento, senha_hash, now() FROM site.usuario");
            } catch (PDOException $e) {
                error_log(SiteAuditoria::resumir($e));
            }
        } finally {
            foreach (['SITE_SMTP_HOST', 'SITE_SMTP_PORT', 'SITE_EMAIL_REMETENTE'] as $v) {
                putenv($v);
            }
            ini_set('error_log', (string) $antes);
        }
        $texto = (string) file_get_contents($log);
        unlink($log);
        assertContainsText('SITE_SMTP_HOST', $texto);
        assertContainsText('550 <e-mail>', $texto);
        assertContainsText('SQLSTATE 23505', $texto);
        assertTrue(stripos($texto, 'sc_mail') === false && !str_contains($texto, '123456'), 'log sem e-mail nem código');
        assertSameValue(3, (int) fx_pdo()->query("SELECT count(*) FROM site.auditoria WHERE evento = 'email_falhou'")->fetchColumn());
    });
});

test('site: o papel não aprova identidade, não desbloqueia conta nem altera a auditoria', function () {
    ss_negado("UPDATE site.usuario SET verificacao = 'aprovada'");
    ss_negado('UPDATE site.usuario SET bloqueado_em = NULL');
    ss_negado('DELETE FROM site.usuario');
    ss_negado('SELECT verificacao_referencia FROM site.usuario');
    ss_negado('DELETE FROM site.auditoria');
    ss_negado("UPDATE site.auditoria SET evento = 'x'");
});

test('site.php: cookie, renovação simultânea e portas separadas, por HTTP', function () {
    sc_com_site(function (string $senha) {
        $n = sc_conta('sc_http');
        $env = ['SITE_DATABASE_USER' => SP_LOGIN, 'SITE_DATABASE_PASS' => $senha, 'SITE_JWT_SECRET' => SC_SEGREDO, 'PHP_CLI_SERVER_WORKERS' => '4'];
        seg_com_servidor($env, function ($pedir, $porta) use ($n) {
            $corpo = fn (string $metodo, array $dados = []) => ['class' => 'SiteContaRestService', 'method' => $metodo] + $dados;
            $r = $pedir('site.php', $corpo('entrar', ['login' => 'sc_http', 'senha' => SC_SENHA]), ["Origin: https://127.0.0.1:{$porta}"]);
            assertSameValue(401, $pedir('site.php', $corpo('entrar', ['login' => 'sc_http', 'senha' => SC_SENHA]), ["Origin: http://127.0.0.1:{$porta}"])['http'], 'em produção, só https');
            assertSameValue(200, $r['http'], $r['corpo']);
            assertTrue(preg_match('/Set-Cookie: site_refresh=([0-9a-f]{64});(.*)/i', $r['headers'], $m) === 1, $r['headers']);
            foreach (['path=/', 'secure', 'HttpOnly', 'SameSite=Strict'] as $atributo) {
                assertTrue(stripos($m[2], $atributo) !== false, $atributo);
            }
            assertTrue(!str_contains($r['corpo'], $m[1]), 'refresh fora do corpo');
            $acesso = json_decode($r['corpo'], true)['data']['acesso'];
            assertSameValue(200, $pedir('site.php', $corpo('me'), ["Authorization: Bearer {$acesso}"])['http']);
            assertSameValue(401, $pedir('site.php', $corpo('me'))['http']);

            // Portas separadas: o token de um lado não vale no outro.
            assertSameValue(401, $pedir('rest.php', ['class' => 'VendedorRestService', 'method' => 'me'], ["Authorization: Bearer {$acesso}"])['http']);
            assertSameValue(401, $pedir('site.php', $corpo('me'), ['Authorization: Bearer ' . seg_access((string) getenv('APP_SEED'))])['http']);

            // Renovações simultâneas com o mesmo refresh: todas passam, e só um refresh fica vivo.
            $cookie = ["Cookie: site_refresh={$m[1]}"];
            $respostas = sc_simultaneas($porta, array_fill(0, 4, ['renovar', [], $cookie]));
            assertSameValue([200, 200, 200, 200], array_column($respostas, 0));
            $id = sc_id('sc_http');
            assertSameValue(1, (int) fx_pdo()->query("SELECT count(*) FROM site.token WHERE usuario_id = {$id} AND familia = (SELECT familia FROM site.token WHERE hash = encode(sha256('{$m[1]}'), 'hex')) AND trocado_em IS NULL AND revogado_em IS NULL")->fetchColumn());
            $vivo = fx_pdo()->query("SELECT hash FROM site.token WHERE usuario_id = {$id} AND trocado_em IS NULL AND revogado_em IS NULL")->fetchAll(PDO::FETCH_COLUMN);
            $entregues = array_map(fn ($r) => preg_match('/site_refresh=([0-9a-f]{64})/', $r[1], $v) === 1 ? hash('sha256', $v[1]) : '', $respostas);
            assertSameValue(1, count(array_intersect($entregues, $vivo)), 'o refresh vivo foi entregue');

            // Depois da tolerância, o repetido derruba a sessão inteira.
            sc_passar_tolerancia('sc_http');
            assertTrue(preg_match('/"acesso":"([^"]+)"/', $respostas[0][1], $t) === 1);
            assertSameValue(401, sc_simultaneas($porta, [['renovar', [], $cookie]])[0][0], 'refresh repetido');
            assertSameValue(401, sc_simultaneas($porta, [['me', [], ["Authorization: Bearer {$t[1]}"]]])[0][0], 'acesso da mesma sessão');
        });
    });
});

test('site.php: a resposta não espera o SMTP, e sem segredo a recuperação falha igual com e sem conta', function () {
    sc_com_site(function (string $senha) {
        sc_conta('sc_smtp');
        $mudo = stream_socket_server('tcp://127.0.0.1:0'); // aceita a conexão e nunca responde
        [, $portaSmtp] = explode(':', stream_socket_get_name($mudo, false));
        $env = ['SITE_DATABASE_USER' => SP_LOGIN, 'SITE_DATABASE_PASS' => $senha, 'PHP_CLI_SERVER_WORKERS' => '4',
            'SITE_SMTP_HOST' => '127.0.0.1', 'SITE_SMTP_PORT' => $portaSmtp, 'SITE_EMAIL_REMETENTE' => 'site@sc.teste'];
        $recuperar = fn (string $email) => ['class' => 'SiteContaRestService', 'method' => 'recuperarSenha', 'email' => $email];
        seg_com_servidor(['SITE_JWT_SECRET' => SC_SEGREDO] + $env, function ($pedir) use ($recuperar, $mudo) {
            $inicio = hrtime(true);
            assertSameValue(200, $pedir('site.php', $recuperar('sc_smtp@sc.teste'))['http']);
            assertTrue((hrtime(true) - $inicio) / 1e9 < 2, 'resposta antes do envio');
            assertTrue(@stream_socket_accept($mudo, 5) !== false, 'o envio foi tentado');
        });
        seg_com_servidor(['SITE_JWT_SECRET' => ''] + $env, function ($pedir) use ($recuperar) {
            assertSameValue([500, 500], [$pedir('site.php', $recuperar('sc_smtp@sc.teste'))['http'], $pedir('site.php', $recuperar('ninguem@sc.teste'))['http']]);
            $redefinir = fn (string $email) => ['method' => 'redefinirSenha', 'codigo' => '000000', 'senha' => SC_SENHA] + $recuperar($email);
            assertSameValue([500, 500], [$pedir('site.php', $redefinir('sc_smtp@sc.teste'))['http'], $pedir('site.php', $redefinir('ninguem@sc.teste'))['http']]);
        });
    });
});

test('sessão: encerrar, trocar a senha ou excluir vence a chamada que estava no meio', function () {
    sc_com_site(function (string $senha) {
        $n = sc_conta('sc_meio');
        $id = sc_id('sc_meio');
        $env = ['SITE_DATABASE_USER' => SP_LOGIN, 'SITE_DATABASE_PASS' => $senha, 'SITE_JWT_SECRET' => SC_SEGREDO, 'PHP_CLI_SERVER_WORKERS' => '4'];
        seg_com_servidor($env, function ($pedir, $porta) use ($n, $id) {
            $ativas = fn () => (int) fx_pdo()->query("SELECT count(*) FROM site.token WHERE usuario_id = {$id} AND trocado_em IS NULL AND revogado_em IS NULL")->fetchColumn();
            $revogar = "UPDATE site.token SET revogado_em = now() WHERE usuario_id = {$id}";
            $entrar = ['entrar', ['login' => 'sc_meio', 'senha' => SC_SENHA], []];

            assertSameValue(401, sc_no_meio($porta, ['renovar', [], ["Cookie: site_refresh={$n->cookie}"]], $id, $revogar)[0], 'renovar');
            assertSameValue(0, $ativas(), 'nenhum token novo escapou');

            foreach ([['trocarSenha', ['senha' => SC_SENHA, 'nova' => 'nova-senha-1']], ['atualizar', ['nome' => 'Outro Nome']], ['pausar', ['periodo' => '7']], ['exportar', []], ['excluir', ['senha' => SC_SENHA]]] as [$metodo, $dados]) {
                $n->ok('entrar', ['login' => 'sc_meio', 'senha' => SC_SENHA]);
                assertSameValue(401, sc_no_meio($porta, [$metodo, $dados, ["Authorization: Bearer {$n->acesso}"]], $id, $revogar)[0], $metodo);
            }
            $linha = fx_pdo()->query("SELECT nome, pausado_ate, excluido_em FROM site.usuario WHERE usuario_id = {$id}")->fetch();
            assertSameValue(['Pessoa de Teste', null, null], [$linha['nome'], $linha['pausado_ate'], $linha['excluido_em']]);

            assertSameValue(422, sc_no_meio($porta, $entrar, $id, "UPDATE site.usuario SET senha_hash = 'outra' WHERE usuario_id = {$id}")[0], 'entrar com a senha antiga');
            assertSameValue(0, $ativas());
        });
    });
});
