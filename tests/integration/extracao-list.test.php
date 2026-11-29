<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

test('extracaoList: lista apenas extrações com filtro_banca = 1', function () {
    $pdo = fx_pdo();
    $prefixo = 'TESTE-EXTLIST-' . uniqid();
    $ids = [];

    try {
        foreach ([1, 2, 3, 4] as $banca) {
            $ids[$banca] = fx_criar_extracao($pdo, [
                'filtro_banca' => $banca,
                'descricao'    => "{$prefixo}-BANCA-{$banca}",
            ]);
        }

        TSession::setValue('Extracao_filter_data', null);
        TSession::setValue('ExtracaoList_filter_data', null);
        TSession::setValue('ExtracaoList_limit', 1000);
        TSession::setValue('Extracao_filter_0', null);
        TSession::setValue('Extracao_filter_1', null);

        $page = new ExtracaoList();
        $objects = $page->onReload();

        $retornados = array_map(fn ($o) => (int) $o->extracao_id, $objects ?: []);
        assertTrue(in_array($ids[1], $retornados, true), 'extração com filtro_banca = 1 deveria ser listada');

        foreach ([2, 3, 4] as $banca) {
            assertTrue(!in_array($ids[$banca], $retornados, true), "extração com filtro_banca = {$banca} não deveria ser listada");
        }
    } finally {
        TSession::setValue('ExtracaoList_limit', null);
        foreach ($ids as $id) {
            fx_limpar_extracao($pdo, $id);
        }
    }
});
