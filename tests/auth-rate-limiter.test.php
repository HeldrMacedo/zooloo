<?php

declare(strict_types=1);

/*
 * Testes diretos do AuthRateLimiter.
 * Não depende de Adianti — usa apenas filesystem em tmp/ratelimit.
 */

namespace Adianti\Core {
    if (!class_exists(__NAMESPACE__ . '\\AdiantiApplicationConfig')) {
        class AdiantiApplicationConfig
        {
            public static array $config = [
                'rate_limit' => [
                    'login_max'     => 3,
                    'login_window'  => 60,
                    'login_lockout' => 120,
                    'ip_max'        => 5,
                    'ip_window'     => 60,
                ],
            ];
            public static function get(): array { return self::$config; }
        }
    }
}

namespace {
    require_once __DIR__ . '/../app/lib/util/BusinessException.php';
    require_once __DIR__ . '/../app/service/auth/AuthRateLimiter.php';

    /** Arquivo do contador na pasta que o serviço escolheu (a do projeto ou a reserva). */
    function rl_arquivo(string $chave): string {
        return (new ReflectionMethod('AuthRateLimiter', 'bucketPath'))->invoke(null, $chave);
    }

    function rl_clear(): void {
        $dir = dirname(rl_arquivo('x'));
        if (is_dir($dir)) foreach (glob($dir . '/*.json') as $f) @unlink($f);
    }

    test('rate-limiter: permite até login_max-1 falhas, bloqueia na login_max+1', function () {
        rl_clear();
        for ($i = 0; $i < 3; $i++) {
            $c = AuthRateLimiter::check('user', '1.1.1.1');
            assertSameValue(true, $c['allowed'], "Esperava allowed na tentativa $i");
            AuthRateLimiter::registerFailure('user', '1.1.1.1');
        }
        $c = AuthRateLimiter::check('user', '1.1.1.1');
        assertSameValue(false, $c['allowed']);
        assertTrue($c['retry_after'] > 0);
    });

    test('rate-limiter: registerSuccess remove lockout do login', function () {
        rl_clear();
        for ($i = 0; $i < 4; $i++) {
            AuthRateLimiter::registerFailure('alice', '2.2.2.2');
        }
        assertSameValue(false, AuthRateLimiter::check('alice', '2.2.2.2')['allowed']);
        AuthRateLimiter::registerSuccess('alice', '2.2.2.2');
        assertSameValue(true, AuthRateLimiter::check('alice', '2.2.2.2')['allowed']);
    });

    test('rate-limiter: limite por IP é independente do login', function () {
        rl_clear();
        for ($i = 0; $i < 5; $i++) {
            AuthRateLimiter::registerFailure("user$i", '3.3.3.3');
        }
        // 5 falhas no mesmo IP excede ip_max=5
        $c = AuthRateLimiter::check('user6', '3.3.3.3');
        assertSameValue(false, $c['allowed']);
        // outro IP segue liberado
        $c2 = AuthRateLimiter::check('user6', '4.4.4.4');
        assertSameValue(true, $c2['allowed']);
    });

    test('rate-limiter: chaves perigosas são sanitizadas (sem path traversal)', function () {
        rl_clear();
        AuthRateLimiter::registerFailure('../../../etc/passwd', '0.0.0.0');
        $dir = dirname(rl_arquivo('x'));
        $files = glob($dir . '/*.json') ?: [];
        assertTrue(count($files) >= 1);
        // nenhum arquivo fora do diretório
        foreach ($files as $f) {
            $real = realpath($f);
            assertTrue(strpos($real, realpath($dir)) === 0, 'arquivo escapou do diretório');
        }
    });

    test('rate-limiter: sem gravação na pasta do projeto usa a reserva', function () {
        $reserva = sys_get_temp_dir() . '/rl-teste-' . bin2hex(random_bytes(4));
        try {
            assertSameValue($reserva, AuthRateLimiter::escolherPasta(['/proc/sem-escrita', $reserva]));
            assertTrue(is_dir($reserva), 'a reserva é criada');
        } finally {
            @rmdir($reserva);
        }
    });

    test('rate-limiter: sem onde gravar o login para, em vez de ficar sem limite', function () {
        $log = tempnam(sys_get_temp_dir(), 'rl-log');
        $antes = ini_set('error_log', $log);
        try {
            assertThrows(fn () => AuthRateLimiter::escolherPasta(['/proc/sem-escrita']), 'Login indisponível');
            assertContainsText('AuthRateLimiter', (string) file_get_contents($log));

            // Contador que não abre para escrita (aqui, uma pasta no lugar do arquivo).
            $contador = rl_arquivo('login_preso');
            mkdir($contador);
            try {
                assertThrows(fn () => AuthRateLimiter::check('preso', '5.5.5.5'), 'Login indisponível');
                assertThrows(fn () => AuthRateLimiter::registerFailure('preso', '5.5.5.5'), 'Login indisponível');
            } finally {
                rmdir($contador);
            }
        } finally {
            http_response_code(200);
            ini_set('error_log', (string) $antes);
            @unlink($log);
        }
    });

    test('rate-limiter: contador corrompido não vira contador zerado', function () {
        $arquivo = rl_arquivo('login_quebrado');
        $antes = ini_set('error_log', '/dev/null');
        try {
            foreach (['{"count":4,"wind', '{}', '{"count":5}', '{"count":5,"window_start":1,"locked_until":null}'] as $conteudo) {
                file_put_contents($arquivo, $conteudo);
                assertThrows(fn () => AuthRateLimiter::check('quebrado', '7.7.7.7'), 'Login indisponível');
                assertThrows(fn () => AuthRateLimiter::registerFailure('quebrado', '7.7.7.7'), 'Login indisponível');
            }
        } finally {
            http_response_code(200);
            ini_set('error_log', (string) $antes);
            unlink($arquivo);
        }
    });

    test('rate-limiter: a consulta espera a gravação em andamento', function () {
        rl_clear();
        $arquivo = rl_arquivo('login_meio');
        // Outro processo segura o arquivo vazio por meio segundo e então grava o bloqueio.
        $codigo = '$f = fopen(' . var_export($arquivo, true) . ', "c+"); flock($f, LOCK_EX); echo "ok"; usleep(500000);'
            . 'fwrite($f, json_encode(["count" => 5, "window_start" => time(), "locked_until" => time() + 60]));';
        $p = proc_open([PHP_BINARY, '-r', $codigo], [1 => ['pipe', 'w']], $pipes);
        fread($pipes[1], 2);
        assertSameValue(false, AuthRateLimiter::check('meio', '8.8.8.8')['allowed']);
        proc_close($p);
        rl_clear();
    });

    test('rate-limiter: falhas simultâneas contam todas', function () {
        rl_clear();
        $codigo = 'require ' . var_export(realpath(__DIR__ . '/../app/service/auth/AuthRateLimiter.php'), true) . ';'
            . 'for ($i = 0; $i < 100; $i++) AuthRateLimiter::registerFailure("junto", "6.6.6.6");';
        $processos = [];
        for ($i = 0; $i < 6; $i++) {
            $processos[] = proc_open([PHP_BINARY, '-r', $codigo], [], $pipes);
        }
        foreach ($processos as $p) assertSameValue(0, proc_close($p));
        foreach (['login_junto', 'ip_6.6.6.6'] as $chave) {
            $arquivo = rl_arquivo($chave);
            assertSameValue(600, json_decode((string) file_get_contents($arquivo), true)['count'], $chave);
        }
        rl_clear();
    });
}
