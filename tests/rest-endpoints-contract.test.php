<?php

declare(strict_types=1);

test('rest.php mantém bypass de autorização apenas para login', function () {
    $content = file_get_contents(__DIR__ . '/../rest.php');
    assertTrue($content !== false, 'Não foi possível ler rest.php');
    assertContainsText("ApplicationAuthenticationRestService' && \$method === 'login", $content);
    // Sem Authorization agora responde 401 com envelope JSON (antes lançava Exception → 500).
    assertContainsText("'data' => 'Authorization required'", $content);
    assertContainsText('http_response_code(401)', $content);
});

test('rest.php: info de versão é público e X-App-Version só vem do header', function () {
    $content = file_get_contents(__DIR__ . '/../rest.php');
    assertContainsText("\$class === 'AppVersaoRestService' && \$method === 'info'", $content);
    assertContainsText('X-App-Version', $content, 'CORS Allow-Headers');
});

/** Trechos de rest.php que precisam vir nesta ordem: o corpo é descartado antes de o servidor preencher. */
const REST_ORDEM_IDENTIDADE = [
    '$request  = array_merge($request, (array) $input);',
    "unset(\$request['_auth'], \$request['_app_versao']);",
    "\$request['_app_versao'] = AppVersao::lerHeader(\$headers);",
    "\$request['_auth'] = \$validation['user'];",
    'call_user_func([$class, $method], $request)',
];

function restExigeOrdem(string $fonte): void
{
    $anterior = -1;
    foreach (REST_ORDEM_IDENTIDADE as $trecho) {
        assertSameValue(1, substr_count($fonte, $trecho), "rest.php deve ter uma vez: {$trecho}");
        $posicao = strpos($fonte, $trecho);
        assertTrue($posicao > $anterior, "rest.php fora de ordem: {$trecho}");
        $anterior = $posicao;
    }
}

test('rest.php descarta _auth e _app_versao do corpo antes de preencher com token e header', function () {
    $fonte = (string) file_get_contents(__DIR__ . '/../rest.php');
    restExigeOrdem($fonte);

    // A guarda pega a inversão: cada par vizinho trocado de lugar numa cópia do texto tem de falhar.
    for ($i = 1; $i < count(REST_ORDEM_IDENTIDADE); $i++) {
        [$a, $b] = [REST_ORDEM_IDENTIDADE[$i - 1], REST_ORDEM_IDENTIDADE[$i]];
        assertThrows(fn () => restExigeOrdem(strtr($fonte, [$a => $b, $b => $a])), 'rest.php fora de ordem');
    }
});

test('test-login-api.php cobre fluxo completo de autenticação', function () {
    $content = file_get_contents(__DIR__ . '/../test-login-api.php');
    assertTrue($content !== false, 'Não foi possível ler test-login-api.php');
    assertContainsText("'method' => 'login'", $content);
    assertContainsText("'method' => 'validateToken'", $content);
    assertContainsText("'method' => 'refreshToken'", $content);
    assertContainsText("'method' => 'logout'", $content);
});

require_once __DIR__ . '/../app/service/rest/RestEndpoints.php';

test('REST allowlist: endpoints usados pelo app passam', function () {
    $permitidos = [
        ['ApplicationAuthenticationRestService', 'login'],
        ['ApplicationAuthenticationRestService', 'refreshToken'],
        ['ApplicationAuthenticationRestService', 'logout'],
        ['ApplicationAuthenticationRestService', 'trocarSenha'],
        ['AppVersaoRestService', 'info'],
        ['BilheteRestService', 'registrar'],
        ['BilheteRestService', 'resolverPendencia'],
        ['BilheteRestService', 'lista'],
        ['PremioRestService', 'pagar'],
        ['PagamentoRestService', 'meios'],
        ['PagamentoRestService', 'status'],
        ['SorteioRestService', 'abertos'],
        ['ModalidadeRestService', 'jogos'],
        ['ResultadoRestService', 'recentes'],
        ['CaixaRestService', 'resumo'],
        ['FechamentoDiaRestService', 'fechar'],
        ['ColetaRestService', 'lancar'],
        ['VendedorRestService', 'me'],
        ['TerminalRestService', 'registrar'],
    ];
    foreach ($permitidos as [$classe, $metodo]) {
        assertTrue(RestEndpoints::permitido($classe, $metodo), "{$classe}::{$metodo} deveria ser permitido");
    }
});

test('REST allowlist: classes de tela, do template e helpers são recusados', function () {
    $recusados = [
        ['AreaExtracaoList', 'onToggleStatus'],
        ['ParametrosForm', 'onSave'],
        ['SystemUserRestService', 'store'],
        ['SystemUserRestService', 'loadAll'],
        ['SystemUserGroupRestService', 'store'],
        ['VendasJbRestService', 'relVendasJb'],
        ['VendasJbRestService', 'getNsu'],
        ['VendasJbRestService', 'pegarDetalhesVendas'],
        ['ApplicationAuthenticationRestService', 'getToken'],
        ['ModalidadeRestService', 'jogoDesligado'],
        ['BilheteRestService', 'naoExiste'],
        ['TTransaction', 'open'],
        ['', ''],
        ['bilheterestservice', 'registrar'],
    ];
    foreach ($recusados as [$classe, $metodo]) {
        assertTrue(!RestEndpoints::permitido($classe, $metodo), "{$classe}::{$metodo} deveria ser recusado");
    }
});

test('REST allowlist: todo endpoint permitido existe de fato como método público estático', function () {
    foreach (RestEndpoints::MAPA as $classe => $metodos) {
        $arquivo = $classe === 'ApplicationAuthenticationRestService'
            ? __DIR__ . '/../app/service/auth/ApplicationAuthenticationRestService.php'
            : __DIR__ . "/../app/service/rest/{$classe}.php";
        $fonte = file_get_contents($arquivo);
        assertTrue($fonte !== false, "arquivo de {$classe}");
        foreach ($metodos as $metodo) {
            assertTrue(
                (bool) preg_match('/public\s+static\s+function\s+' . preg_quote($metodo, '/') . '\s*\(/', $fonte),
                "{$classe}::{$metodo} não é public static"
            );
        }
    }
});

test('rest.php consulta a allowlist antes de executar', function () {
    $content = file_get_contents(__DIR__ . '/../rest.php');
    assertContainsText('RestEndpoints::permitido($class, $method)', $content);
    assertTrue(strpos($content, 'class_exists($class) && method_exists($class, $method)') === false, 'rest.php não pode executar qualquer classe existente');
});

test('rest.php: recusa de negócio é 422 com a mensagem; erro técnico é 500 genérico sem debug', function () {
    $content = file_get_contents(__DIR__ . '/../rest.php');
    assertContainsText("catch (BusinessException \$e)", $content);
    assertContainsText('http_response_code(422)', $content);
    assertContainsText("\$debug ? \$e->getMessage() : 'Erro interno'", $content);
});
