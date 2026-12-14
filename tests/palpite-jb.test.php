<?php

declare(strict_types=1);

/**
 * Formato do palpite do Jogo do Bicho comum (PalpiteJb), por tipo de regra.
 * Plano: docs/exec-plans/completed/2026-12-07-app-venda-validacoes.md (tarefa 1).
 */

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/PalpiteJb.php';

test('PalpiteJb: fixo exige exatamente tamanho_max dígitos', function () {
    assertSameValue(['1234'], PalpiteJb::validar('M', 4, ['1234']));
    assertSameValue(['345'], PalpiteJb::validar('C', 3, [345]));
    assertThrows(fn () => PalpiteJb::validar('M', 4, ['123']), 'O palpite deve ter 4 dígitos: 123');
    assertThrows(fn () => PalpiteJb::validar('M', 4, ['12345']), 'O palpite deve ter 4 dígitos: 12345');
    assertThrows(fn () => PalpiteJb::validar('M', 4, ['12a4']), 'O palpite deve ter 4 dígitos: 12a4');
    assertThrows(fn () => PalpiteJb::validar('MC', 4, ['-123']), 'O palpite deve ter 4 dígitos');
});

test('PalpiteJb: grupo de 01 a 25', function () {
    assertSameValue(['25', '01'], PalpiteJb::validar('G', 2, ['25', '01']));
    assertThrows(fn () => PalpiteJb::validar('G', 2, ['00']), 'O grupo deve ser de 01 a 25: 00');
    assertThrows(fn () => PalpiteJb::validar('G', 2, ['26']), 'O grupo deve ser de 01 a 25: 26');
    assertThrows(fn () => PalpiteJb::validar('G', 2, ['5']), 'O grupo deve ser de 01 a 25: 5');
});

test('PalpiteJb: invertida vai do mínimo da sigla a tamanho_max', function () {
    assertSameValue(['1234', '123456'], PalpiteJb::validar('MI', 10, ['1234', '123456']));
    assertSameValue(['123'], PalpiteJb::validar('CI', 10, ['123']));
    assertThrows(fn () => PalpiteJb::validar('MI', 10, ['123']), 'O palpite deve ter de 4 a 10 dígitos: 123');
    assertThrows(fn () => PalpiteJb::validar('MCI', 10, ['12345678901']), 'de 4 a 10 dígitos');
});

test('PalpiteJb: combinação em partes de 2 dígitos separadas por x', function () {
    assertSameValue(['05x12'], PalpiteJb::validar('DG1/5', 5, ['05x12']));
    assertSameValue(['00x47x59'], PalpiteJb::validar('TD', 8, ['00x47x59']));
    assertThrows(fn () => PalpiteJb::validar('DG1/5', 5, ['05x05']), 'O palpite não pode ter grupos repetidos: 05x05');
    assertThrows(fn () => PalpiteJb::validar('DG1/5', 5, ['05x26']), 'Cada grupo deve ser de 01 a 25: 05x26');
    assertThrows(fn () => PalpiteJb::validar('DG1/5', 5, ['0512']), 'Informe 2 números de 2 dígitos (grupos): 0512');
    assertThrows(fn () => PalpiteJb::validar('TG1/5', 8, ['05x12']), 'Informe 3 números de 2 dígitos (grupos)');
    assertThrows(fn () => PalpiteJb::validar('DD', 5, ['5x123']), 'Informe 2 números de 2 dígitos (dezenas)');
    assertThrows(fn () => PalpiteJb::validar('TD', 8, ['12x34x12']), 'O palpite não pode ter dezenas repetidos');
});

test('PalpiteJb: GCOMB e duque/terno de 3 linhas aceitam parte repetida', function () {
    assertSameValue(['05x05'], PalpiteJb::validar('GCOMB', 5, ['05x05']));
    assertSameValue(['12x12x12'], PalpiteJb::validar('TD3L', 8, ['12x12x12']));
    assertSameValue(['34x34'], PalpiteJb::validar('DD3Li', 5, ['34x34']));
    assertThrows(fn () => PalpiteJb::validar('GCOMB', 5, ['05x30']), 'Cada grupo deve ser de 01 a 25');
});

test('PalpiteJb: modalidade sem apuração ou desconhecida não é vendida', function () {
    foreach (['BIL' => 3, 'PS' => 5, 'DDCOMB' => 5, 'XYZ' => 4, 'M' => 0] as $sigla => $tamanho) {
        assertThrows(fn () => PalpiteJb::validar($sigla, $tamanho, ['1234']), 'Modalidade não disponível');
    }
});

test('PalpiteJb: palpite repetido é recusado e espaços nas pontas são removidos', function () {
    assertSameValue(['1234', '0001'], PalpiteJb::validar(' m ', 4, [' 1234 ', '0001']));
    assertThrows(fn () => PalpiteJb::validar('M', 4, ['1234', ' 1234']), 'Palpite repetido: 1234');
    assertThrows(fn () => PalpiteJb::validar('M', 4, [['1234']]), 'O palpite deve ter 4 dígitos');
});

test('PalpiteJb: cotado vale na simples pelo texto e nos compostos pelo componente', function () {
    assertTrue(PalpiteJb::casaCotado('M', '1234', 'M', '1234'), 'M 1234');
    assertTrue(!PalpiteJb::casaCotado('M', '1234', 'M', '4321'), 'M não inverte');
    // MC 1234 = milhar 1234 + centena 234.
    assertTrue(PalpiteJb::casaCotado('MC', '1234', 'M', '1234'), 'MC milhar');
    assertTrue(PalpiteJb::casaCotado('MC', '1234', 'C', '234'), 'MC centena');
    assertTrue(!PalpiteJb::casaCotado('MC', '1234', 'C', '123'), 'MC não é o começo');
    assertTrue(PalpiteJb::casaCotado('MCD', '1234', 'D', '34'), 'MCD dezena');
    assertTrue(!PalpiteJb::casaCotado('MC', '1234', 'C', '1234'), 'tamanho do componente');
    // CI 123 = as 6 centenas com esses dígitos.
    foreach (['123', '132', '213', '231', '312', '321'] as $c) {
        assertTrue(PalpiteJb::casaCotado('CI', '123', 'C', $c), "CI {$c}");
    }
    assertTrue(!PalpiteJb::casaCotado('CI', '123', 'C', '124'), 'CI 124');
    assertTrue(!PalpiteJb::casaCotado('MI', '1123', 'M', '2213'), 'cada dígito uma vez');
    assertTrue(PalpiteJb::casaCotado('MI', '1123', 'M', '2113'), 'MI com dígito repetido');
    assertTrue(!PalpiteJb::casaCotado('MI', '1234', 'X', '1234'), 'componente desconhecido');
});
