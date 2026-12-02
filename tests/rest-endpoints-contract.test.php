<?php

declare(strict_types=1);

test('rest.php mantém bypass de autorização apenas para login', function () {
    $content = file_get_contents(__DIR__ . '/../rest.php');
    assertTrue($content !== false, 'Não foi possível ler rest.php');
    assertContainsText("ApplicationAuthenticationRestService' && \$method === 'login", $content);
    // Sem Authorization agora responde 401 com envelope JSON (antes lançava Exception → 500).
    assertContainsText("'data' => 'Authorization required'", $content);
    assertContainsText('http_response_code(401)', $content);
    assertContainsText("\$request['_auth'] = \$validation['user'];", $content);
    assertContainsText("unset(\$request['_auth'], \$request['_app_versao']);", $content, '_auth do corpo da requisição deve ser descartado');
});

test('rest.php: info de versão é público e X-App-Version só vem do header', function () {
    $content = file_get_contents(__DIR__ . '/../rest.php');
    assertContainsText("\$class === 'AppVersaoRestService' && \$method === 'info'", $content);
    assertContainsText("\$request['_app_versao'] = AppVersao::lerHeader(\$headers);", $content);
    assertContainsText("unset(\$request['_auth'], \$request['_app_versao']);", $content, '_app_versao do corpo deve ser descartado');
    assertContainsText('X-App-Version', $content, 'CORS Allow-Headers');
});

test('test-login-api.php cobre fluxo completo de autenticação', function () {
    $content = file_get_contents(__DIR__ . '/../test-login-api.php');
    assertTrue($content !== false, 'Não foi possível ler test-login-api.php');
    assertContainsText("'method' => 'login'", $content);
    assertContainsText("'method' => 'validateToken'", $content);
    assertContainsText("'method' => 'refreshToken'", $content);
    assertContainsText("'method' => 'logout'", $content);
});
