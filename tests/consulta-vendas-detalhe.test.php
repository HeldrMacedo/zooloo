<?php

declare(strict_types=1);

/**
 * Guarda de regressão: vw_vendajb tem uma linha por item (mov_jb_sorteio), então um NSU
 * repete em várias linhas. O detalhe da Consulta de Vendas precisa abrir o item clicado
 * (jb_sorteio_id), não "o primeiro item do NSU" — senão mostra sempre o mesmo palpite.
 */

test('consultaVendasList.onView busca o item por jb_sorteio_id, não por NSU', function () {
    $src = (string) file_get_contents(dirname(__DIR__) . '/app/control/relatorio/ConsultaVendasList.php');

    assertTrue(
        (bool) preg_match('/WHERE\s+jb_sorteio_id\s*=\s*:jb_sorteio_id/', $src),
        'onView deve filtrar vw_vendajb por jb_sorteio_id'
    );
    assertTrue(
        !preg_match('/WHERE\s+nsu\s*=\s*:nsu\s+LIMIT\s+1/', $src),
        'onView não pode pegar o primeiro item do NSU (LIMIT 1)'
    );
    assertTrue(
        (bool) preg_match('/setField\(\s*[\'"]jb_sorteio_id[\'"]\s*\)/', $src),
        'a ação Detalhes deve enviar jb_sorteio_id'
    );
});
