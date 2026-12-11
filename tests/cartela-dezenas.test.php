<?php

declare(strict_types=1);

/**
 * Cartela de Quininha/Seninha/Lotinha: o vendedor marca exatamente "Qtd Números" dezenas
 * (cad_modalidade.multiplicador) entre 01 e o tamanho da cartela (qtd_dezenas_grade).
 */

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/CartelaDezenas.php';

test('CartelaDezenas: aceita a quantidade exata e devolve em ordem', function () {
    assertSameValue(['03', '17', '80'], CartelaDezenas::validar(['80', '03', '17'], 3, 80));
});

test('CartelaDezenas: recusa quantidade diferente da modalidade', function () {
    assertThrows(fn () => CartelaDezenas::validar(['01', '02'], 3, 80), 'Marque exatamente 3 dezenas');
    assertThrows(fn () => CartelaDezenas::validar(['01', '02', '03', '04'], 3, 80), 'Marque exatamente 3 dezenas');
});

test('CartelaDezenas: recusa dezena sem 2 dígitos', function () {
    assertThrows(fn () => CartelaDezenas::validar(['1', '02', '03'], 3, 80), 'Dezena inválida: 1');
    assertThrows(fn () => CartelaDezenas::validar([' 01', '02', '03'], 3, 80), 'Dezena inválida');
    assertThrows(fn () => CartelaDezenas::validar([1, '02', '03'], 3, 80), 'Dezena inválida');
    // PCRE: `$` aceita quebra de linha no fim; a trigger nunca casaria "05\n" com "05".
    assertThrows(fn () => CartelaDezenas::validar(["05\n", '02', '03'], 3, 80), 'Dezena inválida');
});

test('CartelaDezenas: recusa 00 e acima da cartela', function () {
    assertThrows(fn () => CartelaDezenas::validar(['00', '02', '03'], 3, 80), 'fora da cartela (01 a 80)');
    assertThrows(fn () => CartelaDezenas::validar(['26', '02', '03'], 3, 25), 'fora da cartela (01 a 25)');
});

test('CartelaDezenas: recusa repetida', function () {
    assertThrows(fn () => CartelaDezenas::validar(['02', '02', '03'], 3, 80), 'Dezena repetida: 02');
});

test('CartelaDezenas: identifica os jogos de dezenas', function () {
    assertTrue(CartelaDezenas::eh('QUI') && CartelaDezenas::eh(' sen ') && CartelaDezenas::eh('LOT'), 'QUI/SEN/LOT');
    assertTrue(!CartelaDezenas::eh('M') && !CartelaDezenas::eh('BIL'), 'M e BIL não são cartela');
});

test('CartelaDezenas: colocações apuradas pela trigger', function () {
    assertSameValue(3, CartelaDezenas::colocacaoFinal('QUI'));
    assertSameValue(3, CartelaDezenas::colocacaoFinal('SEN'));
    assertSameValue(1, CartelaDezenas::colocacaoFinal('LOT'));
});

test('CartelaDezenas: mínimo de dezenas é o menor acerto premiado', function () {
    assertSameValue(3, CartelaDezenas::minimoDezenas('QUI'));
    assertSameValue(4, CartelaDezenas::minimoDezenas(' sen '));
    assertSameValue(15, CartelaDezenas::minimoDezenas('LOT'));
});
