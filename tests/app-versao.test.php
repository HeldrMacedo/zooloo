<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/AppVersao.php';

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
