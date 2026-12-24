<?php

declare(strict_types=1);

/**
 * Validação do item dos jogos instantâneos (Milhar, Centena, Dezena e Grupo): formato do palpite,
 * repetição, quantidade máxima de palpites e colocação até a qtd_premios da modalidade.
 * Ver docs/exec-plans/completed/2026-12-03-milhar-instantanea.md.
 */

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/JogoInstantaneo.php';

test('JogoInstantaneo: reconhece as quatro siglas', function () {
    foreach (['MINST', 'CINST', 'DINST', 'GINST', ' MINST '] as $s) {
        assertTrue(JogoInstantaneo::eh($s), $s);
    }
    assertTrue(!JogoInstantaneo::eh('M'));
    assertTrue(!JogoInstantaneo::eh('G'));
    assertTrue(!JogoInstantaneo::eh(''));
});

test('JogoInstantaneo: aceita o formato de cada jogo', function () {
    assertSameValue(['0001', '1234'], JogoInstantaneo::validarPalpites('MINST', ['0001', '1234']));
    assertSameValue(['667', '498', '000'], JogoInstantaneo::validarPalpites('CINST', ['667', '498', '000']));
    assertSameValue(['00', '85'], JogoInstantaneo::validarPalpites('DINST', ['00', '85']));
    assertSameValue(['01', '15', '25'], JogoInstantaneo::validarPalpites('GINST', ['01', '15', '25']));
    assertSameValue(['1234'], JogoInstantaneo::validarPalpites(' MINST ', [1234]), 'número vira texto');
});

test('JogoInstantaneo: recusa palpite fora do formato do jogo', function () {
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', ['123']), 'Milhar inválida: 123');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', ['12a4']), 'Milhar inválida: 12a4');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', [' 1234']), 'Milhar inválida');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('CINST', ['1234']), 'Centena inválida: 1234');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('DINST', ['5']), 'Dezena inválida: 5');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', ['26']), 'Grupo inválido: 26');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', ['00']), 'Grupo inválido: 00');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', ['5']), 'Grupo inválido: 5');
    // A trigger corta o "\n" do fim: passaria pela cotação 0 e pela repetição como outro palpite.
    foreach (['MINST' => "1234\n", 'CINST' => "123\n", 'DINST' => "12\n", 'GINST' => "05\n"] as $sigla => $p) {
        assertThrows(fn () => JogoInstantaneo::validarPalpites($sigla, [$p]), 'inválid');
    }
});

test('JogoInstantaneo: milhar 0000 é vendida (o sorteio vai de 0000 a 9999)', function () {
    assertSameValue(['0000'], JogoInstantaneo::validarPalpites('MINST', ['0000']));
});

test('JogoInstantaneo: aposta com todos os resultados do jogo é recusada', function () {
    $dezenas = array_map(fn ($i) => str_pad((string) $i, 2, '0', STR_PAD_LEFT), range(0, 99));
    assertThrows(fn () => JogoInstantaneo::validarPalpites('DINST', $dezenas), 'todos os palpites possíveis');
    assertSameValue(99, count(JogoInstantaneo::validarPalpites('DINST', array_slice($dezenas, 1))));
    $grupos = array_map(fn ($g) => str_pad((string) $g, 2, '0', STR_PAD_LEFT), range(1, 25));
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', $grupos), 'todos os palpites possíveis');
    $centenas = array_map(fn ($i) => str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(0, 999));
    assertThrows(fn () => JogoInstantaneo::validarPalpites('CINST', $centenas), 'todos os palpites possíveis');
});

test('JogoInstantaneo: recusa item sem palpite e palpite repetido', function () {
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', []), 'Informe ao menos um palpite');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', ['1234', '1234']), 'Milhar repetida: 1234');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', ['15', '15']), 'Grupo repetido: 15');
});

test('JogoInstantaneo: quantidade máxima de palpites da modalidade (nula = sem limite)', function () {
    JogoInstantaneo::validarQuantidade(400, null);
    JogoInstantaneo::validarQuantidade(1, 1);
    assertThrows(fn () => JogoInstantaneo::validarQuantidade(2, 1), 'no máximo 1 palpite por aposta');
    assertThrows(fn () => JogoInstantaneo::validarQuantidade(4, 3), 'no máximo 3 palpites por aposta');
});

test('JogoInstantaneo: colocação de 1 até a quantidade de prêmios da modalidade', function () {
    JogoInstantaneo::validarColocacao(1, 5, 5);
    JogoInstantaneo::validarColocacao(1, 1, 1);
    assertThrows(fn () => JogoInstantaneo::validarColocacao(0, 1, 5), 'Colocação inválida');
    assertThrows(fn () => JogoInstantaneo::validarColocacao(1, 6, 5), 'do 1º ao 5º prêmio');
    assertThrows(fn () => JogoInstantaneo::validarColocacao(5, 2, 5), 'Colocação inválida');
    assertThrows(fn () => JogoInstantaneo::validarColocacao(1, 2, 1), 'só o 1º prêmio');
});

test('instantâneo B18: janela inclui a hora inicial, exclui a final e vazia não restringe', function () {
    foreach ([['07:59:59', false], ['08:00:00', true], ['17:59:59', true], ['18:00:00', false]] as [$agora, $dentro]) {
        assertSameValue($dentro, JogoInstantaneo::dentroDaJanela($agora, '08:00:00', '18:00:00'), $agora);
    }
    assertTrue(JogoInstantaneo::dentroDaJanela('03:00:00', null, null));
});

test('instantâneo B18: cadastro exige as duas horas, válidas e em ordem', function () {
    assertSameValue([null, null], JogoInstantaneo::validarJanela('', null));
    assertSameValue(['08:00', '18:30'], JogoInstantaneo::validarJanela(' 08:00', '18:30 '));
    assertThrows(fn () => JogoInstantaneo::validarJanela('08:00', ''), 'Informe as duas horas');
    foreach (['24:00', '8:00', '08:60', 'ab'] as $ruim) {
        assertThrows(fn () => JogoInstantaneo::validarJanela($ruim, '23:00'), 'Hora inválida');
    }
    assertThrows(fn () => JogoInstantaneo::validarJanela('18:00', '18:00'), 'menor que a final');
    assertThrows(fn () => JogoInstantaneo::validarJanela('22:00', '02:00'), 'menor que a final');
});
