<?php

declare(strict_types=1);

/** Avisos do site: inscrição por aparelho, envio e lista. Usa sc_com_site(), sc_conta() e ScNavegador de site-conta.test.php. */

use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;

/** Serviço de push de mentira: guarda os pedidos e responde o que o teste mandar. */
class SnServidor implements Psr\Http\Client\ClientInterface
{
    /** @var list<Psr\Http\Message\RequestInterface> */
    public array $pedidos = [];
    /** @var array<string, int> situação por endereço; o padrão é 201 */
    public array $situacao = [];
    /** O que acontece enquanto o primeiro envio espera a rede. */
    public ?Closure $durante = null;

    public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface
    {
        $this->pedidos[] = $request;
        [$durante, $this->durante] = [$this->durante, null];
        $durante && $durante();
        return new Response($this->situacao[(string) $request->getUri()] ?? 201);
    }
}

function sn_com_push(callable $fn): void
{
    sc_com_site(function () use ($fn) {
        $chaves = VAPID::createVapidKeys();
        putenv("SITE_VAPID_PUBLICA={$chaves['publicKey']}");
        putenv("SITE_VAPID_PRIVADA={$chaves['privateKey']}");
        putenv('SITE_VAPID_CONTATO=mailto:site@sc.teste');
        EnvioPush::$cliente = $servidor = new SnServidor();
        try {
            $fn($servidor, $chaves['publicKey']);
        } finally {
            EnvioPush::$cliente = null;
            foreach (['PUBLICA', 'PRIVADA', 'CONTATO'] as $nome) {
                putenv("SITE_VAPID_{$nome}");
            }
        }
    });
}

function sn_dados(string $aparelho, array $tipos = ['seguranca'], array $troca = []): array
{
    return [
        'class' => 'SiteNotificacaoRestService',
        'tipos' => $tipos,
        'inscricao' => $troca + [
            'endpoint' => sn_endereco($aparelho),
            'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')],
        ],
    ];
}

function sn_endereco(string $aparelho): string
{
    return "https://fcm.googleapis.com/fcm/send/{$aparelho}";
}

const SN = ['class' => 'SiteNotificacaoRestService'];

function sn_enviar(string $login, string $tipo = 'seguranca'): int
{
    return EnvioPush::enviar(sc_id($login), $tipo, 'Título', 'Texto do aviso', '/conta');
}

test('avisos: nascem desligados; ligar, trocar e desligar valem só para o aparelho', function () {
    sn_com_push(function (SnServidor $servidor, string $chave) {
        $n = sc_conta('sn_ana');
        assertSameValue(['chave' => $chave, 'tipos' => []], $n->ok('preferencias', SN));
        assertSameValue(0, sn_enviar('sn_ana'), 'sem inscrição, nada sai');

        assertSameValue(['seguranca'], $n->ok('inscrever', sn_dados('a'))['tipos']);
        assertSameValue(1, sn_enviar('sn_ana'));
        assertSameValue(0, sn_enviar('sn_ana', 'resultado'), 'tipo desligado');
        $pedido = $servidor->pedidos[0];
        assertSameValue([sn_endereco('a'), 'aes128gcm', '86400'], [(string) $pedido->getUri(), $pedido->getHeaderLine('Content-Encoding'), $pedido->getHeaderLine('TTL')]);
        assertContainsText("k={$chave}", $pedido->getHeaderLine('Authorization'));
        assertTrue(!str_contains((string) $pedido->getBody(), 'Texto do aviso'), 'corpo cifrado');

        assertSameValue(['resultado', 'brinde'], $n->ok('inscrever', sn_dados('a2', ['brinde', 'resultado']))['tipos'], 'a lista nova substitui a anterior');
        assertSameValue([0, 1], [sn_enviar('sn_ana'), sn_enviar('sn_ana', 'brinde')]);
        assertSameValue(sn_endereco('a2'), (string) end($servidor->pedidos)->getUri());

        $outro = new ScNavegador();
        $outro->ok('entrar', ['login' => 'sn_ana', 'senha' => SC_SENHA]);
        assertSameValue([], $outro->ok('preferencias', SN)['tipos'], 'outro aparelho continua desligado');
        assertSameValue([], $n->ok('cancelar', SN)['tipos']);
        assertSameValue(0, sn_enviar('sn_ana', 'brinde'));
    });
});

test('avisos: inscrição inválida é recusada, e o servidor só chama serviços de push', function () {
    sn_com_push(function () {
        $n = sc_conta('sn_mal');
        foreach ([[], ['promocao'], ['seguranca', ['x']], 'seguranca'] as $tipos) {
            $n->recusa(422, 'tipo de aviso', 'inscrever', ['tipos' => $tipos] + sn_dados('m'));
        }
        $enderecos = [
            'http://fcm.googleapis.com/x', 'https://127.0.0.1/x', 'https://postgres:5432/x', 'https://fcm.googleapis.com:8443/x', 'https://fcm.googleapis.com.mal.teste/x',
            'https://fcm.googleapis.com@mal.teste/x', 'https://mal.teste/?fcm.googleapis.com', "https://fcm.googleapis.com\n.mal.teste/", 'file:///etc/passwd', 'https://fcm.googleapis.com/' . str_repeat('a', 1000), null, ['x'],
        ];
        foreach ($enderecos as $endereco) {
            $n->recusa(422, 'compatível', 'inscrever', sn_dados('m', troca: ['endpoint' => $endereco]));
        }
        foreach ([null, 'x', ['p256dh' => 'AAAA', 'auth' => 'AAAA'], ['p256dh' => ['x'], 'auth' => 1]] as $chaves) {
            $n->recusa(422, 'compatível', 'inscrever', sn_dados('m', troca: ['keys' => $chaves]));
        }
        foreach (['https://updates.push.services.mozilla.com/wpush/v2/x', 'https://web.push.apple.com/x', 'https://wns2-by3p.notify.windows.com/w/?token=x'] as $endereco) {
            $n->ok('inscrever', sn_dados('m', troca: ['endpoint' => $endereco]));
        }
        assertThrows(fn () => EnvioPush::enviar(sc_id('sn_mal'), 'promocao', 'a', 'b', '/'), 'desconhecido');
        assertThrows(fn () => EnvioPush::enviar(sc_id('sn_mal'), 'seguranca', 'a', 'b', '//mal.teste'), 'check constraint');

        putenv('SITE_VAPID_PRIVADA');
        assertSameValue(null, $n->ok('preferencias', SN)['chave']);
        $n->recusa(422, 'não estão disponíveis', 'inscrever', sn_dados('m'));
        assertSameValue(0, sn_enviar('sn_mal'), 'sem chave, só grava');
    });
});

test('avisos: sair, trocar a senha, vencer a sessão e bloquear a conta param o envio', function () {
    sn_com_push(function () {
        $entrar = function (string $aparelho): ScNavegador {
            $n = new ScNavegador();
            $n->ok('entrar', ['login' => 'sn_sai', 'senha' => SC_SENHA]);
            $n->ok('inscrever', sn_dados($aparelho));
            return $n;
        };
        $inscricoes = fn () => (int) fx_pdo()->query('SELECT count(*) FROM site.push_inscricao WHERE usuario_id = ' . sc_id('sn_sai'))->fetchColumn();
        sc_conta('sn_sai');
        $a = $entrar('a');
        $b = $entrar('b');
        $a->ok('renovar'); // a inscrição é da sessão, não do token
        assertSameValue(2, sn_enviar('sn_sai'));
        $a->ok('sair');
        assertSameValue([1, 1], [$inscricoes(), sn_enviar('sn_sai')]);

        $c = $entrar('c');
        $c->ok('trocarSenha', ['senha' => SC_SENHA, 'nova' => 'outra-senha-1']);
        assertSameValue([1, 1], [$inscricoes(), sn_enviar('sn_sai')], 'fica só o aparelho que trocou a senha');
        $c->ok('trocarSenha', ['senha' => 'outra-senha-1', 'nova' => SC_SENHA]);
        $c->ok('sairDeTodos');
        assertSameValue(0, $inscricoes());

        $d = $entrar('d');
        sc_sql('sn_sai', 'bloqueado_em = now()');
        assertSameValue(0, sn_enviar('sn_sai'), 'conta bloqueada');
        sc_sql('sn_sai', 'bloqueado_em = NULL');
        assertSameValue(1, sn_enviar('sn_sai'));
        fx_pdo()->exec("UPDATE site.token SET expira_em = now() - interval '1 second' WHERE usuario_id = " . sc_id('sn_sai'));
        assertSameValue([0, 0], [sn_enviar('sn_sai'), $inscricoes()], 'sessão vencida');
    });
});

test('avisos: quem sai enquanto o aviso é enviado a outro aparelho não recebe', function () {
    sn_com_push(function (SnServidor $servidor) {
        sc_conta('sn_meio');
        [$a, $b] = [new ScNavegador(), new ScNavegador()];
        foreach (['a' => $a, 'b' => $b] as $aparelho => $n) {
            $n->ok('entrar', ['login' => 'sn_meio', 'senha' => SC_SENHA]);
            $n->ok('inscrever', sn_dados($aparelho));
        }
        $servidor->durante = fn () => (string) end($servidor->pedidos)->getUri() === sn_endereco('a') ? $b->ok('sair') : $a->ok('sair');
        assertSameValue([1, 1], [sn_enviar('sn_meio'), count($servidor->pedidos)]);
    });
});

test('avisos: conta bloqueada ou sessão vencida durante o envio também não recebe', function () {
    sn_com_push(function (SnServidor $servidor) {
        sc_conta('sn_durante');
        foreach (['a', 'b'] as $aparelho) {
            $n = new ScNavegador();
            $n->ok('entrar', ['login' => 'sn_durante', 'senha' => SC_SENHA]);
            $n->ok('inscrever', sn_dados($aparelho));
        }
        $servidor->durante = fn () => sc_sql('sn_durante', 'bloqueado_em = now()');
        assertSameValue(1, sn_enviar('sn_durante'), 'bloqueada');
        sc_sql('sn_durante', 'bloqueado_em = NULL');
        $servidor->durante = fn () => fx_pdo()->exec("UPDATE site.token SET expira_em = now() - interval '1 second' WHERE usuario_id = " . sc_id('sn_durante'));
        assertSameValue(1, sn_enviar('sn_durante'), 'vencida');
    });
});

test('avisos: conta excluída durante o envio não fica com aviso guardado', function () {
    sc_com_site(function (string $senha) {
        sc_conta('sn_excluida');
        $id = sc_id('sn_excluida');
        $c = fx_pdo();
        $c->beginTransaction();
        $c->exec("UPDATE site.usuario SET login = '-{$id}', excluido_em = now() WHERE usuario_id = {$id}");
        $c->exec("DELETE FROM site.notificacao WHERE usuario_id = {$id}");
        $proc = proc_open(
            [PHP_BINARY, 'scripts/enviar-push-teste.php', 'sn_excluida'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['DATABASE_NAME' => 'teste', 'SITE_DATABASE_USER' => SP_LOGIN, 'SITE_DATABASE_PASS' => $senha] + getenv()
        );
        try {
            $parado = false;
            for ($i = 0; $i < 100 && !$parado; $i++) {
                usleep(50000);
                $parado = (bool) $c->query('SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))')->fetchColumn();
            }
        } finally {
            $c->commit();
            proc_close($proc);
        }
        assertTrue($parado, 'o envio espera a exclusão');
        assertSameValue(0, (int) $c->query("SELECT count(*) FROM site.notificacao WHERE usuario_id = {$id}")->fetchColumn());
    });
});

test('avisos: inscrição vencida some, falha passageira fica, e chave estragada não atrapalha as outras', function () {
    sn_com_push(function (SnServidor $servidor) {
        sc_conta('sn_410');
        foreach (['vencida', 'fora', 'estragada', 'boa'] as $aparelho) {
            $n = new ScNavegador();
            $n->ok('entrar', ['login' => 'sn_410', 'senha' => SC_SENHA]);
            $n->ok('inscrever', sn_dados($aparelho));
        }
        // 65 bytes que não são um ponto da curva.
        fx_pdo()->prepare('UPDATE site.push_inscricao SET p256dh = ? WHERE endpoint = ?')->execute([rtrim(strtr(base64_encode("\x04" . str_repeat("\xff", 64)), '+/', '-_'), '='), sn_endereco('estragada')]);
        $servidor->situacao = [sn_endereco('vencida') => 410, sn_endereco('fora') => 503];
        $log = tempnam(sys_get_temp_dir(), 'push');
        $antes = ini_set('error_log', $log);
        try {
            assertSameValue(1, sn_enviar('sn_410'));
            $texto = (string) file_get_contents($log);
            assertContainsText('fcm.googleapis.com respondeu 503', $texto);
            assertTrue(!str_contains($texto, '/fcm/send/'), 'endereço fora do log');
        } finally {
            ini_set('error_log', (string) $antes);
            unlink($log);
        }
        $ficaram = fx_pdo()->query('SELECT endpoint FROM site.push_inscricao WHERE usuario_id = ' . sc_id('sn_410') . ' ORDER BY inscricao_id')->fetchAll(PDO::FETCH_COLUMN);
        assertSameValue([sn_endereco('fora'), sn_endereco('estragada'), sn_endereco('boa')], $ficaram);
    });
});

test('avisos: cada pessoa só vê e marca os seus; o navegador passa para quem entrou por último', function () {
    sn_com_push(function (SnServidor $servidor) {
        $a = sc_conta('sn_um');
        $b = sc_conta('sn_dois');
        $a->ok('inscrever', sn_dados('mesmo'));
        $b->ok('inscrever', sn_dados('mesmo'));
        assertSameValue([0, 1], [sn_enviar('sn_um'), sn_enviar('sn_dois')]);
        assertSameValue([], $a->ok('preferencias', SN)['tipos']);

        [$aviso] = $a->ok('lista', SN);
        assertSameValue(['id', 'tipo', 'titulo', 'texto', 'destino', 'lida', 'criada_em'], array_keys($aviso));
        assertSameValue(['seguranca', 'Título', '/conta', false], [$aviso['tipo'], $aviso['titulo'], $aviso['destino'], $aviso['lida']]);
        assertTrue(abs(time() - strtotime($aviso['criada_em'])) < 60, 'hora de São Paulo');
        assertSameValue(1, count($b->ok('lista', SN)));

        foreach ([$aviso['id'], 0, null, 'x', (string) $aviso['id']] as $id) {
            $b->recusa(422, 'não encontrado', 'marcarLida', SN + ['id' => $id]);
        }
        assertSameValue(false, $a->ok('lista', SN)[0]['lida']);
        $a->ok('marcarLida', SN + ['id' => $aviso['id']]);
        $a->ok('marcarLida', SN + ['id' => $aviso['id']]);
        assertSameValue(true, $a->ok('lista', SN)[0]['lida']);
        assertSameValue(['tipo', 'titulo', 'texto', 'criado_em', 'lida_em'], array_keys($a->ok('exportar')['avisos'][0]));

        $id = sc_id('sn_dois');
        $b->ok('excluir', ['senha' => SC_SENHA]);
        assertSameValue([0, 0], array_map(fn ($t) => (int) fx_pdo()->query("SELECT count(*) FROM site.{$t} WHERE usuario_id = {$id}")->fetchColumn(), ['notificacao', 'push_inscricao']));
        assertSameValue(0, EnvioPush::enviar($id, 'seguranca', 'a', 'b', '/'), 'conta excluída');
        assertSameValue(0, (int) fx_pdo()->query("SELECT count(*) FROM site.notificacao WHERE usuario_id = {$id}")->fetchColumn());
        (new ScNavegador())->recusa(401, 'Entre na sua conta', 'lista', SN);
    });
});
