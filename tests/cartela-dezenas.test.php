<?php

declare(strict_types=1);

/**
 * Cartela de Quininha/Seninha/Lotinha: o vendedor marca exatamente "Qtd Números" dezenas
 * (cad_modalidade.multiplicador) entre 01 e o tamanho da cartela (qtd_dezenas_grade).
 */

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/lib/util/Dinheiro.php';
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

/** Acertos que algum par (cartela de $qtd dentro do universo, sorteio de $sorteadas) produz, por força bruta. */
function cartela_acertos_por_enumeracao(int $qtd, int $sorteadas, int $universo): array
{
    $acertos = [];
    $subconjuntos = function (int $tamanho) use ($universo): array {
        $res = [];
        for ($mask = 0; $mask < (1 << $universo); $mask++) {
            if (substr_count(decbin($mask), '1') === $tamanho) {
                $res[] = $mask;
            }
        }
        return $res;
    };
    foreach ($subconjuntos($qtd) as $cartela) {
        foreach ($subconjuntos($sorteadas) as $sorteio) {
            $acertos[substr_count(decbin($cartela & $sorteio), '1')] = true;
        }
    }
    $chaves = array_keys($acertos);
    return [min($chaves), max($chaves)];
}

test('CartelaDezenas: acertos possíveis batem com a enumeração em grades pequenas', function () {
    for ($universo = 1; $universo <= 8; $universo++) {
        for ($sorteadas = 1; $sorteadas <= $universo; $sorteadas++) {
            for ($qtd = 1; $qtd <= $universo; $qtd++) {
                assertSameValue(
                    cartela_acertos_por_enumeracao($qtd, $sorteadas, $universo),
                    CartelaDezenas::acertosPossiveis($qtd, $sorteadas, $universo),
                    "qtd {$qtd}, sorteadas {$sorteadas}, universo {$universo}"
                );
            }
        }
    }
});

test('CartelaDezenas: faixa paga segue a precedência da trigger (quadra zerada cai no terno)', function () {
    // QUI: 5 acertos = 1ª faixa; 4 = 2ª, ou 3ª se a 2ª está zerada; 3 = 3ª.
    assertTrue(CartelaDezenas::pagaComAcertos('QUI', 5, [4000, 120, 15]));
    assertTrue(!CartelaDezenas::pagaComAcertos('QUI', 5, [0, 120, 15]), '1ª zerada não paga');
    assertTrue(CartelaDezenas::pagaComAcertos('QUI', 4, [4000, 0, 15]), '4 acertos caem no terno');
    assertTrue(!CartelaDezenas::pagaComAcertos('QUI', 4, [4000, 0, 0]));
    assertTrue(!CartelaDezenas::pagaComAcertos('QUI', 3, [4000, 120, 0]), 'terno desativado');
    assertTrue(!CartelaDezenas::pagaComAcertos('QUI', 2, [4000, 120, 15]), 'abaixo da última faixa');
    assertTrue(CartelaDezenas::pagaComAcertos('SEN', 4, [0, 0, 5]));
    // Lotinha só tem a 1ª faixa; as demais colunas não contam.
    assertTrue(CartelaDezenas::pagaComAcertos('LOT', 15, [5000, 0, 0]));
    assertTrue(!CartelaDezenas::pagaComAcertos('LOT', 14, [5000, 9, 9]));
    assertTrue(!CartelaDezenas::pagaComAcertos('LOT', 15, [0, 9, 9]));
});

test('CartelaDezenas: faixas — Quininha 3 marcadas sem terno nunca ganha', function () {
    CartelaDezenas::validarFaixas('QUI', 3, 80, [4000, 120, 15]);
    assertThrows(fn () => CartelaDezenas::validarFaixas('QUI', 3, 80, [4000, 120, 0]), 'nunca ganha');
    assertThrows(fn () => CartelaDezenas::validarFaixas('QUI', 3, 80, [4000, 120, null]), 'nunca ganha');
    assertThrows(fn () => CartelaDezenas::validarFaixas('QUI', 13, 80, [0, 0, 0]), 'nunca ganha');
});

test('CartelaDezenas: faixas — grade 6, cinco marcadas, quina e quadra pagas sempre ganha', function () {
    assertThrows(fn () => CartelaDezenas::validarFaixas('QUI', 5, 6, [4000, 120, 0]), 'sempre ganha');
    // Com o terno ativado ainda ganha sempre (4 e 5 acertos); com só o terno, 4 acertos pagam e 5 não.
    assertThrows(fn () => CartelaDezenas::validarFaixas('QUI', 5, 6, [4000, 120, 15]), 'sempre ganha');
    CartelaDezenas::validarFaixas('QUI', 5, 7, [4000, 120, 0]);
    CartelaDezenas::validarFaixas('SEN', 17, 80, [6000, 180, 0]);
});

test('CartelaDezenas: faixas — Lotinha ganha só com 15 acertos', function () {
    CartelaDezenas::validarFaixas('LOT', 17, 25, [5000, null, null]);
    CartelaDezenas::validarFaixas('LOT', 23, 25, [2, null, null]);
    assertThrows(fn () => CartelaDezenas::validarFaixas('LOT', 17, 25, [0, 0, 0]), 'nunca ganha');
    assertThrows(fn () => CartelaDezenas::validarFaixas('LOT', 14, 25, [5000, 0, 0]), 'nunca ganha');
    // Universo 16: com 15 marcadas o sorteio de 15 acerta de 14 a 15, e 15 paga: um sem prêmio existe.
    CartelaDezenas::validarFaixas('LOT', 15, 16, [5000, 0, 0]);
    assertThrows(fn () => CartelaDezenas::validarFaixas('LOT', 16, 16, [5000, 0, 0]), 'sempre ganha');
});

test('CartelaDezenas: faixas — universo menor que o sorteio não sorteia dezenas distintas', function () {
    assertThrows(fn () => CartelaDezenas::validarFaixas('QUI', 3, 4, [4000, 120, 15]), 'não sorteia 5 dezenas distintas');
    assertThrows(fn () => CartelaDezenas::validarFaixas('SEN', 3, 5, [4000, 120, 15]), 'não sorteia 6 dezenas distintas');
    assertThrows(fn () => CartelaDezenas::validarFaixas('LOT', 3, 14, [4000, 0, 0]), 'não sorteia 15 dezenas distintas');
});

test('CartelaDezenas: faixas — configurações do banco de produção continuam válidas', function () {
    foreach ([13, 14, 15, 16, 17, 18, 19, 20, 25, 30, 35, 40, 45] as $qtd) {
        CartelaDezenas::validarFaixas('QUI', $qtd, 80, [1, 1, $qtd <= 16 ? 1 : 0]);
    }
    foreach ([14, 15, 16, 17, 18, 19, 20, 25, 30, 35, 40] as $qtd) {
        CartelaDezenas::validarFaixas('SEN', $qtd, 80, [1, 1, $qtd <= 16 ? 1 : 0]);
    }
    foreach ([17, 18, 19, 20, 21, 22, 23] as $qtd) {
        CartelaDezenas::validarFaixas('LOT', $qtd, 25, [1, null, null]);
    }
});

test('CartelaDezenas: multiplicador que arredonda para 0,00 não paga', function () {
    assertTrue(!CartelaDezenas::pagaComAcertos('QUI', 3, [4000, 120, 0.004]));
    assertTrue(CartelaDezenas::pagaComAcertos('QUI', 3, [4000, 120, 0.01]));
    assertThrows(fn () => CartelaDezenas::validarFaixas('QUI', 3, 80, [4000, 120, '0.001']), 'nunca ganha');
});

test('CartelaDezenas: valorMinimo é o menor valor em que toda faixa ativa paga ao menos um centavo', function () {
    foreach ([
        ['QUI', ['4000.00', '120.00', '15.00'], '0.01'],
        ['QUI', ['12.00', '0.36', '0.00'], '0.02'],
        ['SEN', ['8.00', '0.25', null], '0.02'],
        ['SEN', ['8.00', '0.50', '0.10'], '0.05'],
        ['QUI', ['8.00', '0.01', '0.00'], '0.50'],
        ['LOT', ['2.00', '0.10', '0.10'], '0.01'], // a Lotinha só apura a 1ª
        ['QUI', ['0.00', '0.00', '0.00'], '0.00'],
    ] as [$sigla, $premios, $minimo]) {
        $calculado = CartelaDezenas::valorMinimo($sigla, $premios);
        assertSameValue($minimo, $calculado->paraBanco(), $sigla . json_encode($premios));
        foreach (array_slice($premios, 0, CartelaDezenas::colocacaoFinal($sigla)) as $m) {
            if ((float) $m > 0) {
                assertTrue(Dinheiro::produto($calculado->paraBanco(), $m)->ehPositivo());
            }
        }
    }
});
