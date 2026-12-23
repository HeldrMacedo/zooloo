<?php

declare(strict_types=1);

use Adianti\Registry\TSession;
use Adianti\Wrapper\BootstrapFormBuilder;

test('resultadoList: lista apenas resultados de extrações com filtro_banca = 1 e popula combo só com banca 1', function () {
    $pdo = fx_pdo();
    $prefixo = 'TESTE-RESLIST-' . uniqid();
    $extracaoIds = [];

    try {
        foreach ([1, 2, 3, 4] as $banca) {
            $extracaoIds[$banca] = fx_criar_extracao($pdo, [
                'filtro_banca' => $banca,
                'descricao'    => "{$prefixo}-BANCA-{$banca}",
            ]);

            $stmt = $pdo->prepare(
                "INSERT INTO mov_sorteio (extracao_id, data_sorteio, hora_sorteio, sorteio_numero, situacao)
                 VALUES (?, '2099-12-31', '23:59:00', 1, 'A'),
                        (?, ?, '23:59:00', 2, 'A')"
            );
            $stmt->execute([$extracaoIds[$banca], $extracaoIds[$banca], fx_hoje()]);
        }

        $sorteios = [];
        foreach ([1, 2, 3, 4] as $banca) {
            $stmt = $pdo->prepare("SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = ? AND data_sorteio = '2099-12-31'");
            $stmt->execute([$extracaoIds[$banca]]);
            $sorteios[$banca] = (int) $stmt->fetchColumn();
        }

        TSession::setValue('MovSorteio_filter_data', null);
        TSession::setValue('ResultadoList_filter_data', null);
        TSession::setValue('MovSorteio_filter_0', null);
        TSession::setValue('MovSorteio_filter_1', null);

        $page = new ResultadoList();
        $objects = $page->onReload();

        $retornados = array_map(fn ($o) => (int) $o->sorteio_id, $objects ?: []);
        assertTrue(in_array($sorteios[1], $retornados, true), 'sorteio com filtro_banca = 1 deveria ser listado');

        foreach ([2, 3, 4] as $banca) {
            assertTrue(!in_array($sorteios[$banca], $retornados, true), "sorteio com filtro_banca = {$banca} não deveria ser listado");
        }

        $ref = new ReflectionProperty(ResultadoList::class, 'form');
        /** @var BootstrapFormBuilder $form */
        $form = $ref->getValue($page);
        $comboItems = $form->getField('extracao_id')->getItems();

        assertTrue(array_key_exists($extracaoIds[1], $comboItems), 'extração filtro_banca = 1 deveria estar no combo');
        foreach ([2, 3, 4] as $banca) {
            assertTrue(!array_key_exists($extracaoIds[$banca], $comboItems), "extração filtro_banca = {$banca} não deveria estar no combo");
        }
    } finally {
        foreach ($extracaoIds as $id) {
            fx_limpar_extracao($pdo, $id);
        }
    }
});

test('resultadoList: o combo vira o dia à meia-noite de Brasília, não às 21h (banco em UTC)', function () {
    $pdo = fx_pdo();
    $extracoes = [];
    try {
        foreach (['2030-01-31', '2030-02-01'] as $data) {
            $extracoes[$data] = fx_criar_extracao($pdo, ['filtro_banca' => 1]);
            $pdo->prepare("INSERT INTO mov_sorteio (extracao_id, data_sorteio, hora_sorteio, sorteio_numero, situacao) VALUES (?, ?, '23:59:59', 1, 'A')")
                ->execute([$extracoes[$data], $data]);
        }
        fx_com_relogio($pdo, function (callable $acertar) use ($extracoes) {
            $horas = [
                '2030-01-31 20:59:00' => '2030-01-31',
                '2030-01-31 21:01:00' => '2030-01-31',
                '2030-01-31 23:59:00' => '2030-01-31',
                '2030-02-01 00:01:00' => '2030-02-01',
            ];
            foreach ($horas as $agora => $dia) {
                $acertar($agora);
                $form = (new ReflectionProperty(ResultadoList::class, 'form'))->getValue(new ResultadoList());
                $combo = $form->getField('extracao_id')->getItems();
                foreach ($extracoes as $data => $id) {
                    assertSameValue($data === $dia, array_key_exists($id, $combo), "às {$agora}, sorteio de {$data}");
                }
            }
        });
    } finally {
        foreach ($extracoes as $id) {
            fx_limpar_extracao($pdo, $id);
        }
    }
});

test('resultadoList: sorteio instantâneo aparece na lista e a extração no combo; resultado não pode ser alterado', function () {
    $pdo = fx_pdo();
    [$extracaoId, $criou] = ji_extracao($pdo);
    $sorteioId = 0;
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO mov_sorteio (extracao_id, data_sorteio, hora_sorteio, sorteio_numero, situacao, numeros_sorteados)
             VALUES (?, ?, '10:00:00', (SELECT COALESCE(MAX(sorteio_numero), 0) + 1 FROM mov_sorteio WHERE extracao_id = ?),
                     'F', '1234,5678,9012,3456,7890') RETURNING sorteio_id"
        );
        $stmt->execute([$extracaoId, fx_hoje(), $extracaoId]);
        $sorteioId = (int) $stmt->fetchColumn();

        TSession::setValue('MovSorteio_filter_data', null);
        TSession::setValue('ResultadoList_filter_data', null);
        TSession::setValue('MovSorteio_filter_0', null);
        TSession::setValue('MovSorteio_filter_1', null);

        $page = new ResultadoList();
        $retornados = array_map(fn ($o) => (int) $o->sorteio_id, $page->onReload() ?: []);
        assertTrue(in_array($sorteioId, $retornados, true), 'sorteio instantâneo deveria aparecer na lista');

        $form = (new ReflectionProperty(ResultadoList::class, 'form'))->getValue($page);
        assertTrue(array_key_exists($extracaoId, $form->getField('extracao_id')->getItems()), 'extração instantânea fora do combo');

        // Mesmo reaberto à força, o resultado do instantâneo não muda pelo painel.
        $pdo->exec("UPDATE mov_sorteio SET situacao = 'A' WHERE sorteio_id = {$sorteioId}");
        ob_start();
        try {
            (new ResultadoForm())->onConfirmClear(['sorteio_id' => $sorteioId]);
            (new ResultadoForm())->onConfirmCloseDraw(['sorteio_id' => $sorteioId]);
        } finally {
            $saida = (string) ob_get_clean();
        }
        assertContainsText('Resultado do sorteio instantâneo não pode ser alterado.', $saida);
        $numeros = $pdo->query("SELECT numeros_sorteados FROM mov_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn();
        assertSameValue('1234,5678,9012,3456,7890', $numeros);
        $situacao = $pdo->query("SELECT situacao FROM mov_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn();
        assertSameValue('A', $situacao);
    } finally {
        if ($sorteioId) {
            $pdo->exec("DELETE FROM mov_sorteio WHERE sorteio_id = {$sorteioId}");
        }
        if ($criou) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
    }
});
