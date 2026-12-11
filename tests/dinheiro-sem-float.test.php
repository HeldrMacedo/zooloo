<?php

declare(strict_types=1);

/**
 * Arquivos migrados para Dinheiro (ADR-001) não voltam a fazer conta de dinheiro com float.
 * Arquivo novo com regra de dinheiro entra nesta lista.
 */

const DINHEIRO_SEM_FLOAT = [
    'app/service/jb/ApostaValorCalculator.php',
    'app/service/rest/BilheteRestService.php',
    'app/service/jb/Coleta.php',
    'app/service/jb/CaixaResumo.php',
    'app/service/jb/PagamentoPremio.php',
    'app/control/ExtracaoDescarga/ExtracaoDescargaForm.php',
];

test('Dinheiro: arquivos migrados não usam (float), floatval nem round', function () {
    $achados = [];
    foreach (DINHEIRO_SEM_FLOAT as $arquivo) {
        foreach (file(__DIR__ . '/../' . $arquivo) as $n => $linha) {
            if (preg_match('/\(float\)|\bfloatval\s*\(|\bround\s*\(/', $linha)) {
                $achados[] = $arquivo . ':' . ($n + 1) . ' ' . trim($linha);
            }
        }
    }
    assertSameValue([], $achados, 'use Dinheiro (app/lib/util/Dinheiro.php)');
});
