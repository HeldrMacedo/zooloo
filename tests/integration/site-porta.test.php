<?php

declare(strict_types=1);

/** `site.php`: allowlist, sessão, envelope e erros. Usa seg_com_servidor() de seguranca-rest.test.php. */

require_once __DIR__ . '/../../scripts/exportar-catalogo-site.php';

const SP_INFO = ['class' => 'SiteStatusRestService', 'method' => 'info'];
const SP_LOGIN = 'zooloo_site_teste';

/** Serviço de mentira para as respostas que `info` não produz. */
class SitePortaFalso
{
    public static function eco($param) { return $param; }
    public static function recusa($param) { throw new BusinessException('Valor inválido'); }
    public static function quebra($param) { throw new RuntimeException('segredo do banco'); }
    public static function binario($param) { return "\xff"; }
}

function sp_atender(string $metodo, array $extra = []): array
{
    $publico = SiteEndpoints::PUBLICO;
    $mapa = ['SitePortaFalso' => ['eco' => $publico, 'recusa' => $publico, 'quebra' => $publico, 'binario' => $publico, 'privado' => SiteEndpoints::SESSAO]];
    [$http, $corpo] = SitePorta::atender(['class' => 'SitePortaFalso', 'method' => $metodo] + $extra, $mapa);
    return [$http, json_decode($corpo, true)];
}

/** Roda $fn($senha) com um login descartável que herda o papel do site: a senha real não entra no teste. */
function sp_com_login(callable $fn): void
{
    $pdo = fx_pdo();
    $senha = bin2hex(random_bytes(16));
    $pdo->exec('DROP ROLE IF EXISTS ' . SP_LOGIN); // sobra de execução interrompida
    $pdo->exec('CREATE ROLE ' . SP_LOGIN . " LOGIN PASSWORD '{$senha}' IN ROLE zooloo_site");
    try {
        $fn($senha);
    } finally {
        $pdo->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename = '" . SP_LOGIN . "'");
        $pdo->exec('DROP ROLE ' . SP_LOGIN);
    }
}

function sp_parametro(string $chave, ?string $valor): void
{
    fx_pdo()->prepare('DELETE FROM site.parametro WHERE chave = ?')->execute([$chave]);
    if ($valor !== null) {
        fx_pdo()->prepare('INSERT INTO site.parametro (chave, valor) VALUES (?, ?)')->execute([$chave, $valor]);
    }
}

test('site.php: info responde sem sessão, com hora, versão mínima e situação', function () {
    sp_com_login(function (string $senha) {
        seg_com_servidor(['SITE_DATABASE_USER' => SP_LOGIN, 'SITE_DATABASE_PASS' => $senha], function ($pedir) {
            $r = $pedir('site.php', SP_INFO);
            assertSameValue(200, $r['http'], $r['corpo']);
            assertContainsText('no-store', $r['headers']);
            assertTrue(stripos($r['headers'], 'Access-Control-Allow-Origin') === false, 'sem CORS');
            $corpo = json_decode($r['corpo'], true);
            assertSameValue('success', $corpo['status']);
            assertSameValue(['hora', 'versao_minima', 'aberto', 'suporte_email', 'suporte_telefone', 'comunidade'], array_keys($corpo['data']));
            assertTrue(abs(time() - strtotime($corpo['data']['hora'])) < 60, 'hora do servidor');
        });
    });
});

test('site.php: fora da lista é 403, e GET não executa nada', function () {
    seg_com_servidor([], function ($pedir) {
        $recusados = [
            ['class' => 'BilheteRestService', 'method' => 'lista'],
            ['class' => 'SiteStatusRestService', 'method' => 'naoExiste'],
            ['class' => ['x'], 'method' => 'info'],
            [],
        ];
        foreach ($recusados as $corpo) {
            $r = $pedir('site.php', $corpo);
            assertSameValue([403, '{"status":"error","data":"Endpoint n\u00e3o permitido"}'], [$r['http'], $r['corpo']]);
        }
        // Classe do site não vale na porta do app.
        assertSameValue(401, $pedir('rest.php', SP_INFO)['http']);
    });
    assertTrue(!RestEndpoints::permitido('SiteStatusRestService', 'info'));
});

test('site.php: falha de banco é 500 genérico, com código de referência', function () {
    seg_com_servidor(['DATABASE_HOST' => 'host-que-nao-existe.invalid'], function ($pedir) {
        $r = $pedir('site.php', SP_INFO);
        assertSameValue(500, $r['http']);
        assertTrue((bool) preg_match('/^Erro interno\. Código: [0-9a-f]{8}$/u', json_decode($r['corpo'], true)['data']), $r['corpo']);
    });
});

test('porta do site: sucesso, 401, 422 e 500 no envelope de rest.php', function () {
    [$http, $corpo] = sp_atender('eco', ['valor' => 1, '_site' => ['usuario_id' => 9]]);
    assertSameValue(200, $http);
    assertSameValue(1, $corpo['data']['valor']);
    assertTrue(!isset($corpo['data']['_site']), 'identidade do corpo é descartada');

    assertSameValue([401, ['status' => 'error', 'data' => 'Entre na sua conta para continuar']], sp_atender('privado'));
    assertSameValue([422, ['status' => 'error', 'data' => 'Valor inválido']], sp_atender('recusa'));

    $log = tempnam(sys_get_temp_dir(), 'site');
    $antes = ini_set('error_log', $log);
    try {
        foreach (['quebra', 'binario'] as $metodo) {
            [$http, $corpo] = sp_atender($metodo);
            assertSameValue(500, $http);
            assertTrue(strpos($corpo['data'], 'segredo') === false, 'detalhe não vaza');
            assertContainsText(substr($corpo['data'], -8) . " SitePortaFalso::{$metodo}", (string) file_get_contents($log));
        }
    } finally {
        ini_set('error_log', (string) $antes);
        unlink($log);
    }
});

test('status do site: lê os parâmetros e, sem eles, fica fechado', function () {
    $antes = fx_pdo()->query('SELECT chave, valor FROM site.parametro')->fetchAll(PDO::FETCH_KEY_PAIR);
    $conexao = \Adianti\Database\TConnection::getDatabaseInfo('site');
    sp_com_login(function (string $senha) use ($antes, $conexao) {
        try {
            \Adianti\Database\TConnection::setDatabaseInfo('site', ['user' => SP_LOGIN, 'pass' => $senha] + $conexao);
            sp_parametro('site_aberto', 'S');
            sp_parametro('versao_minima', '7');
            $info = SiteStatusRestService::info([]);
            assertSameValue([7, true], [$info['versao_minima'], $info['aberto']]);

            sp_parametro('site_aberto', null);
            sp_parametro('versao_minima', null);
            $info = SiteStatusRestService::info([]);
            assertSameValue([1, false], [$info['versao_minima'], $info['aberto']]);

            // Falha na consulta sobe como erro e não deixa transação aberta.
            \Adianti\Database\TConnection::setDatabaseInfo('site', ['user' => SP_LOGIN, 'pass' => $senha, 'opts' => "options='-c search_path=public'"] + $conexao);
            assertThrows(fn () => SiteStatusRestService::info([]), 'parametro');
            assertTrue(!\Adianti\Database\TTransaction::get(), 'transação encerrada');
        } finally {
            \Adianti\Database\TConnection::setDatabaseInfo('site', $conexao);
            foreach (['site_aberto', 'versao_minima'] as $chave) {
                sp_parametro($chave, $antes[$chave] ?? null);
            }
        }
    });
});

test('site: todo endpoint do catálogo existe, e o arquivo exportado está em dia', function () {
    foreach (SiteEndpoints::MAPA as $classe => $metodos) {
        foreach (array_keys($metodos) as $metodo) {
            $m = new ReflectionMethod($classe, $metodo);
            assertTrue($m->isPublic() && $m->isStatic(), "{$classe}::{$metodo}");
        }
    }
    assertSameValue(site_catalogo(), file_get_contents(dirname(__DIR__, 2) . '/docs/generated/catalogo-site.json'), 'rode scripts/exportar-catalogo-site.php');
});
