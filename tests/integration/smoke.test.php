<?php

declare(strict_types=1);

test('integração: conecta no banco teste', function () {
    $pdo = fx_pdo();
    assertSameValue('teste', $pdo->query('SELECT current_database()')->fetchColumn());

    $vendedor = fx_vendedor($pdo);
    assertTrue($vendedor['area_id'] > 0, 'fx_vendedor deve devolver area_id > 0');
    assertTrue($vendedor['usuario_id'] > 0, 'fx_vendedor deve devolver usuario_id > 0');
});
