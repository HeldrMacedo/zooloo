<?php

/**
 * Rate-limiter file-based (sem dependência externa, sem schema).
 * Bucket: { count, window_start_unix }.
 *
 * Limites padrão:
 *   - por login : 5 tentativas / 5 min (lockout 15 min)
 *   - por IP    : 20 tentativas / 5 min
 *
 * Limites são lidos de application.php → 'rate_limit' (overrides opcionais).
 */
class AuthRateLimiter
{
    const DEFAULT_LOGIN_MAX     = 5;
    const DEFAULT_LOGIN_WINDOW  = 300;   // 5 min
    const DEFAULT_LOGIN_LOCKOUT = 900;   // 15 min
    const DEFAULT_IP_MAX        = 20;
    const DEFAULT_IP_WINDOW     = 300;

    private static function storageDir()
    {
        static $dir = null;
        // A reserva é por instalação: outro sistema no mesmo servidor não divide a contagem.
        return $dir ??= self::escolherPasta([
            __DIR__ . '/../../../tmp/ratelimit',
            sys_get_temp_dir() . '/zooloo-ratelimit-' . substr(hash('sha256', __DIR__), 0, 16),
        ]);
    }

    /** Primeira pasta gravável (criada se preciso). */
    public static function escolherPasta(array $pastas): string
    {
        foreach ($pastas as $pasta) {
            if (!is_dir($pasta)) {
                @mkdir($pasta, 0700, true);
            }
            if (is_dir($pasta) && is_writable($pasta)) {
                return $pasta;
            }
        }
        self::indisponivel('sem pasta gravável: ' . implode(', ', $pastas));
    }

    /** Sem onde contar as falhas não há limite de tentativas: o login para até alguém corrigir o servidor. */
    private static function indisponivel(string $motivo): never
    {
        error_log("AuthRateLimiter: {$motivo}");
        http_response_code(503);
        throw new BusinessException('Login indisponível no momento. Avise o suporte.');
    }

    private static function bucketPath($key)
    {
        $safe = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $key);
        return self::storageDir() . '/' . substr(hash('sha256', $safe), 0, 32) . '.json';
    }

    private static function readBucket($key)
    {
        $path = self::bucketPath($key);
        if (!file_exists($path)) return self::decodificar('', $path);
        $arquivo = is_writable($path) ? @fopen($path, 'r+') : false;
        if (!$arquivo || !flock($arquivo, LOCK_SH)) {
            self::indisponivel("contador sem acesso: {$path}");
        }
        $raw = stream_get_contents($arquivo);
        fclose($arquivo);
        return self::decodificar($raw, $path);
    }

    /** Vazio é contador novo: fopen('c+') cria o arquivo antes da trava. Conteúdo ilegível não vira zero: soltaria um login bloqueado. */
    private static function decodificar($raw, string $path): array
    {
        if ($raw === '') return ['count' => 0, 'window_start' => time(), 'locked_until' => 0];
        $data = json_decode((string) $raw, true);
        foreach (['count', 'window_start', 'locked_until'] as $campo) {
            if (!is_int($data[$campo] ?? null)) self::indisponivel("contador ilegível, apague o arquivo: {$path}");
        }
        return $data;
    }

    /** Soma uma falha com o arquivo travado da leitura à gravação: tentativas simultâneas contam todas. */
    private static function somarFalha($key, int $janela, int $maximo = 0, int $bloqueio = 0): void
    {
        $path = self::bucketPath($key);
        $arquivo = @fopen($path, 'c+');
        if (!$arquivo || !flock($arquivo, LOCK_EX)) {
            self::indisponivel("contador sem acesso: {$path}");
        }
        $now = time();
        $b = self::decodificar(stream_get_contents($arquivo), $path);
        if (($now - (int) $b['window_start']) > $janela) {
            $b = ['count' => 0, 'window_start' => $now, 'locked_until' => 0];
        }
        $b['count']++;
        if ($maximo > 0 && $b['count'] >= $maximo) {
            $b['locked_until'] = $now + $bloqueio;
        }
        $json = json_encode($b);
        // Corta só depois de gravar: sem espaço em disco o contador não fica vazio.
        $gravou = rewind($arquivo) && fwrite($arquivo, $json) === strlen($json) && fflush($arquivo) && ftruncate($arquivo, strlen($json));
        fclose($arquivo);
        if (!$gravou) {
            self::indisponivel("contador não gravado: {$path}");
        }
    }

    private static function getConfig()
    {
        $cfg = [];
        if (class_exists('Adianti\\Core\\AdiantiApplicationConfig')) {
            $ini = \Adianti\Core\AdiantiApplicationConfig::get();
            $cfg = isset($ini['rate_limit']) && is_array($ini['rate_limit']) ? $ini['rate_limit'] : [];
        }
        return [
            'login_max'     => (int)($cfg['login_max']     ?? self::DEFAULT_LOGIN_MAX),
            'login_window'  => (int)($cfg['login_window']  ?? self::DEFAULT_LOGIN_WINDOW),
            'login_lockout' => (int)($cfg['login_lockout'] ?? self::DEFAULT_LOGIN_LOCKOUT),
            'ip_max'        => (int)($cfg['ip_max']        ?? self::DEFAULT_IP_MAX),
            'ip_window'     => (int)($cfg['ip_window']     ?? self::DEFAULT_IP_WINDOW),
        ];
    }

    /**
     * Verifica se deve bloquear a tentativa. Retorna ['allowed' => bool, 'retry_after' => seconds].
     * Não conta a tentativa; chamar registerFailure() em falha e registerSuccess() em sucesso.
     */
    public static function check($login, $ip)
    {
        $cfg = self::getConfig();
        $now = time();

        $lb = self::readBucket("login:{$login}");
        if (!empty($lb['locked_until']) && $lb['locked_until'] > $now) {
            return ['allowed' => false, 'retry_after' => $lb['locked_until'] - $now, 'reason' => 'login_locked'];
        }

        $ib = self::readBucket("ip:{$ip}");
        if (($now - (int)$ib['window_start']) <= $cfg['ip_window'] && (int)$ib['count'] >= $cfg['ip_max']) {
            return ['allowed' => false, 'retry_after' => $cfg['ip_window'] - ($now - (int)$ib['window_start']), 'reason' => 'ip_throttled'];
        }

        return ['allowed' => true, 'retry_after' => 0];
    }

    public static function registerFailure($login, $ip)
    {
        $cfg = self::getConfig();
        self::somarFalha("login:{$login}", $cfg['login_window'], $cfg['login_max'], $cfg['login_lockout']);
        self::somarFalha("ip:{$ip}", $cfg['ip_window']);
    }

    public static function registerSuccess($login, $ip)
    {
        @unlink(self::bucketPath("login:{$login}"));
        // não zera bucket de IP — proteção contra brute-force horizontal continua
    }
}
