<?php

declare(strict_types=1);

/** Carrega application.php com o ambiente dado (null = variável ausente) e restaura tudo depois. */
function configCom(array $env): array
{
    $antes = [];
    foreach (['APP_ENV', 'APP_SEED', 'REST_KEY', 'CORS_ALLOWED_ORIGINS'] as $nome) {
        $antes[$nome] = getenv($nome);
        $valor = $env[$nome] ?? null;
        putenv($valor === null ? $nome : "{$nome}={$valor}");
    }
    $exibe = ini_get('display_errors');
    try {
        $config = require __DIR__ . '/../app/config/application.php';
        $config['_display_errors'] = ini_get('display_errors');
        return $config;
    } finally {
        ini_set('display_errors', (string) $exibe);
        foreach ($antes as $nome => $valor) {
            putenv($valor === false ? $nome : "{$nome}={$valor}");
        }
    }
}

const SEGREDOS_TESTE = ['APP_SEED' => 'seed-x', 'REST_KEY' => 'rest-x'];

test('config: segredo ausente ou vazio impede a inicialização, em qualquer ambiente', function () {
    foreach ([null, 'production', 'development'] as $ambiente) {
        assertThrows(fn () => configCom(['APP_ENV' => $ambiente, 'REST_KEY' => 'x']), 'APP_SEED');
        assertThrows(fn () => configCom(['APP_ENV' => $ambiente, 'APP_SEED' => 'x']), 'REST_KEY');
        assertThrows(fn () => configCom(['APP_ENV' => $ambiente, 'APP_SEED' => ' ', 'REST_KEY' => 'x']), 'APP_SEED');
    }
});

test('config: sem APP_ENV (ou valor desconhecido) vale produção', function () {
    foreach ([null, 'production', 'homologacao', 'Development'] as $ambiente) {
        $c = configCom(SEGREDOS_TESTE + ['APP_ENV' => $ambiente]);
        assertSameValue('0', $c['general']['debug']);
        assertSameValue('0', $c['_display_errors']);
        assertSameValue([], $c['security']['cors_allowed_origins']);
        assertSameValue('seed-x', $c['general']['seed']);
        assertSameValue('rest-x', $c['general']['rest_key']);
    }
});

test('config: produção lista origens e ignora o curinga', function () {
    $c = configCom(SEGREDOS_TESTE + ['CORS_ALLOWED_ORIGINS' => ' https://a.example, *,https://b.example,']);
    assertSameValue(['https://a.example', 'https://b.example'], $c['security']['cors_allowed_origins']);
});

test('config: development liga debug e libera CORS', function () {
    $c = configCom(SEGREDOS_TESTE + ['APP_ENV' => 'development']);
    assertSameValue('1', $c['general']['debug']);
    assertSameValue(['*'], $c['security']['cors_allowed_origins']);
});

test('config: cadastro anônimo desligado e fora das classes públicas', function () {
    $c = configCom(SEGREDOS_TESTE);
    assertSameValue('0', $c['permission']['user_register']);
    assertTrue(!in_array('SystemRegistrationForm', $c['permission']['public_classes'], true));
});

test('config: telas de diagnóstico não exibem variáveis de ambiente', function () {
    foreach (['SystemPHPInfoView', 'SystemModulesCheckView'] as $tela) {
        $fonte = (string) file_get_contents(__DIR__ . "/../app/control/admin/{$tela}.php");
        assertContainsText('phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES)', $fonte, $tela);
        assertTrue(strpos($fonte, 'phpinfo()') === false, $tela);
    }
});
