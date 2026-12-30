<?php

declare(strict_types=1);

/** Sobe o app em produção (servidor embutido, banco `teste`) com o ambiente dado e chama $fn($pedir, $porta). */
function seg_com_servidor(array $env, callable $fn): void
{
    $porta = random_int(20000, 32000); // abaixo das portas de saída: conexão recém-fechada ao banco prenderia a porta
    $raiz = dirname(__DIR__, 2);
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$porta}", '-t', $raiz],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
        $raiz,
        $env + ['APP_ENV' => 'production', 'DATABASE_NAME' => 'teste'] + getenv()
    );
    $pedir = function (string $caminho, array $corpo = [], array $headers = []) use ($porta): array {
        $ch = curl_init("http://127.0.0.1:{$porta}/{$caminho}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($corpo), CURLOPT_HTTPHEADER => $headers,
        ]);
        $r = (string) curl_exec($ch);
        $tam = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['http' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($r, 0, $tam), 'corpo' => substr($r, $tam)];
    };
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $porta); $i++) usleep(100000);
        $fn($pedir, $porta);
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }
}

const SEG_INFO = ['class' => 'AppVersaoRestService', 'method' => 'info'];

function seg_access(string $seed, int $usuarioId = 1): string
{
    return \Firebase\JWT\JWT::encode([
        'exp' => time() + 60, 'type' => 'access', 'userid' => $usuarioId, 'user' => 'teste',
    ], APPLICATION_NAME . $seed, 'HS256');
}

test('REST produção: CORS só responde à origem listada', function () {
    seg_com_servidor(['CORS_ALLOWED_ORIGINS' => 'https://painel.example'], function ($pedir) {
        $ok = $pedir('rest.php', SEG_INFO, ['Origin: https://painel.example']);
        assertSameValue(200, $ok['http'], $ok['corpo']);
        assertContainsText('Access-Control-Allow-Origin: https://painel.example', $ok['headers']);
        $fora = $pedir('rest.php', SEG_INFO, ['Origin: https://outro.example']);
        assertTrue(stripos($fora['headers'], 'Access-Control-Allow-Origin') === false, 'origem desconhecida não recebe CORS');
    });
});

test('REST produção: exceção técnica não vaza detalhe', function () {
    seg_com_servidor(['DATABASE_HOST' => 'host-que-nao-existe.invalid'], function ($pedir) {
        $r = $pedir('rest.php', SEG_INFO);
        assertSameValue(500, $r['http']);
        assertSameValue(['status' => 'error', 'data' => 'Erro interno'], json_decode($r['corpo'], true));
    });
});

test('produção sem segredo responde 500 sem detalhe no REST e no painel', function () {
    seg_com_servidor(['APP_SEED' => ''], function ($pedir) {
        foreach (['rest.php', 'index.php', 'engine.php'] as $entrada) {
            $r = $pedir($entrada, SEG_INFO);
            assertSameValue(500, $r['http'], $entrada);
            assertSameValue('', trim($r['corpo']), $entrada);
        }
    });
});

test('REST: rotação do seed rejeita token anterior; VendasJb e CRUD do template seguem 404', function () {
    seg_com_servidor(['APP_SEED' => 'seed-novo'], function ($pedir) {
        $velho = $pedir('rest.php', ['class' => 'X', 'method' => 'y'], ['Authorization: Bearer ' . seg_access('seed-velho')]);
        assertSameValue(401, $velho['http'], $velho['corpo']);
        $novo = ['Authorization: Bearer ' . seg_access('seed-novo')];
        foreach (['relVendasJb', 'getNsu', 'pegarDetalhesVendas'] as $metodo) {
            $r = $pedir('rest.php', ['class' => 'VendasJbRestService', 'method' => $metodo], $novo);
            assertSameValue(404, $r['http'], $metodo);
        }
        assertSameValue(404, $pedir('rest.php', ['class' => 'SystemUserRestService', 'method' => 'loadAll'], $novo)['http']);
    });
});

test('REST: rotação da REST_KEY aceita a nova e rejeita a anterior', function () {
    seg_com_servidor(['REST_KEY' => 'chave-nova'], function ($pedir) {
        $corpo = ['class' => 'X', 'method' => 'y'];
        // 404 = passou pela autorização e parou na allowlist.
        assertSameValue(404, $pedir('rest.php', $corpo, ['Authorization: Basic chave-nova'])['http']);
        assertSameValue(401, $pedir('rest.php', $corpo, ['Authorization: Basic chave-velha'])['http']);
    });
});

test('REST: login, validateToken, refreshToken e logout em sequência por HTTP', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        $uid = $f['usuarios'][0];
        $senha = bin2hex(random_bytes(8));
        $pdo->prepare('UPDATE system_users SET password = ? WHERE id = ?')->execute([password_hash($senha, PASSWORD_DEFAULT), $uid]);
        $pdo->prepare("UPDATE cad_terminal SET multi_usuario = 'S' WHERE terminal_id = ?")->execute([$f['terminais'][0]]);
        $ler = fn (string $sql, int $id) => $pdo->query($sql . $id)->fetchColumn();
        $login = $ler('SELECT login FROM system_users WHERE id = ', $uid);
        $serial = $ler('SELECT serial FROM cad_terminal WHERE terminal_id = ', $f['terminais'][0]);
        try {
            seg_com_servidor([], function ($pedir) use ($login, $senha, $serial) {
                // IP próprio: a senha errada não soma no limite por IP das outras execuções.
                $ip = 'X-Forwarded-For: teste-' . bin2hex(random_bytes(6));
                $auth = function (string $metodo, array $dados = [], ?string $token = null) use ($pedir, $ip): array {
                    $r = $pedir(
                        'rest.php',
                        ['class' => 'ApplicationAuthenticationRestService', 'method' => $metodo] + $dados,
                        array_merge([$ip], $token ? ['Authorization: Bearer ' . $token] : [])
                    );
                    return ['http' => $r['http'], 'corpo' => $r['corpo'], 'data' => json_decode($r['corpo'], true)['data'] ?? null];
                };
                $errado = $auth('login', ['data' => ['login' => $login, 'password' => 'errada', 'serial' => $serial]]);
                assertSameValue(200, $errado['http'], $errado['corpo']);
                assertSameValue(false, $errado['data']['success'] ?? null, $errado['corpo']);
                assertTrue(!isset($errado['data']['token']), 'senha errada não recebe token');

                $entrou = $auth('login', ['data' => ['login' => $login, 'password' => $senha, 'serial' => $serial]]);
                assertTrue(!empty($entrou['data']['token']), $entrou['corpo']);
                $access = $entrou['data']['token'];
                assertSameValue(200, $auth('validateToken', ['token' => $access], $access)['http']);

                $novo = $auth('refreshToken', ['refresh_token' => $entrou['data']['refresh_token']]);
                assertTrue(!empty($novo['data']['token']), $novo['corpo']);
                $access = $novo['data']['token'];

                $outro = $auth('login', ['data' => ['login' => $login, 'password' => $senha, 'serial' => $serial]])['data']['token'];
                assertSameValue(200, $auth('logout', [], $outro)['http']);
                assertSameValue(401, $auth('validateToken', ['token' => $outro], $outro)['http'], 'logout só com o Bearer revoga');

                $saiu = $auth('logout', ['token' => $access, 'refresh_token' => $novo['data']['refresh_token']], $access);
                assertSameValue(200, $saiu['http'], $saiu['corpo']);
                assertSameValue(401, $auth('validateToken', ['token' => $access], $access)['http'], 'token não vale depois do logout');
            });
        } finally {
            $pdo->exec("DELETE FROM mob_auth_token WHERE user_id = {$uid}");
        }
    });
});

test('painel: visitante não abre nem executa SystemRegistrationForm', function () {
    $pdo = fx_pdo();
    $login = 'teste_anonimo_' . bin2hex(random_bytes(4));
    seg_com_servidor([], function ($pedir) use ($login) {
        $tela = $pedir('index.php?class=SystemRegistrationForm&method=onLoad');
        assertTrue(strpos($tela['corpo'], 'form_registration') === false, 'tela de cadastro não abre');
        $acao = $pedir('engine.php?' . http_build_query([
            'class' => 'SystemRegistrationForm', 'method' => 'onSave', 'static' => '1', 'login' => $login, 'name' => 'Teste',
            'email' => $login . '@example.com', 'password' => 'Teste@12345', 'repassword' => 'Teste@12345',
        ]));
        assertTrue(preg_match('/Permiss|Permission/', $acao['corpo']) === 1, 'ação direta recusada: ' . substr($acao['corpo'], 0, 200));
    });
    $st = $pdo->prepare('SELECT count(*) FROM system_users WHERE login = ?');
    $st->execute([$login]);
    assertSameValue(0, (int) $st->fetchColumn());
});

test('painel: cookie de sessão não vai para a URL carregada pelo index.php', function () {
    seg_com_servidor([], function ($pedir) {
        $r = $pedir('index.php?class=LoginForm&origem=menu', [], ['Cookie: ' . session_name() . '=sessaodeteste']);
        assertSameValue(200, $r['http']);
        assertContainsText('origem=menu', $r['corpo'], 'os parâmetros da URL continuam repassados');
        assertTrue(!str_contains($r['corpo'], 'PHPSESSID') && !str_contains($r['corpo'], 'sessaodeteste'), 'cookie na URL');
    });
});

test('init.php: $_REQUEST tem só GET e POST, e o POST prevalece', function () {
    $codigo = '$_GET = ["a" => "get", "b" => "get"]; $_POST = ["a" => "post"]; $_REQUEST = ["PHPSESSID_x" => "cookie"];'
        . 'require "init.php"; echo json_encode($_REQUEST);';
    $proc = proc_open([PHP_BINARY, '-r', $codigo], [1 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
    $saida = stream_get_contents($pipes[1]);
    proc_close($proc);
    assertSameValue(['a' => 'post', 'b' => 'get'], json_decode((string) $saida, true), (string) $saida);
});
