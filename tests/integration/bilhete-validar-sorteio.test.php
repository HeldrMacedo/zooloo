<?php

declare(strict_types=1);

use Adianti\Database\TTransaction;

/** Chama o privado BilheteRestService::validarSorteioAberto dentro de uma transação Adianti (banco teste). */
function bv_validar(int $sorteioId, int $areaId): void
{
    $m = new ReflectionMethod('BilheteRestService', 'validarSorteioAberto');
    $m->setAccessible(true);
    TTransaction::open('permission');
    try {
        $m->invoke(null, $sorteioId, $areaId);
    } finally {
        TTransaction::rollback();
    }
}

test('bilhete: validarSorteioAberto aceita sorteio de amanhã mesmo com hora limite já passada hoje', function () {
    sd_com_extracao(['hora_limite' => '00:00:01'], function (PDO $pdo, int $id, int $areaId) {
        bv_validar(sd_sorteio_na_data($pdo, $id, fx_hoje(1)), $areaId);
    });
});

test('bilhete: validarSorteioAberto recusa sorteio de data passada ainda aberto', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        $sid = sd_inserir_sorteio($pdo, $id, fx_hoje(-1), 9001);
        assertThrows(fn () => bv_validar($sid, $areaId), "Sorteio {$sid} não disponível para esta área ou já encerrado");
    });
});
