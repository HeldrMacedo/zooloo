<?php

declare(strict_types=1);

/**
 * Versão mínima do app: `info` público e recusa da venda abaixo da mínima.
 * O banco `teste` pode não ter linha em cfg_parametros: o helper cria e remove.
 */

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/../../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../../app/service/jb/AppVersao.php';

/** Roda $fn com cfg_parametros configurado; restaura o estado anterior no fim. */
function av_com_config(?int $minima, ?int $atual, ?string $url, callable $fn): void
{
    $pdo = fx_pdo();
    $id = $pdo->query('SELECT parametros_id FROM cfg_parametros ORDER BY parametros_id LIMIT 1')->fetchColumn();
    $criou = false;
    if ($id === false) {
        $id = (int) $pdo->query("INSERT INTO cfg_parametros (nome_banca) VALUES ('Teste app versão') RETURNING parametros_id")->fetchColumn();
        $criou = true;
    }
    $antes = $pdo->query("SELECT app_versao_minima, app_versao_atual, app_url_apk FROM cfg_parametros WHERE parametros_id = {$id}")->fetch(PDO::FETCH_ASSOC);
    $upd = $pdo->prepare('UPDATE cfg_parametros SET app_versao_minima = ?, app_versao_atual = ?, app_url_apk = ? WHERE parametros_id = ?');
    try {
        $upd->execute([$minima, $atual, $url, $id]);
        $fn();
    } finally {
        if ($criou) {
            $pdo->exec("DELETE FROM cfg_parametros WHERE parametros_id = {$id}");
        } else {
            $upd->execute([$antes['app_versao_minima'], $antes['app_versao_atual'], $antes['app_url_apk'], $id]);
        }
    }
}

test('app versão: config lê valores de cfg_parametros', function () {
    av_com_config(10, 15, 'https://example.com/app.apk', function () {
        $pdo = fx_pdo();
        $cfg = AppVersao::config($pdo);
        assertSameValue(10, $cfg['versao_minima']);
        assertSameValue(15, $cfg['versao_atual']);
        assertSameValue('https://example.com/app.apk', $cfg['url_apk']);
    });
});

test('app versão: config trata url_apk vazia como null', function () {
    av_com_config(10, 15, '   ', function () {
        $pdo = fx_pdo();
        $cfg = AppVersao::config($pdo);
        assertSameValue(null, $cfg['url_apk']);
    });
});

test('app versão: config com cfg_parametros vazio devolve tudo null', function () {
    av_com_config(null, null, null, function () {
        $pdo = fx_pdo();
        $cfg = AppVersao::config($pdo);
        assertSameValue(null, $cfg['versao_minima']);
        assertSameValue(null, $cfg['versao_atual']);
        assertSameValue(null, $cfg['url_apk']);
    });
});

test('app versão: exigirMinima lê config e permite versão ok', function () {
    av_com_config(10, 15, 'https://example.com/app.apk', function () {
        $pdo = fx_pdo();
        AppVersao::exigirMinima($pdo, 10);
        assertTrue(true);
    });
});

test('app versão: exigirMinima lê config e recusa abaixo da mínima', function () {
    av_com_config(10, 15, 'https://example.com/app.apk', function () {
        $pdo = fx_pdo();
        $e = null;
        try {
            AppVersao::exigirMinima($pdo, 9);
        } catch (Throwable $t) {
            $e = $t;
        }
        assertTrue($e instanceof BusinessException);
        assertSameValue(AppVersao::MENSAGEM_DESATUALIZADA, $e->getMessage());
    });
});
