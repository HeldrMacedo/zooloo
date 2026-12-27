<?php

declare(strict_types=1);

/*
 * Testes do ApplicationAuthenticationRestService (Etapa 2).
 * Mocka Adianti (config, transação, repositório) para isolar a lógica de auth.
 */

namespace Adianti\Core {
    if (!class_exists(__NAMESPACE__ . '\\AdiantiApplicationConfig', false)) {
        class AdiantiApplicationConfig
        {
            public static array $config = ['general' => ['seed' => 'seed-teste']];
            public static function get(): array { return self::$config; }
        }
    }
}

namespace Adianti\Service {
    if (!interface_exists(__NAMESPACE__ . '\\AdiantiRestService', false)) {
        interface AdiantiRestService {}
    }
}

namespace Adianti\Database {
    if (!class_exists(__NAMESPACE__ . '\\TTransaction', false)) {
        class TTransaction
        {
            // No-op compatível com as demais suítes (get() retorna null).
            public static function open($name) {}
            public static function close() {}
            public static function rollback() {}
            public static function get() { return null; }
        }
    }
    if (!class_exists(__NAMESPACE__ . '\\TCriteria', false)) {
        // Superconjunto compatível com as suítes de Resultado (setProperty/setProperties/resetProperties).
        class TCriteria
        {
            public array $filters = [];
            public array $properties = [];
            public function add($filter) { $this->filters[] = $filter; }
            public function setProperty($k, $v) { $this->properties[$k] = $v; }
            public function setProperties($p) { if (is_array($p)) { $this->properties = array_merge($this->properties, $p); } }
            public function resetProperties() { $this->properties = []; }
        }
    }
    if (!class_exists(__NAMESPACE__ . '\\TFilter', false)) {
        class TFilter
        {
            public $field; public $op; public $value;
            public function __construct($field, $op = null, $value = null) {
                $this->field = $field; $this->op = $op; $this->value = $value;
            }
        }
    }
    if (!class_exists(__NAMESPACE__ . '\\TRepository', false)) {
        class TRepository
        {
            public $class;
            public function __construct($class) { $this->class = $class; }
            public function load($criteria = null) {
                return class_exists('\\MockRepository') ? \MockRepository::load($this->class, $criteria) : [];
            }
            public function delete($criteria = null) {
                return class_exists('\\MockRepository') ? \MockRepository::delete($this->class, $criteria) : null;
            }
        }
    }
}

namespace {
    if (!defined('APPLICATION_NAME')) {
        define('APPLICATION_NAME', 'zooloo');
    }

    // ---- mocks de domínio ----

    class MockRepository
    {
        public static array $data = []; // class => [records]
        public static ?string $falhaEm = null; // classe cuja consulta lança $falha
        public static ?Throwable $falha = null;
        public static function reset(): void { self::$data = []; self::$falhaEm = self::$falha = null; }
        public static function load($class, $criteria) {
            if ($class === self::$falhaEm) throw self::$falha ?? new PDOException('SQLSTATE detalhe-interno');
            $rows = self::$data[$class] ?? [];
            if (!$criteria || empty($criteria->filters)) return $rows;
            return array_values(array_filter($rows, function ($row) use ($criteria) {
                foreach ($criteria->filters as $f) {
                    $val = $row->{$f->field} ?? null;
                    switch ($f->op) {
                        case '=': if ($val != $f->value) return false; break;
                        case '<': if (!($val < $f->value))  return false; break;
                    }
                }
                return true;
            }));
        }
        public static function delete($class, $criteria) {
            $kept = [];
            foreach (self::$data[$class] ?? [] as $row) {
                $match = true;
                foreach ($criteria->filters as $f) {
                    $val = $row->{$f->field} ?? null;
                    if ($f->op === '=' && $val != $f->value) { $match = false; break; }
                    if ($f->op === '<' && !($val < $f->value))  { $match = false; break; }
                }
                if (!$match) $kept[] = $row;
            }
            self::$data[$class] = $kept;
        }
    }

    class MobAuthToken
    {
        public $jti, $user_id, $token_type, $parent_jti, $issued_at, $expires_at;
        public $revoked = 'f', $revoked_at, $revoked_reason, $user_agent, $ip_address;

        public function store(): void
        {
            $bucket = &MockRepository::$data[self::class];
            $bucket = $bucket ?? [];
            foreach ($bucket as $i => $r) {
                if ($r->jti === $this->jti) { $bucket[$i] = $this; return; }
            }
            $bucket[] = $this;
        }
        public static function find($jti)
        {
            foreach (MockRepository::$data[self::class] ?? [] as $r) {
                if ($r->jti === $jti) return $r;
            }
            return null;
        }
        public function revoke($reason = 'manual'): void
        {
            $this->revoked = 't';
            $this->revoked_at = date('Y-m-d H:i:s');
            $this->revoked_reason = $reason;
            $this->store();
        }
        public static function isUsable($jti, $type): bool
        {
            $t = self::find($jti);
            if (!$t) return false;
            if ($t->token_type !== $type) return false;
            if ($t->revoked === 't') return false;
            if (strtotime($t->expires_at) < time()) return false;
            return true;
        }
        public static function revokeAllForUser($user_id, $reason = 'logout_all'): void
        {
            foreach (MockRepository::$data[self::class] ?? [] as $r) {
                if ((int)$r->user_id === (int)$user_id && $r->revoked !== 't') {
                    $r->revoke($reason);
                }
            }
        }
        public static function purgeOlderThan($days = 30): void {}
    }

    class ApplicationAuthenticationService
    {
        public static $fakeUser = null;
        public static $shouldThrow = false;
        public static function authenticate($login, $password, $register = false)
        {
            if (self::$shouldThrow) throw new RuntimeException('bad creds');
            return self::$fakeUser;
        }
    }

    class SystemUser
    {
        public static $fakeUser = null;
        public static function find($id) { return self::$fakeUser; }
        public static function passwordHash($password) { return password_hash($password, PASSWORD_DEFAULT); }
    }

    /** Registro de system_users com store() (troca de senha grava o hash). */
    class FakeUserRecord
    {
        public $id = 10, $login = 'admin', $name = 'Admin', $email = 'a@b.c', $active = 'Y';
        public $password;
        public int $stores = 0;
        public function __construct(string $senha) { $this->password = password_hash($senha, PASSWORD_DEFAULT); }
        public function store(): void { $this->stores++; }
    }

    class SystemAccessLogService
    {
        public static int $loginCount = 0;
        public static int $logoutCount = 0;
        public static function registerLogin(): void { self::$loginCount++; }
        public static function registerLogout(): void { self::$logoutCount++; }
    }

    require_once __DIR__ . '/../app/lib/util/BusinessException.php';
    require_once __DIR__ . '/../app/service/auth/TerminalAuthHelper.php';
    require_once __DIR__ . '/../app/service/auth/ApplicationAuthenticationRestService.php';
    require_once __DIR__ . '/../app/service/auth/AuthRateLimiter.php';

    // ---- helpers ----

    function makeUser(): object {
        return (object) [
            'id' => 10, 'login' => 'admin', 'name' => 'Admin',
            'email' => 'a@b.c', 'active' => 'Y',
        ];
    }

    /** Serial padrão usado nos testes de login bem-sucedido. */
    function defaultSerial(): string {
        return 'DEV-SERIAL-001';
    }

    /**
     * Semeia cad_terminal no MockRepository.
     * multi_usuario=S por padrão para permitir login sem cad_vendedor nos testes legados.
     */
    function seedTerminal(array $overrides = []): object {
        $t = (object) array_merge([
            'terminal_id'   => 1,
            'vendedor_id'   => 7,
            'serial'        => defaultSerial(),
            'tipo'          => 'APP',
            'multi_usuario' => 'S',
            'ativo'         => 'S',
        ], $overrides);
        MockRepository::$data['Terminal'] = [$t];
        return $t;
    }

    function makeVendedor(array $overrides = []): object {
        return (object) array_merge([
            'vendedor_id' => 7, 'area_id' => 1, 'coletor_id' => 2, 'nome' => 'Vendedor',
            'comissao' => 5.0, 'limite_venda' => 1000.0, 'tipo_limite' => 'D',
            'treinamento' => 'N', 'ativo' => 'S', 'usuario_id' => 10,
            'exibe_comissao' => 'S', 'exibe_premiacao' => 'S',
            'pode_cancelar' => 'S', 'pode_cancelar_qtde' => 3, 'pode_cancelar_tempo' => '10',
            'pode_reimprimir' => 'S', 'pode_reimprimir_qtde' => 2, 'pode_reimprimir_tempo' => '5',
            'pode_reimprimir_outro' => 'N', 'pode_reimprimir_sort_pago' => 'N',
            'pode_reimprimir_sort_naopg' => 'S', 'pode_reimprimir_sort_pago_outro' => 'N',
            'pode_reimprimir_sort_naopg_outro' => 'N', 'pode_pagar' => 'S', 'pode_pagar_outro' => 'N',
        ], $overrides);
    }

    function loginPayload(array $extra = []): array {
        return ['data' => array_merge([
            'login'    => 'admin',
            'password' => '1',
            'serial'   => defaultSerial(),
        ], $extra)];
    }

    function resetAuthState(): void {
        // Config determinística independente de qual arquivo declarou a classe.
        \Adianti\Core\AdiantiApplicationConfig::$config = [
            'general'    => ['seed' => 'seed-teste'],
            'rate_limit' => [
                'login_max'     => 3,
                'login_window'  => 60,
                'login_lockout' => 120,
                'ip_max'        => 10,
                'ip_window'     => 60,
            ],
        ];
        MockRepository::reset();
        ApplicationAuthenticationService::$fakeUser = null;
        ApplicationAuthenticationService::$shouldThrow = false;
        SystemUser::$fakeUser = null;
        SystemAccessLogService::$loginCount = 0;
        SystemAccessLogService::$logoutCount = 0;
        // limpa buckets de rate-limiter (tmp/ratelimit na raiz do projeto)
        $dir = __DIR__ . '/../tmp/ratelimit';
        if (is_dir($dir)) foreach (glob($dir . '/*.json') as $f) @unlink($f);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    // ---- testes ----

    test('login: credenciais vazias retornam mensagem genérica', function () {
        resetAuthState();
        $r = ApplicationAuthenticationRestService::login(['data' => ['login' => '', 'password' => '']]);
        assertSameValue(false, $r['success']);
        assertContainsText('autenticar', $r['message']);
    });

    test('login: credenciais inválidas retornam mensagem genérica (sem user enumeration)', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = null;
        $r = ApplicationAuthenticationRestService::login(loginPayload(['login' => 'x', 'password' => 'y']));
        assertSameValue(false, $r['success']);
        assertContainsText('autenticar', $r['message']);
    });

    test('login: usuário inativo recebe a mesma mensagem genérica', function () {
        resetAuthState();
        $u = makeUser(); $u->active = 'N';
        ApplicationAuthenticationService::$fakeUser = $u;
        $r = ApplicationAuthenticationRestService::login(loginPayload(['password' => 'x']));
        assertSameValue(false, $r['success']);
        assertContainsText('autenticar', $r['message']);
    });

    test('login: serial vazio retorna mensagem de terminal', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        $r = ApplicationAuthenticationRestService::login(['data' => [
            'login' => 'admin', 'password' => '1', 'serial' => '',
        ]]);
        assertSameValue(false, $r['success']);
        assertContainsText('Serial', $r['message']);
    });

    test('login: serial inexistente falha com mensagem explícita', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(); // serial diferente do enviado
        $r = ApplicationAuthenticationRestService::login(loginPayload(['serial' => 'NAO-EXISTE']));
        assertSameValue(false, $r['success']);
        assertContainsText('não cadastrado', $r['message']);
        assertTrue(empty(MockRepository::$data['MobAuthToken'] ?? []), 'não deve emitir tokens');
    });

    test('login: terminal inativo falha', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['ativo' => 'N', 'multi_usuario' => 'S']);
        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(false, $r['success']);
        assertContainsText('bloqueado', $r['message']);
    });

    test('login: terminal de outro vendedor com multi_usuario=N falha', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        MockRepository::$data['Vendedor'] = [makeVendedor(['vendedor_id' => 7])];
        seedTerminal(['vendedor_id' => 99, 'multi_usuario' => 'N']);
        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(false, $r['success']);
        assertContainsText('vinculado', $r['message']);
    });

    test('login: multi_usuario=S permite vendedor diferente', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        MockRepository::$data['Vendedor'] = [makeVendedor(['vendedor_id' => 7])];
        seedTerminal(['vendedor_id' => 99, 'multi_usuario' => 'S']);
        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(true, $r['success']);
        assertSameValue(1, $r['terminal']['terminal_id']);
        assertSameValue('S', $r['terminal']['multi_usuario']);
    });

    test('login: sucesso emite access + refresh, persiste ambos, devolve vendedor=null sem cad_vendedor', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(true, $r['success']);
        assertTrue(!empty($r['token']), 'access token ausente');
        assertTrue(!empty($r['refresh_token']), 'refresh token ausente');
        assertTrue($r['token'] !== $r['refresh_token'], 'access e refresh devem diferir');
        assertSameValue(null, $r['vendedor']);
        assertTrue(isset($r['warning']));
        assertSameValue(1, $r['terminal']['terminal_id']);
        assertSameValue(defaultSerial(), $r['terminal']['serial']);
        $persisted = MockRepository::$data['MobAuthToken'] ?? [];
        assertSameValue(2, count($persisted));
    });

    test('login: coletor ativo vinculado ao usuário devolve `coletor` e não gera warning', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        MockRepository::$data['Gerente'] = [(object) [
            'coletor_id' => 4, 'nome' => 'Coletor', 'area_id' => 1, 'usuario_id' => 10, 'ativo' => 'S',
        ]];
        seedTerminal(['multi_usuario' => 'S']);

        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(true, $r['success']);
        assertSameValue(null, $r['vendedor']);
        assertSameValue(['coletor_id' => 4, 'nome' => 'Coletor', 'area_id' => 1], $r['coletor']);
        assertTrue(!isset($r['warning']), 'coletor sem vendedor não é erro de vínculo');
    });

    test('login: coletor sem cad_vendedor em terminal multi_usuario=N é recusado (terminal do coletor deve ser multi_usuario=S)', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        MockRepository::$data['Gerente'] = [(object) [
            'coletor_id' => 4, 'nome' => 'Coletor', 'area_id' => 1, 'usuario_id' => 10, 'ativo' => 'S',
        ]];
        seedTerminal(['vendedor_id' => 7, 'multi_usuario' => 'N']);

        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(false, $r['success']);
        assertContainsText('vinculado', $r['message']);
    });

    test('login: coletor inativo é ignorado; vendedor comum recebe coletor=null', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        MockRepository::$data['Gerente'] = [(object) [
            'coletor_id' => 4, 'nome' => 'Coletor', 'area_id' => 1, 'usuario_id' => 10, 'ativo' => 'N',
        ]];
        MockRepository::$data['Vendedor'] = [makeVendedor()];
        seedTerminal(['vendedor_id' => 7, 'multi_usuario' => 'N']);

        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(7, $r['vendedor']['vendedor_id']);
        assertSameValue(null, $r['coletor']);
    });

    test('login: devolve vendedor + permissoes + terminal quando cad_vendedor existe', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        MockRepository::$data['Vendedor'] = [makeVendedor()];
        seedTerminal(['vendedor_id' => 7, 'multi_usuario' => 'N']);

        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(7, $r['vendedor']['vendedor_id']);
        assertSameValue('S', $r['permissoes']['pode_cancelar']);
        assertSameValue(3, $r['permissoes']['pode_cancelar_qtde']);
        assertSameValue(1, $r['terminal']['terminal_id']);
    });

    test('login: JWT access contém terminal_id e serial', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S', 'terminal_id' => 42, 'serial' => defaultSerial()]);
        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(true, $r['success']);
        $parts = explode('.', $r['token']);
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        assertSameValue(42, $payload['terminal_id']);
        assertSameValue(defaultSerial(), $payload['serial']);
    });

    test('rate-limit: 4ª tentativa com login_max=3 bloqueia', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = null;
        for ($i = 0; $i < 3; $i++) {
            ApplicationAuthenticationRestService::login(loginPayload(['password' => 'x']));
        }
        http_response_code(200);
        $r = ApplicationAuthenticationRestService::login(loginPayload(['password' => 'x']));
        assertSameValue(false, $r['success']);
        assertContainsText('Muitas tentativas', $r['message']);
        assertSameValue(429, http_response_code());
        http_response_code(200);
    });

    test('rate-limit: sucesso limpa contador do login', function () {
        resetAuthState();
        seedTerminal(['multi_usuario' => 'S']);
        ApplicationAuthenticationService::$fakeUser = null;
        for ($i = 0; $i < 2; $i++) {
            ApplicationAuthenticationRestService::login(loginPayload(['password' => 'x']));
        }
        ApplicationAuthenticationService::$fakeUser = makeUser();
        ApplicationAuthenticationRestService::login(loginPayload(['password' => 'x']));
        // outras 3 falhas devem ser permitidas (contador zerou)
        ApplicationAuthenticationService::$fakeUser = null;
        $r = ApplicationAuthenticationRestService::login(loginPayload(['password' => 'x']));
        assertSameValue(false, $r['success']);
        assertContainsText('autenticar', $r['message']); // não é "muitas tentativas"
    });

    test('validateToken: rejeita vazio', function () {
        resetAuthState();
        $r = ApplicationAuthenticationRestService::validateToken([]);
        assertSameValue(false, $r['success']);
    });

    test('validateToken: aceita access válido recém-emitido', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $v = ApplicationAuthenticationRestService::validateToken(['token' => $login['token']]);
        assertSameValue(true, $v['success']);
        assertSameValue(10, $v['user']['id']);
    });

    test('validateToken: rejeita refresh-token quando vem na rota de access', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $v = ApplicationAuthenticationRestService::validateToken(['token' => $login['refresh_token']]);
        assertSameValue(false, $v['success']);
    });

    test('validateToken: token com jti revogado é rejeitado', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        // revoga manualmente o access persistido
        foreach (MockRepository::$data['MobAuthToken'] as $t) {
            if ($t->token_type === 'access') $t->revoke('test');
        }
        $v = ApplicationAuthenticationRestService::validateToken(['token' => $login['token']]);
        assertSameValue(false, $v['success']);
        assertContainsText('revogado', $v['message']);
    });

    test('refreshToken: rotação revoga refresh antigo e emite novo par', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        SystemUser::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $r = ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['refresh_token']]);
        assertSameValue(true, $r['success']);
        assertTrue($r['token'] !== $login['token']);
        assertTrue($r['refresh_token'] !== $login['refresh_token']);
        // refresh antigo agora deve estar revogado
        $count_active_refresh = 0;
        foreach (MockRepository::$data['MobAuthToken'] as $t) {
            if ($t->token_type === 'refresh' && $t->revoked !== 't') $count_active_refresh++;
        }
        assertSameValue(1, $count_active_refresh);
    });

    test('refreshToken: replay (reuso de refresh já rotacionado) revoga toda a árvore', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        SystemUser::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['refresh_token']]);
        // tentativa 2 com o MESMO refresh antigo: deve falhar e revogar tudo
        $r2 = ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['refresh_token']]);
        assertSameValue(false, $r2['success']);
        $active = 0;
        foreach (MockRepository::$data['MobAuthToken'] as $t) {
            if ($t->revoked !== 't') $active++;
        }
        assertSameValue(0, $active);
    });

    /** Executa $fn e devolve as linhas de auditoria gravadas no error_log. */
    function capturarAuditoria(callable $fn): string {
        $arquivo = tempnam(sys_get_temp_dir(), 'aud');
        $antes = ini_set('error_log', $arquivo);
        try {
            $fn();
            return (string) file_get_contents($arquivo);
        } finally {
            ini_set('error_log', (string) $antes);
            unlink($arquivo);
        }
    }

    test('refreshToken: mantém terminal e TTL (exp - iat) do login', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        SystemUser::$fakeUser = makeUser();
        MockRepository::$data['Vendedor'] = [makeVendedor()];
        seedTerminal(['multi_usuario' => 'N']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $r = ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['refresh_token']]);
        assertSameValue(true, $r['success']);
        $key = new \Firebase\JWT\Key(APPLICATION_NAME . 'seed-teste', 'HS256');
        foreach ([$login, $r] as $par) {
            $access = \Firebase\JWT\JWT::decode($par['token'], $key);
            $refresh = \Firebase\JWT\JWT::decode($par['refresh_token'], $key);
            assertSameValue(86400, $access->exp - $access->iat);
            assertSameValue(2592000, $refresh->exp - $refresh->iat);
            assertSameValue(1, $access->terminal_id);
            assertSameValue(defaultSerial(), $refresh->serial);
        }
    });

    test('refreshToken: terminal bloqueado, excluído, trocado ou de outro vendedor recusa sem derrubar a sessão', function () {
        $casos = [
            'bloqueado'      => fn ($t) => $t->ativo = 'N',
            'outro vendedor' => fn ($t) => $t->vendedor_id = 99,
            'serial trocado' => fn ($t) => $t->serial = 'OUTRO',
            'excluído'       => fn ($t) => MockRepository::$data['Terminal'] = [],
        ];
        foreach ($casos as $nome => $mudar) {
            resetAuthState();
            ApplicationAuthenticationService::$fakeUser = makeUser();
            SystemUser::$fakeUser = makeUser();
            MockRepository::$data['Vendedor'] = [makeVendedor()];
            $t = seedTerminal(['multi_usuario' => 'N']);
            $login = ApplicationAuthenticationRestService::login(loginPayload());
            $mudar($t);
            // Duas vezes: repetir a recusa não pode virar "replay" e revogar os outros aparelhos.
            for ($i = 0; $i < 2; $i++) {
                $r = ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['refresh_token']]);
                assertSameValue(false, $r['success'], $nome);
                assertTrue(empty($r['token']), $nome);
            }
            assertSameValue(2, count(MockRepository::$data['MobAuthToken']), $nome);
            foreach (MockRepository::$data['MobAuthToken'] as $tk) assertSameValue('f', $tk->revoked, $nome);
        }
    });

    test('login e refreshToken: erro técnico ao ler o terminal não vaza detalhe nem vira recusa de terminal', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        SystemUser::$fakeUser = makeUser();
        seedTerminal();
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        MockRepository::$falhaEm = 'Terminal';
        $log = capturarAuditoria(function () use ($login) {
            foreach ([new PDOException('SQLSTATE detalhe-interno'), new RuntimeException('detalhe-interno')] as $falha) {
                MockRepository::$falha = $falha;
                $r = ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['refresh_token']]);
                assertSameValue('Erro ao renovar token', $r['message']);
                $l = ApplicationAuthenticationRestService::login(loginPayload());
                assertSameValue('Falha interna na autenticação.', $l['message']);
            }
        });
        assertTrue(strpos($log, 'refresh_recusado_terminal') === false);
    });

    test('access e refresh: aceitos antes do exp e recusados depois', function () {
        resetAuthState();
        SystemUser::$fakeUser = makeUser();
        seedTerminal();
        foreach ([60 => true, -1 => false] as $delta => $valido) {
            foreach (['access', 'refresh'] as $tipo) {
                $t = new MobAuthToken;
                $t->jti = "j{$tipo}{$delta}"; $t->user_id = 10; $t->token_type = $tipo;
                $t->expires_at = date('Y-m-d H:i:s', time() + $delta);
                $t->store();
                $jwt = \Firebase\JWT\JWT::encode([
                    'jti' => $t->jti, 'type' => $tipo, 'exp' => time() + $delta, 'userid' => 10,
                    'terminal_id' => 1, 'serial' => defaultSerial(),
                ], APPLICATION_NAME . 'seed-teste', 'HS256');
                $r = $tipo === 'access'
                    ? ApplicationAuthenticationRestService::validateToken(['token' => $jwt])
                    : ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $jwt]);
                assertSameValue($valido, $r['success'], "{$tipo} {$delta}");
            }
        }
    });

    test('auditoria: refresh, reuso, recusa e logoutAll registram evento sem tokens', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        SystemUser::$fakeUser = makeUser();
        $t = seedTerminal();
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $novo = null;
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
        $log = capturarAuditoria(function () use ($login, $t, &$novo) {
            $novo = ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['refresh_token']]);
            $t->ativo = 'N';
            ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $novo['refresh_token']]);
            ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['refresh_token']]);
            ApplicationAuthenticationRestService::logoutAll(['_auth' => ['id' => 10, 'terminal_id' => 1]]);
        });
        foreach (['refresh', 'refresh_recusado_terminal', 'refresh_reuso', 'logout_all'] as $evento) {
            assertContainsText('"evento":"' . $evento . '"', $log);
        }
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        assertContainsText('"ip":"127.0.0.1","encaminhado_por":"203.0.113.9"', $log, 'IP da conexão separado do cabeçalho do cliente');
        assertContainsText('"user_id":10', $log);
        assertContainsText('"terminal_id":1', $log);
        foreach ([$login['token'], $login['refresh_token'], $novo['token'], $novo['refresh_token']] as $token) {
            assertTrue(strpos($log, $token) === false, 'log não pode conter token');
        }
    });

    test('refreshToken: access-token (não-refresh) é rejeitado', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $r = ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $login['token']]);
        assertSameValue(false, $r['success']);
    });

    test('logout: revoga access e refresh persistidos', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $r = ApplicationAuthenticationRestService::logout([
            'token' => $login['token'],
            'refresh_token' => $login['refresh_token'],
        ]);
        assertSameValue(true, $r['success']);
        $active = 0;
        foreach (MockRepository::$data['MobAuthToken'] as $t) {
            if ($t->revoked !== 't') $active++;
        }
        assertSameValue(0, $active);
    });

    test('logout: só com o Bearer revoga o access em uso', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $auth = ApplicationAuthenticationRestService::validateToken(['token' => $login['token']])['user'];
        ApplicationAuthenticationRestService::logout(['_auth' => $auth]);
        assertSameValue(false, ApplicationAuthenticationRestService::validateToken(['token' => $login['token']])['success']);
    });

    test('logout: falha ao revogar não responde sucesso', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $jti = ApplicationAuthenticationRestService::validateToken(['token' => $login['token']])['user']['jti'];
        MockRepository::$data['MobAuthToken'] = [new class ($jti) {
            public $revoked = 'f';
            public function __construct(public string $jti) {}
            public function revoke($motivo) { throw new Exception('banco fora'); }
        }];
        assertSameValue(false, ApplicationAuthenticationRestService::logout(['_auth' => ['id' => 10, 'jti' => $jti]])['success']);
    });

    test('logout: sem tokens ainda retorna sucesso (idempotente)', function () {
        resetAuthState();
        $r = ApplicationAuthenticationRestService::logout([]);
        assertSameValue(true, $r['success']);
    });

    test('logoutAll: revoga todos os tokens ativos do usuário', function () {
        resetAuthState();
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        ApplicationAuthenticationRestService::login(loginPayload());
        ApplicationAuthenticationRestService::login(loginPayload());
        $r = ApplicationAuthenticationRestService::logoutAll(['_auth' => ['id' => 10]]);
        assertSameValue(true, $r['success']);
        foreach (MockRepository::$data['MobAuthToken'] as $t) {
            assertSameValue('t', $t->revoked);
        }
    });

    test('logoutAll: sem _auth retorna não-autenticado', function () {
        resetAuthState();
        $r = ApplicationAuthenticationRestService::logoutAll([]);
        assertSameValue(false, $r['success']);
    });

    // ---- trocarSenha ----

    /** Loga com terminal e devolve o `_auth` que o rest.php injetaria a partir do access. */
    function trocaLogin(): array {
        ApplicationAuthenticationService::$fakeUser = makeUser();
        seedTerminal(['multi_usuario' => 'S']);
        $login = ApplicationAuthenticationRestService::login(loginPayload());
        $v = ApplicationAuthenticationRestService::validateToken(['token' => $login['token']]);
        return $v['user'];
    }

    /** Executa trocarSenha e devolve a BusinessException lançada (ou null). */
    function trocaErro(array $param): ?BusinessException {
        try {
            ApplicationAuthenticationRestService::trocarSenha($param);
        } catch (BusinessException $e) {
            return $e;
        }
        return null;
    }

    test('validateToken: _auth leva terminal_id e serial do access', function () {
        resetAuthState();
        $auth = trocaLogin();
        assertSameValue(1, $auth['terminal_id']);
        assertSameValue(defaultSerial(), $auth['serial']);
    });

    test('trocarSenha: grava hash novo, revoga sessões antigas e devolve par novo com o mesmo terminal', function () {
        resetAuthState();
        $auth = trocaLogin();
        $antigos = MockRepository::$data['MobAuthToken'];
        $u = new FakeUserRecord('1234');
        SystemUser::$fakeUser = $u;

        $r = ApplicationAuthenticationRestService::trocarSenha([
            '_auth' => $auth, 'senha_atual' => '1234', 'nova_senha' => '9876',
        ]);

        assertSameValue(true, $r['success']);
        assertTrue(password_verify('9876', $u->password), 'hash novo gravado');
        assertSameValue(1, $u->stores);
        foreach ($antigos as $t) {
            assertSameValue('t', $t->revoked);
            assertSameValue('password_change', $t->revoked_reason);
        }
        $v = ApplicationAuthenticationRestService::validateToken(['token' => $r['token']]);
        assertSameValue(true, $v['success'], 'access novo é usável');
        assertSameValue(1, $v['user']['terminal_id'], 'binding de terminal preservado');
        $rf = ApplicationAuthenticationRestService::refreshToken(['refresh_token' => $r['refresh_token']]);
        assertSameValue(true, $rf['success'], 'refresh novo é usável');
    });

    test('trocarSenha: aceita hash md5 legado na senha atual', function () {
        resetAuthState();
        $auth = trocaLogin();
        $u = new FakeUserRecord('x');
        $u->password = md5('1234');
        SystemUser::$fakeUser = $u;
        $r = ApplicationAuthenticationRestService::trocarSenha([
            '_auth' => $auth, 'senha_atual' => '1234', 'nova_senha' => '9876',
        ]);
        assertSameValue(true, $r['success']);
        assertTrue(password_verify('9876', $u->password));
    });

    test('trocarSenha: senha atual errada não troca nem revoga', function () {
        resetAuthState();
        $auth = trocaLogin();
        $u = new FakeUserRecord('1234');
        $hash = $u->password;
        SystemUser::$fakeUser = $u;
        $e = trocaErro(['_auth' => $auth, 'senha_atual' => '0000', 'nova_senha' => '9876']);
        assertTrue($e !== null, 'BusinessException');
        assertContainsText('Senha atual incorreta', $e->getMessage());
        assertSameValue($hash, $u->password);
        assertSameValue(0, $u->stores);
        foreach (MockRepository::$data['MobAuthToken'] as $t) {
            assertSameValue('f', $t->revoked);
        }
    });

    test('trocarSenha: valida campos e regra simples da nova senha', function () {
        resetAuthState();
        $auth = trocaLogin();
        SystemUser::$fakeUser = new FakeUserRecord('1234');
        $casos = [
            [['senha_atual' => '', 'nova_senha' => '9876'], 'Informe a senha atual e a nova senha'],
            [['senha_atual' => '1234', 'nova_senha' => ''], 'Informe a senha atual e a nova senha'],
            [['senha_atual' => '1234', 'nova_senha' => '987'], 'pelo menos 4 caracteres'],
            [['senha_atual' => '1234', 'nova_senha' => str_repeat('a', 73)], 'no máximo 72 caracteres'],
            [['senha_atual' => '1234', 'nova_senha' => '1234'], 'diferente da atual'],
        ];
        foreach ($casos as [$p, $msg]) {
            $e = trocaErro(array_merge(['_auth' => $auth], $p));
            assertTrue($e !== null, 'esperava erro: ' . $msg);
            assertContainsText($msg, $e->getMessage());
        }
        assertSameValue(0, SystemUser::$fakeUser->stores);
    });

    test('trocarSenha: senha simples (só números, 4 dígitos) é aceita', function () {
        resetAuthState();
        $auth = trocaLogin();
        SystemUser::$fakeUser = new FakeUserRecord('1234');
        $r = ApplicationAuthenticationRestService::trocarSenha([
            '_auth' => $auth, 'senha_atual' => '1234', 'nova_senha' => '1111',
        ]);
        assertSameValue(true, $r['success']);
    });

    test('trocarSenha: só pelo app (token sem terminal é recusado)', function () {
        resetAuthState();
        SystemUser::$fakeUser = new FakeUserRecord('1234');
        $e = trocaErro(['_auth' => ['id' => 10], 'senha_atual' => '1234', 'nova_senha' => '9876']);
        assertTrue($e !== null, 'BusinessException');
        assertContainsText('pelo app', $e->getMessage());
        assertSameValue(0, SystemUser::$fakeUser->stores);
    });

    test('trocarSenha: usuário inativo é recusado', function () {
        resetAuthState();
        $auth = trocaLogin();
        $u = new FakeUserRecord('1234');
        $u->active = 'N';
        SystemUser::$fakeUser = $u;
        $e = trocaErro(['_auth' => $auth, 'senha_atual' => '1234', 'nova_senha' => '9876']);
        assertTrue($e !== null, 'BusinessException');
        assertSameValue(0, $u->stores);
    });

    test('trocarSenha: muitas tentativas com senha errada bloqueia (429) sem travar o login', function () {
        resetAuthState();
        $auth = trocaLogin();
        $u = new FakeUserRecord('1234');
        SystemUser::$fakeUser = $u;
        for ($i = 0; $i < 3; $i++) { // login_max = 3 em resetAuthState
            trocaErro(['_auth' => $auth, 'senha_atual' => 'errada', 'nova_senha' => '9876']);
        }
        $e = trocaErro(['_auth' => $auth, 'senha_atual' => '1234', 'nova_senha' => '9876']);
        assertTrue($e !== null, 'bloqueado mesmo com a senha certa');
        assertContainsText('Muitas tentativas', $e->getMessage());
        assertSameValue(429, http_response_code());
        http_response_code(200);
        assertSameValue(0, $u->stores);

        $r = ApplicationAuthenticationRestService::login(loginPayload());
        assertSameValue(true, $r['success'], 'login segue liberado');
    });
}
