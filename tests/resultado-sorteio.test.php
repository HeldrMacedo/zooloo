<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/ResultadoSorteio.php';

test('ResultadoSorteio: grupo pela dezena final, 00 é Vaca (25)', function () {
    assertSameValue(1, ResultadoSorteio::grupo('1201'));
    assertSameValue(1, ResultadoSorteio::grupo('1204'));
    assertSameValue(2, ResultadoSorteio::grupo('1205'));
    assertSameValue(24, ResultadoSorteio::grupo('0996'));
    assertSameValue(25, ResultadoSorteio::grupo('0997'));
    assertSameValue(25, ResultadoSorteio::grupo('4399'));
    assertSameValue(25, ResultadoSorteio::grupo('4300'));
    assertSameValue(25, ResultadoSorteio::grupo('0000'));
});

test('ResultadoSorteio: numeros do JB trazem milhar com 4 dígitos, grupo e bicho', function () {
    $numeros = ResultadoSorteio::numeros('5724, 300,9016', 1);
    assertSameValue([
        ['posicao' => 1, 'numero' => '5724', 'grupo' => 6, 'grupo_descricao' => 'Cabra'],
        ['posicao' => 2, 'numero' => '0300', 'grupo' => 25, 'grupo_descricao' => 'Vaca'],
        ['posicao' => 3, 'numero' => '9016', 'grupo' => 4, 'grupo_descricao' => 'Borboleta'],
    ], $numeros);
});

test('ResultadoSorteio: numeros dos jogos de dezenas não têm grupo', function () {
    assertSameValue([
        ['posicao' => 1, 'numero' => '05', 'grupo' => null, 'grupo_descricao' => null],
        ['posicao' => 2, 'numero' => '80', 'grupo' => null, 'grupo_descricao' => null],
    ], ResultadoSorteio::numeros('5,80', 2));
});

test('ResultadoSorteio: numeros vazio ou nulo devolve lista vazia', function () {
    assertSameValue([], ResultadoSorteio::numeros('', 1));
    assertSameValue([], ResultadoSorteio::numeros(null, 1));
    assertSameValue([], ResultadoSorteio::numeros(' , ', 1));
});

test('ResultadoSorteio: validarData usa hoje sem data e aceita até 30 dias atrás', function () {
    assertSameValue('2026-12-03', ResultadoSorteio::validarData(null, '2026-12-03'));
    assertSameValue('2026-12-03', ResultadoSorteio::validarData('2026-12-03', '2026-12-03'));
    assertSameValue('2026-11-03', ResultadoSorteio::validarData('2026-11-03', '2026-12-03'));
    assertSameValue('2026-11-03', ResultadoSorteio::dataMinima('2026-12-03'));
});

test('ResultadoSorteio: validarData recusa formato, data futura e mais de 30 dias', function () {
    assertThrows(fn () => ResultadoSorteio::validarData('03/12/2026', '2026-12-03'), 'data inválida. Use AAAA-MM-DD');
    assertThrows(fn () => ResultadoSorteio::validarData('2026-02-30', '2026-12-03'), 'data inválida. Use AAAA-MM-DD');
    assertThrows(fn () => ResultadoSorteio::validarData(['x'], '2026-12-03'), 'data inválida. Use AAAA-MM-DD');
    assertThrows(fn () => ResultadoSorteio::validarData('2026-12-04', '2026-12-03'), 'Data não pode ser posterior a hoje');
    assertThrows(fn () => ResultadoSorteio::validarData('2026-11-02', '2026-12-03'), 'Consulta limitada aos últimos 30 dias');
});
