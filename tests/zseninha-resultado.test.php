<?php

declare(strict_types=1);

namespace {
    // Stubs do framework já foram registrados por zquininha-resultado.test.php (carregado antes).
    // Caso este arquivo seja executado isoladamente, exigimos esse pré-requisito.
    if (!class_exists('QuininhaResultadoForm', false)) {
        require_once __DIR__ . '/zquininha-resultado.test.php';
    }

    if (!class_exists('IntJogo', false)) {
        class IntJogo
        {
            const FILTRO_BANCA_JB      = 1;
            const FILTRO_BANCA_QUINHA  = 2;
            const FILTRO_BANCA_SENINA  = 3;
            const FILTRO_BANCA_LOTINHA = 4;
        }
    }

    require_once __DIR__ . '/../app/control/seninha/SeninhaResultadoForm.php';
    require_once __DIR__ . '/../app/control/seninha/SeninhaResultadoList.php';

    test('SeninhaResultadoForm.assertExtracaoSeninha aceita filtro_banca = 3', function () {
        $GLOBALS['__test_extracao_filtro_banca'] = 3;
        SeninhaResultadoForm::assertExtracaoSeninha(99);
        assertTrue(true);
        $GLOBALS['__test_extracao_filtro_banca'] = 2;
    });

    test('SeninhaResultadoForm.assertExtracaoSeninha rejeita outras bancas', function () {
        $GLOBALS['__test_extracao_filtro_banca'] = 2;
        assertThrows(
            fn() => SeninhaResultadoForm::assertExtracaoSeninha(99),
            'não pertence à Seninha'
        );
    });

    test('SeninhaResultadoList.buildCriteria aplica filtro_banca = 3 sempre', function () {
        $criteria = SeninhaResultadoList::buildCriteria(new stdClass());
        $hasFiltroBanca = false;
        foreach ($criteria->filters as $f) {
            if ($f->field === 'filtro_banca' && $f->op === '=' && $f->value === 3) $hasFiltroBanca = true;
        }
        assertTrue($hasFiltroBanca, 'filtro_banca=3 não foi aplicado');
    });

    test('SeninhaResultadoList.buildCriteria adiciona filtro de data quando informada', function () {
        $data = new stdClass();
        $data->data_sorteio = '2025-05-10';
        $criteria = SeninhaResultadoList::buildCriteria($data);
        $hasData = false;
        foreach ($criteria->filters as $f) {
            if ($f->field === 'data_sorteio' && $f->value === '2025-05-10') $hasData = true;
        }
        assertTrue($hasData, 'filtro data_sorteio não aplicado');
    });

    test('SeninhaResultadoList.buildCriteria sem filtros opcionais aplica somente filtro_banca', function () {
        $criteria = SeninhaResultadoList::buildCriteria(new stdClass());
        assertSameValue(1, count($criteria->filters));
    });

    test('SeninhaResultadoForm.DEZENAS é 6 (diferencia de Quininha)', function () {
        assertSameValue(6, SeninhaResultadoForm::DEZENAS);
        assertSameValue(5, QuininhaResultadoForm::DEZENAS);
    });

    test('SeninhaResultadoForm.MASK comporta 6 dezenas', function () {
        assertSameValue('00,00,00,00,00,00', SeninhaResultadoForm::MASK);
    });
}
