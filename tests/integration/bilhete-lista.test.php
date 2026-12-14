<?php

declare(strict_types=1);

function bl_premiados(): array
{
    return BilheteRestService::lista([
        '_auth' => ['id' => fx_vendedor(fx_pdo())['usuario_id']], 'situacao' => 'premiados', 'por_pagina' => 50,
    ]);
}

test('lista: situacao=premiados traz só premiado não cancelado e conta só ele', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $antes = bl_premiados()['total'];
        $premiado  = fd_vender($pdo, $sorteioId)['jb_id'];
        $perdedor  = fd_vender($pdo, $sorteioId)['jb_id'];
        $cancelado = fd_vender($pdo, $sorteioId)['jb_id'];
        $pdo->exec("UPDATE mov_jb_sorteio SET sorteado = 'S', sorteado_valor = 10 WHERE jb_id IN ({$premiado}, {$cancelado})");
        $pdo->exec("UPDATE mov_jb SET cancelado = 'S' WHERE jb_id = {$cancelado}");

        $r = bl_premiados();
        $ids = array_column($r['bilhetes'], 'jb_id');
        assertSameValue($antes + 1, $r['total']);
        assertTrue(in_array($premiado, $ids, true), 'premiado na lista');
        assertTrue(!in_array($perdedor, $ids, true), 'não premiado fora');
        assertTrue(!in_array($cancelado, $ids, true), 'premiado cancelado fora');
    });
});
