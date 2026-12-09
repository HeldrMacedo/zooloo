<?php

declare(strict_types=1);

namespace Adianti\Control {
    if (!class_exists(__NAMESPACE__ . '\\TPage', false)) {
        class TPage
        {
            public function __construct()
            {
            }
        }
    }
}

namespace {
    require_once __DIR__ . '/../app/control/parametros/ParametrosForm.php';

    // cfg_parametros.estado é character(2): valor maior estoura com SQLSTATE 22001.
    test('parametrosForm.UFS tem as 27 UFs, todas com 2 letras maiúsculas', function () {
        assertSameValue(27, count(ParametrosForm::UFS));
        foreach (ParametrosForm::UFS as $sigla => $nome) {
            assertSameValue(1, preg_match('/^[A-Z]{2}$/', (string) $sigla));
        }
        assertSameValue('Alagoas', ParametrosForm::UFS['AL']);
    });
}
