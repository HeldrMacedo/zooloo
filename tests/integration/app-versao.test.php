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

test('app versão: info devolve mínima, atual e URL do painel', function () {
    av_com_config(5, 7, 'https://exemplo/download/zooloo-7.apk', function () {
        $r = AppVersaoRestService::info([]);
        assertSameValue(['versao_minima' => 5, 'versao_atual' => 7, 'url_apk' => 'https://exemplo/download/zooloo-7.apk'], $r);
    });
});

test('app versão: info sem nada configurado devolve nulls', function () {
    av_com_config(null, null, '', function () {
        $r = AppVersaoRestService::info([]);
        assertSameValue(['versao_minima' => null, 'versao_atual' => null, 'url_apk' => null], $r);
    });
});

test('app versão: info propaga e desfaz a transação quando a conexão falha', function () {
    // Cobre o catch/rollback de AppVersaoRestService::info: força a conexão 'permission' a
    // falhar (porta inválida) para garantir que o erro é relançado, não engolido.
    //
    // TTransaction::open() incrementa o contador interno ANTES de abrir a conexão; se a conexão
    // falha, o contador fica vazado (rollback() não desfaz, pois não há conexão no índice). Sem
    // a correção via reflection abaixo, esse vazamento permanece pelo resto da suíte (processo
    // único) e quebra testes não relacionados que dependem do contador voltar ao valor anterior.
    $r = new ReflectionClass(\Adianti\Database\TTransaction::class);
    $counterProp = $r->getProperty('counter');
    $counterProp->setAccessible(true);
    $counterAntes = $counterProp->getValue();

    $orig = \Adianti\Database\TConnection::getDatabaseInfo('permission');
    \Adianti\Database\TConnection::setDatabaseInfo('permission', ['port' => '1'] + $orig);
    try {
        $e = null;
        try {
            AppVersaoRestService::info([]);
        } catch (Throwable $t) {
            $e = $t;
        }
        assertTrue($e instanceof Exception, 'Erro de conexão deve ser relançado');
    } finally {
        \Adianti\Database\TConnection::setDatabaseInfo('permission', $orig);
        $counterProp->setValue(null, $counterAntes);
    }
});

test('app versão: registrar recusa venda abaixo da mínima antes de tocar no bilhete', function () {
    // A recusa vem antes de carregar o vendedor: qualquer usuário serve.
    av_com_config(5, 5, null, function () {
        foreach ([4, null] as $versao) {
            $e = null;
            try {
                BilheteRestService::registrar([
                    '_auth'       => ['id' => 1],
                    '_app_versao' => $versao,
                    'data'        => ['terminal_id' => 1, 'jogos' => [['sorteio_id' => 0]]],
                ]);
            } catch (Throwable $t) {
                $e = $t;
            }
            assertTrue($e instanceof BusinessException, 'BusinessException para ' . var_export($versao, true));
            assertSameValue(AppVersao::MENSAGEM_DESATUALIZADA, $e->getMessage());
        }
    });
});
