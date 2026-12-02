<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/AppVersao.php';
require_once __DIR__ . '/integration/fixtures.php';

test('app versão: lerHeader aceita versionCode inteiro, em qualquer caixa do nome', function () {
    assertSameValue(12, AppVersao::lerHeader(['X-App-Version' => '12']));
    assertSameValue(7, AppVersao::lerHeader(['x-app-version' => '7']));
    assertSameValue(3, AppVersao::lerHeader(['X-APP-VERSION' => ' 3 ']));
});

test('app versão: lerHeader trata ausente ou lixo como null', function () {
    assertSameValue(null, AppVersao::lerHeader([]));
    foreach (['', 'abc', '-1', '1.0.0', '0', '12a'] as $valor) {
        assertSameValue(null, AppVersao::lerHeader(['X-App-Version' => $valor]), "valor '{$valor}'");
    }
});

test('app versão: sem mínima configurada não bloqueia nada', function () {
    AppVersao::verificar(null, null);
    AppVersao::verificar(1, null);
    assertTrue(true);
});

test('app versão: igual ou acima da mínima passa', function () {
    AppVersao::verificar(5, 5);
    AppVersao::verificar(6, 5);
    assertTrue(true);
});

test('app versão: abaixo da mínima ou sem header recusa com BusinessException', function () {
    foreach ([4, null] as $instalada) {
        $e = null;
        try {
            AppVersao::verificar($instalada, 5);
        } catch (Throwable $t) {
            $e = $t;
        }
        assertTrue($e instanceof BusinessException, 'BusinessException para ' . var_export($instalada, true));
        assertSameValue(AppVersao::MENSAGEM_DESATUALIZADA, $e->getMessage());
    }
});

test('app versão: config com cfg_parametros vazio devolve tudo null', function () {
    $pdo = fx_pdo();
    // cfg_parametros já existe e está vazio no banco teste
    $cfg = AppVersao::config($pdo);
    assertSameValue(null, $cfg['versao_minima']);
    assertSameValue(null, $cfg['versao_atual']);
    assertSameValue(null, $cfg['url_apk']);
});

test('app versão: config lê valores de cfg_parametros', function () {
    $pdo = fx_pdo();
    $pdo->prepare('DELETE FROM cfg_parametros')->execute();
    $pdo->prepare(
        'INSERT INTO cfg_parametros (parametros_id, nome_banca, app_versao_minima, app_versao_atual, app_url_apk)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([1, 'TESTE', 10, 15, 'https://example.com/app.apk']);

    $cfg = AppVersao::config($pdo);
    assertSameValue(10, $cfg['versao_minima']);
    assertSameValue(15, $cfg['versao_atual']);
    assertSameValue('https://example.com/app.apk', $cfg['url_apk']);

    // cleanup
    $pdo->prepare('DELETE FROM cfg_parametros')->execute();
});

test('app versão: config trata url_apk vazia como null', function () {
    $pdo = fx_pdo();
    $pdo->prepare('DELETE FROM cfg_parametros')->execute();
    $pdo->prepare(
        'INSERT INTO cfg_parametros (parametros_id, nome_banca, app_versao_minima, app_versao_atual, app_url_apk)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([1, 'TESTE', 10, 15, '   ']);

    $cfg = AppVersao::config($pdo);
    assertSameValue(null, $cfg['url_apk']);

    // cleanup
    $pdo->prepare('DELETE FROM cfg_parametros')->execute();
});

test('app versão: exigirMinima lê config e verifica', function () {
    $pdo = fx_pdo();
    $pdo->prepare('DELETE FROM cfg_parametros')->execute();
    $pdo->prepare(
        'INSERT INTO cfg_parametros (parametros_id, nome_banca, app_versao_minima, app_versao_atual, app_url_apk)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([1, 'TESTE', 10, 15, 'https://example.com/app.apk']);

    // version ok
    AppVersao::exigirMinima($pdo, 10);
    assertTrue(true);

    // version below minimum
    $e = null;
    try {
        AppVersao::exigirMinima($pdo, 9);
    } catch (Throwable $t) {
        $e = $t;
    }
    assertTrue($e instanceof BusinessException);
    assertSameValue(AppVersao::MENSAGEM_DESATUALIZADA, $e->getMessage());

    // cleanup
    $pdo->prepare('DELETE FROM cfg_parametros')->execute();
});
