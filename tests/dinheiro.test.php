<?php

declare(strict_types=1);

/**
 * Dinheiro: centavos inteiros, sem float na conta. Decisão: ADR-001.
 */

require_once __DIR__ . '/../app/lib/util/Dinheiro.php';

test('Dinheiro: de lê string do PDO, int e float sem perder centavo', function () {
    assertSameValue(1234, Dinheiro::de('12.34')->centavos());
    assertSameValue(1200, Dinheiro::de(12)->centavos());
    assertSameValue(30, Dinheiro::de(0.1 + 0.2)->centavos());
    assertSameValue(-1, Dinheiro::de('-0.01')->centavos());
    assertSameValue(50, Dinheiro::de('.5')->centavos());
    assertSameValue(100000, Dinheiro::de('1e3')->centavos());
});

test('Dinheiro: de arredonda half-up longe do zero, igual ao ROUND do PostgreSQL', function () {
    assertSameValue(101, Dinheiro::de('1.005')->centavos());
    assertSameValue(100, Dinheiro::de('1.0049')->centavos());
    assertSameValue(-1, Dinheiro::de('-0.005')->centavos());
    assertSameValue(268, Dinheiro::de(2.675)->centavos());
});

test('Dinheiro: de trata null e vazio do LEFT JOIN como zero', function () {
    assertTrue(Dinheiro::de(null)->ehZero());
    assertTrue(Dinheiro::de('')->ehZero());
});

test('Dinheiro: de rejeita o que não é número', function () {
    assertThrows(fn () => Dinheiro::de('1,50'), 'Valor monetário inválido');
    assertThrows(fn () => Dinheiro::de('abc'), 'Valor monetário inválido');
    assertThrows(fn () => Dinheiro::de(INF), 'Valor monetário inválido');
});

test('Dinheiro: exato aceita até 2 casas e recusa fração de centavo', function () {
    assertSameValue(150, Dinheiro::exato('1.50')->centavos());
    assertSameValue(30, Dinheiro::exato(0.1 + 0.2)->centavos());
    assertSameValue(700, Dinheiro::exato(7)->centavos());
    assertSameValue(null, Dinheiro::exato('10.005'));
    assertSameValue(null, Dinheiro::exato(10.005));
    assertSameValue(null, Dinheiro::exato('1,50'));
    assertSameValue(null, Dinheiro::exato(null));
    assertSameValue(null, Dinheiro::exato(true));
    assertSameValue(null, Dinheiro::exato(['1']));
});

test('Dinheiro: produto só arredonda no fim', function () {
    // R$ 10,00 / 3 rateado no app, 3 palpites: 3.3333333333 × 3 = 9.9999999999 -> 10.00
    assertSameValue(1000, Dinheiro::produto(10.00 / 3, 3)->centavos());
    assertSameValue(1000, Dinheiro::produto('3.3333333333', 3)->centavos());
    assertSameValue(30, Dinheiro::produto('0.1', 3)->centavos());
    assertSameValue(400000, Dinheiro::produto('1.00', '4000')->centavos());
});

test('Dinheiro: divididoPor arredonda half-up e recusa zero', function () {
    assertSameValue(42, Dinheiro::de('10.00')->divididoPor(24)->centavos());
    assertSameValue(17, Dinheiro::de('10.00')->divididoPor(60)->centavos());
    assertSameValue(-17, Dinheiro::de('-10.00')->divididoPor(60)->centavos());
    assertThrows(fn () => Dinheiro::de('1')->divididoPor(0), 'Divisão');
});

test('Dinheiro: soma, somar e subtrair são exatos', function () {
    $total = Dinheiro::soma(array_map([Dinheiro::class, 'de'], array_fill(0, 1000, '0.10')));
    assertSameValue(10000, $total->centavos());
    assertSameValue(30, Dinheiro::de('0.10')->somar(Dinheiro::de('0.20'))->centavos());
    assertSameValue(-10, Dinheiro::de('0.10')->subtrair(Dinheiro::de('0.20'))->centavos());
    assertTrue(Dinheiro::soma([])->ehZero());
});

test('Dinheiro: comparação', function () {
    $limite = Dinheiro::de('0.30');
    assertSameValue(0, Dinheiro::de(0.1 + 0.2)->comparar($limite));
    assertSameValue(false, Dinheiro::de(0.1 + 0.2)->maiorQue($limite));
    assertSameValue(true, Dinheiro::de('0.31')->maiorQue($limite));
    assertSameValue(true, Dinheiro::de('0.01')->ehPositivo());
    assertSameValue(false, Dinheiro::zero()->ehPositivo());
    assertSameValue(false, Dinheiro::de('-0.01')->ehPositivo());
});

test('Dinheiro: saídas para JSON, banco e mensagem', function () {
    assertSameValue(12.34, Dinheiro::de('12.34')->paraFloat());
    assertSameValue(12.0, Dinheiro::de('12')->paraFloat());
    assertSameValue('12.34', json_encode(Dinheiro::de('12.34')->paraFloat()));
    assertSameValue('-12.30', Dinheiro::de('-12.3')->paraBanco());
    assertSameValue('0.05', Dinheiro::deCentavos(5)->paraBanco());
    assertSameValue('R$ 1.234,56', Dinheiro::de('1234.56')->formatar());
    assertSameValue('R$ -0,01', Dinheiro::de('-0.01')->formatar());
    assertSameValue('R$ 0,00', Dinheiro::zero()->formatar());
});

test('Dinheiro: fracaoPorParte multiplicada volta ao total', function () {
    assertSameValue(10.0, Dinheiro::de(10)->fracaoPorParte(1));
    assertSameValue(1000, Dinheiro::produto(Dinheiro::de(10)->fracaoPorParte(3), 3)->centavos());
    assertSameValue(2, Dinheiro::produto(Dinheiro::de('0.02')->fracaoPorParte(3), 3)->centavos());
});
