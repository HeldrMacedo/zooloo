<?php

declare(strict_types=1);

/**
 * Valor do lançamento de coleta: até 2 casas, sem tolerância de float (ADR-001).
 */

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/lib/util/Dinheiro.php';
require_once __DIR__ . '/../app/service/jb/Coleta.php';

function coleta_lote($valor): array
{
    return [['chave' => 'k1', 'tipo' => 'coleta', 'valor' => $valor, 'vendedor_id' => 1]];
}

test('Coleta: validarLote aceita valor com até 2 casas', function () {
    assertSameValue(0.3, Coleta::validarLote(coleta_lote(0.1 + 0.2))[0]['valor']);
    assertSameValue(1.5, Coleta::validarLote(coleta_lote('1.50'))[0]['valor']);
    assertSameValue(9999999.99, Coleta::validarLote(coleta_lote('9999999.99'))[0]['valor']);
});

test('Coleta: validarLote recusa fração de centavo, vírgula, zero e acima do máximo', function () {
    foreach (['10.005', '1,50', '0', '-1', '10000000.00', 'abc', ''] as $valor) {
        assertThrows(fn () => Coleta::validarLote(coleta_lote($valor)), 'Valor do lançamento 1 inválido');
    }
    assertThrows(fn () => Coleta::validarLote(coleta_lote(null)), 'Valor do lançamento 1 inválido');
});
