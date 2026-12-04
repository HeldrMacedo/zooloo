<?php

declare(strict_types=1);

/**
 * Regra de valor_palpites/total_sorteio conferida contra o banco legado (jb).
 * valor_palpites é o valor de UMA aposta (palpite expandido) em UMA colocação; as triggers
 * de previsão e de pagamento fazem multiplicador × valor_palpites.
 */

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/lib/util/Dinheiro.php';
require_once __DIR__ . '/../app/service/jb/CartelaDezenas.php';
require_once __DIR__ . '/../app/service/jb/ApostaValorCalculator.php';

test('ApostaValorCalculator: Milhar 1 palpite 1º prêmio', function () {
    $r = ApostaValorCalculator::calcular('M', 1, ['1762'], 1, 1, 1.00, true);
    assertSameValue(1.00, $r['total_sorteio']);
    assertSameValue(1.00, $r['valor_palpites']);
});

test('ApostaValorCalculator: Milhar rateado 1º ao 5º divide pelas colocações (NSU 3, item 5)', function () {
    $r = ApostaValorCalculator::calcular('M', 1, ['1421', '8763'], 1, 5, 1.00, true);
    assertSameValue(2.00, $r['total_sorteio']);
    assertSameValue(0.20, $r['valor_palpites']);
});

test('ApostaValorCalculator: Milhar por cada 1º ao 5º cobra cada colocação', function () {
    $r = ApostaValorCalculator::calcular('M', 1, ['1421', '8763'], 1, 5, 1.00, false);
    assertSameValue(10.00, $r['total_sorteio']);
    assertSameValue(1.00, $r['valor_palpites']);
});

test('ApostaValorCalculator: Milhar e Centena gera 2 apostas por palpite', function () {
    // legado: 5 palpites, 1º ao 5º, total 3,00 -> valor_palpites 0,06
    $r = ApostaValorCalculator::calcular('MC', 1, ['6688', '8866', '2900', '3188', '8831'], 1, 5, 0.60, true);
    assertSameValue(3.00, $r['total_sorteio']);
    assertSameValue(0.06, $r['valor_palpites']);
});

test('ApostaValorCalculator: Milhar Invertida expande permutações distintas', function () {
    // legado: 8604 -> 24 permutações, total 10,00 -> 0,42
    $r = ApostaValorCalculator::calcular('MI', 1, ['8604'], 1, 1, 10.00, true);
    assertSameValue(24, $r['apostas']);
    assertSameValue(0.42, $r['valor_palpites']);
});

test('ApostaValorCalculator: Milhar e Centena Invertida soma milhar e centena invertidas', function () {
    // legado: 9378 -> 48 apostas, 1º ao 5º, total 24,00 -> 0,10
    $r = ApostaValorCalculator::calcular('MCI', 1, ['9378'], 1, 5, 24.00, true);
    assertSameValue(48, $r['apostas']);
    assertSameValue(0.10, $r['valor_palpites']);

    // legado: 8831,2900,6688 -> 60 apostas (dígitos repetidos geram menos permutações)
    $r = ApostaValorCalculator::calcular('MCI', 1, ['8831', '2900', '6688'], 1, 1, 10.00 / 3, true);
    assertSameValue(60, $r['apostas']);
    assertSameValue(0.17, $r['valor_palpites']);
});

test('ApostaValorCalculator: Duque/Terno não multiplicam nem dividem pelas colocações', function () {
    // legado: terno de grupo 1/5, 2 palpites, total 2,00 -> 1,00
    $r = ApostaValorCalculator::calcular('TG1/5', 3, ['06x22x10', '14x17x24'], 1, 5, 1.00, false);
    assertSameValue(2.00, $r['total_sorteio']);
    assertSameValue(1.00, $r['valor_palpites']);
});

test('ApostaValorCalculator: cartela de Quininha/Seninha/Lotinha é uma aposta só', function () {
    // A trigger grava a cartela inteira em um registro de mov_jb_sort_palpite: prêmio = cotação × valor.
    $dezenas = ['01', '05', '09', '13', '22', '31', '40', '44', '51', '60', '66', '71', '80'];
    foreach (['QUI', 'SEN', 'LOT'] as $sigla) {
        $r = ApostaValorCalculator::calcular($sigla, 1, $dezenas, 1, 3, 2.00, true);
        assertSameValue(2.00, $r['total_sorteio'], $sigla);
        assertSameValue(2.00, $r['valor_palpites'], $sigla);
        assertSameValue(1, $r['apostas'], $sigla);
    }
});

test('ApostaValorCalculator: Bilhetinho cobra o valor por palpite', function () {
    $r = ApostaValorCalculator::calcular('BIL', 1, ['123', '456'], 1, 1, 1.50, true);
    assertSameValue(3.00, $r['total_sorteio']);
    assertSameValue(1.50, $r['valor_palpites']);
});

test('ApostaValorCalculator: Milhar Centena Dezena gera 3 apostas por palpite', function () {
    $r = ApostaValorCalculator::calcular('MCD', 1, ['1234'], 1, 1, 3.00, true);
    assertSameValue(3, $r['apostas']);
    assertSameValue(1.00, $r['valor_palpites']);
});

test('BilheteRestService::registrar grava valor_palpites calculado, não o valor digitado', function () {
    $code = (string) file_get_contents(dirname(__DIR__) . '/app/service/rest/BilheteRestService.php');

    assertTrue(strpos($code, 'ApostaValorCalculator::calcular(') !== false, 'registrar deve usar ApostaValorCalculator');
    assertTrue(strpos($code, "\$jbSorteio->valor_palpites     = \$mod['valor_palpites']") !== false, 'valor_palpites deve vir da calculadora');
    assertTrue(strpos($code, "\$jogo['rateado']") !== false, 'registrar deve aceitar o campo rateado');
});

test('ApostaValorCalculator: aceita valor em string sem passar por float', function () {
    $r = ApostaValorCalculator::calcular('M', 1, ['1234', '5678', '9012'], 1, 1, '0.10', true);
    assertSameValue(0.30, $r['total_sorteio']);
    assertSameValue(0.10, $r['valor_palpites']);

    // Mesmo caso do MCI rateado (10,00 / 3), vindo como string com fração de centavo
    $r = ApostaValorCalculator::calcular('MCI', 1, ['8831', '2900', '6688'], 1, 1, '3.3333333333', true);
    assertSameValue(10.00, $r['total_sorteio']);
    assertSameValue(0.17, $r['valor_palpites']);
});

test('ApostaValorCalculator: Bilhetinho e cartela aceitam valor em string', function () {
    $r = ApostaValorCalculator::calcular('BIL', 1, ['12', '34', '56'], 1, 1, '0.10', true);
    assertSameValue(0.30, $r['total_sorteio']);
    assertSameValue(0.10, $r['valor_palpites']);
});
