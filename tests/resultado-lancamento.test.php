<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/CartelaDezenas.php';
require_once __DIR__ . '/../app/lib/util/ResultadoLancamento.php';

/** Instante no fuso da banca. */
function rl_agora(string $dataHora): DateTimeImmutable
{
    return new DateTimeImmutable($dataHora, new DateTimeZone('America/Sao_Paulo'));
}

// podeLancar ---------------------------------------------------------------------------------

test('ResultadoLancamento.podeLancar: sorteio de amanhã às 14h não entra hoje às 15h', function () {
    assertSameValue(false, ResultadoLancamento::podeLancar('2026-12-16', '14:00:00', rl_agora('2026-12-15 15:00:00')));
});

test('ResultadoLancamento.podeLancar: sorteio de hoje só a partir da hora exata', function () {
    assertSameValue(false, ResultadoLancamento::podeLancar('2026-12-15', '14:00:00', rl_agora('2026-12-15 13:59:59')));
    assertSameValue(true, ResultadoLancamento::podeLancar('2026-12-15', '14:00:00', rl_agora('2026-12-15 14:00:00')));
});

test('ResultadoLancamento.podeLancar: sorteio de ontem às 23h entra hoje às 00:10', function () {
    assertSameValue(true, ResultadoLancamento::podeLancar('2026-12-14', '23:00:00', rl_agora('2026-12-15 00:10:00')));
});

test('ResultadoLancamento.podeLancar: sem hora compara só a data', function () {
    $agora = rl_agora('2026-12-15 00:00:00');
    foreach ([null, ''] as $hora) {
        assertSameValue(true, ResultadoLancamento::podeLancar('2026-12-15', $hora, $agora));
        assertSameValue(false, ResultadoLancamento::podeLancar('2026-12-16', $hora, $agora));
    }
});

test('ResultadoLancamento.podeLancar: usa o horário de São Paulo, não o do servidor', function () {
    // 16:59 UTC = 13:59 em São Paulo.
    $utc = new DateTimeImmutable('2026-12-15 16:59:00', new DateTimeZone('UTC'));
    assertSameValue(false, ResultadoLancamento::podeLancar('2026-12-15', '14:00:00', $utc));
});

test('ResultadoLancamento.exigirHorario: mensagem com data e hora; sorteio sem data é recusado', function () {
    assertThrows(
        fn () => ResultadoLancamento::exigirHorario('2099-12-31', '14:00:00'),
        'O sorteio só pode ser lançado após 31/12/2099 às 14:00:00'
    );
    assertThrows(fn () => ResultadoLancamento::exigirHorario(null, '14:00:00'), 'Sorteio sem data');
    ResultadoLancamento::exigirHorario('2020-01-01', '14:00:00');
});

// validarMilhares ----------------------------------------------------------------------------

test('ResultadoLancamento.validarMilhares: aceita a quantidade exata e tira os espaços', function () {
    assertSameValue('1234,5678,0000,9999,0001', ResultadoLancamento::validarMilhares('1234,5678,0000,9999,0001', 5));
    assertSameValue('1234,5678', ResultadoLancamento::validarMilhares(" 1234 ,\n5678\n", 2));
});

test('ResultadoLancamento.validarMilhares: recusa item que não é milhar, com o item na mensagem', function () {
    $casos = [
        '12345,5678'   => '12345',
        '1234;5678'    => '1234;5678',
        '12a4,5678'    => '12a4',
        '1234,,5678'   => '2º prêmio',
        '123,5678'     => '123',
        "1234\n5678"   => '1234 5678', // quebra de linha crua quebraria o JS do TMessage
    ];
    foreach ($casos as $texto => $esperado) {
        assertThrows(fn () => ResultadoLancamento::validarMilhares((string) $texto, 2), $esperado);
        assertThrows(fn () => ResultadoLancamento::validarMilhares((string) $texto, 2), '4 dígitos');
    }
});

test('ResultadoLancamento.validarMilhares: recusa quantidade diferente da premiação', function () {
    foreach (['', '1111,2222,3333', '1111,2222,3333,4444,5555,6666'] as $texto) {
        assertThrows(fn () => ResultadoLancamento::validarMilhares($texto, 5), 'Informe os 5 prêmios');
    }
});

test('ResultadoLancamento.validarMilhares: extração sem premiação máxima não aceita resultado vazio', function () {
    assertThrows(fn () => ResultadoLancamento::validarMilhares('', 0), 'Prêmio Máximo');
});

test('ResultadoLancamento: o texto digitado volta escapado na mensagem', function () {
    foreach ([
        fn () => ResultadoLancamento::validarMilhares('<b>1</b>', 1),
        fn () => ResultadoLancamento::validarDezenas('<b>1</b>', 1, 80),
    ] as $fn) {
        assertThrows($fn, '&lt;b&gt;1&lt;/b&gt;');
    }
});

// validarDezenas -----------------------------------------------------------------------------

test('ResultadoLancamento.validarDezenas: normaliza os espaços e mantém a ordem digitada', function () {
    assertSameValue('77,05,12,33,44', ResultadoLancamento::validarDezenas(' 77 , 05,12,33,44 ', 5, 80));
    assertSameValue('01,25', ResultadoLancamento::validarDezenas('01,25', 2, 25));
});

test('ResultadoLancamento.validarDezenas: recusa repetida', function () {
    assertThrows(fn () => ResultadoLancamento::validarDezenas('05,05,10,20,30', 5, 80), 'Dezena repetida: 05');
});

test('ResultadoLancamento.validarDezenas: recusa fora de 01 até a grade', function () {
    assertThrows(fn () => ResultadoLancamento::validarDezenas('00,10,20,30,40', 5, 80), '01 a 80');
    assertThrows(fn () => ResultadoLancamento::validarDezenas('81,10,20,30,40', 5, 80), '01 a 80');
    assertThrows(fn () => ResultadoLancamento::validarDezenas('26,01', 2, 25), '01 a 25');
});

test('ResultadoLancamento.validarDezenas: recusa quantidade errada e dezena sem 2 dígitos', function () {
    foreach (['', '01,02,03,04', '01,02,03,04,05,06'] as $texto) {
        assertThrows(fn () => ResultadoLancamento::validarDezenas($texto, 5, 80), 'exatamente 5 dezenas');
    }
    assertThrows(fn () => ResultadoLancamento::validarDezenas('1,2,3,4,5', 5, 80), '2 dígitos');
    assertThrows(fn () => ResultadoLancamento::validarDezenas('AA,02,03,04,05', 5, 80), '2 dígitos');
});

test('ResultadoLancamento.validarDezenas: sem modalidade cadastrada (grade 0) não lança', function () {
    assertThrows(
        fn () => ResultadoLancamento::validarDezenas('01,02,03,04,05', 5, 0),
        'Cadastre a modalidade antes de lançar o resultado'
    );
});
