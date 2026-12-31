<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/PosVenda.php';

function pv_item(array $over = []): array
{
    return array_merge(
        ['sorteado' => 'N', 'sorteado_pago' => 'N', 'situacao' => 'A', 'extracao_instantanea' => 'N'],
        $over
    );
}

function pv_vendedor(array $over = []): array
{
    return array_merge([
        'pode_reimprimir' => 'S', 'pode_reimprimir_qtde' => 0, 'pode_reimprimir_tempo' => '00:00:00',
        'pode_reimprimir_sort_pago' => 'N', 'pode_reimprimir_sort_naopg' => 'N',
    ], $over);
}

/** Bilhete vendido há `$minutos` em relação a `pv_agora()`. */
function pv_bilhete(int $minutos = 1, int $reimpressao = 0): array
{
    return ['data_hora' => date('Y-m-d H:i:s', pv_agora() - $minutos * 60), 'reimpressao' => $reimpressao];
}

function pv_agora(): int
{
    return strtotime('2026-12-07 15:00:00');
}

test('PosVenda: motivoCancelamento exige 3 a 200 caracteres e tira espaços', function () {
    assertSameValue('Erro', PosVenda::motivoCancelamento('  Erro '));
    assertSameValue(str_repeat('á', 200), PosVenda::motivoCancelamento(str_repeat('á', 200)));
    foreach ([null, '', '   ', 'ab', ' ab ', str_repeat('a', 201), ['motivo longo'], 12345] as $motivo) {
        assertThrows(fn () => PosVenda::motivoCancelamento($motivo), 'Informe o motivo do cancelamento');
    }
});

test('PosVenda: motivoNaoCancela na ordem cancelado, instantâneo, pago, encerrado, dia fechado', function () {
    $aberto = ['cancelado' => 'N'];
    assertSameValue('Bilhete já está cancelado', PosVenda::motivoNaoCancela(['cancelado' => 'S'], [pv_item(['sorteado_pago' => 'S'])], true));
    assertSameValue(
        'Bilhete instantâneo não pode ser cancelado: o sorteio já foi feito.',
        PosVenda::motivoNaoCancela($aberto, [pv_item(['extracao_instantanea' => 'S', 'situacao' => 'F'])], true)
    );
    assertSameValue(
        'Bilhete com prêmio pago não pode ser cancelado',
        PosVenda::motivoNaoCancela($aberto, [pv_item(), pv_item(['sorteado_pago' => 'S', 'situacao' => 'F'])], true)
    );
    assertSameValue(
        'Bilhete com sorteio encerrado não pode ser cancelado',
        PosVenda::motivoNaoCancela($aberto, [pv_item(), pv_item(['situacao' => 'F'])], true)
    );
    assertSameValue('Bilhete do site: só a pessoa cancela, pelo site', PosVenda::motivoNaoCancela(['meio_pagamento' => 'SALDO'] + $aberto, [pv_item()], false));
    assertSameValue('Dia já fechado: o bilhete não pode ser cancelado', PosVenda::motivoNaoCancela($aberto, [pv_item()], true));
    assertSameValue(null, PosVenda::motivoNaoCancela($aberto, [pv_item(), pv_item()], false));
});

test('PosVenda: tempoEsgotado com 00:00:00 ou vazio nunca esgota', function () {
    $venda = date('Y-m-d H:i:s', pv_agora() - 86400 * 30);
    assertSameValue(false, PosVenda::tempoEsgotado('00:00:00', $venda, pv_agora()));
    assertSameValue(false, PosVenda::tempoEsgotado(null, $venda, pv_agora()));
    assertSameValue(false, PosVenda::tempoEsgotado('00:10:00', date('Y-m-d H:i:s', pv_agora() - 600), pv_agora()));
    assertSameValue(true, PosVenda::tempoEsgotado('00:10:00', date('Y-m-d H:i:s', pv_agora() - 601), pv_agora()));
});

test('PosVenda: motivoNaoReimprime cobre permissão, quantidade e tempo', function () {
    assertSameValue(
        'Vendedor não tem permissão para reimprimir',
        PosVenda::motivoNaoReimprime(pv_vendedor(['pode_reimprimir' => 'N']), pv_bilhete(), [pv_item()], pv_agora())
    );
    assertSameValue(
        'Limite de reimpressões atingido para este bilhete',
        PosVenda::motivoNaoReimprime(pv_vendedor(['pode_reimprimir_qtde' => 2]), pv_bilhete(1, 2), [pv_item()], pv_agora())
    );
    assertSameValue(null, PosVenda::motivoNaoReimprime(pv_vendedor(['pode_reimprimir_qtde' => 2]), pv_bilhete(1, 1), [pv_item()], pv_agora()));
    assertSameValue(
        'Tempo limite para reimpressão esgotado',
        PosVenda::motivoNaoReimprime(pv_vendedor(['pode_reimprimir_tempo' => '00:10:00']), pv_bilhete(11), [pv_item()], pv_agora())
    );
    assertSameValue(null, PosVenda::motivoNaoReimprime(pv_vendedor(['pode_reimprimir_tempo' => '00:10:00']), pv_bilhete(9), [pv_item()], pv_agora()));
});

test('PosVenda: motivoNaoReimprime separa premiado pago de premiado não pago', function () {
    $pago = pv_item(['sorteado' => 'S', 'sorteado_pago' => 'S']);
    $nao_pago = pv_item(['sorteado' => 'S']);

    assertSameValue('Sem permissão para reimprimir bilhete premiado pago', PosVenda::motivoNaoReimprime(pv_vendedor(), pv_bilhete(), [$pago], pv_agora()));
    assertSameValue(null, PosVenda::motivoNaoReimprime(pv_vendedor(['pode_reimprimir_sort_pago' => 'S']), pv_bilhete(), [$pago], pv_agora()));
    assertSameValue('Sem permissão para reimprimir bilhete premiado', PosVenda::motivoNaoReimprime(pv_vendedor(), pv_bilhete(), [$nao_pago], pv_agora()));
    assertSameValue(null, PosVenda::motivoNaoReimprime(pv_vendedor(['pode_reimprimir_sort_naopg' => 'S']), pv_bilhete(), [$nao_pago], pv_agora()));
    // Pago e não pago no mesmo bilhete: precisa das duas permissões.
    assertSameValue(
        'Sem permissão para reimprimir bilhete premiado',
        PosVenda::motivoNaoReimprime(pv_vendedor(['pode_reimprimir_sort_pago' => 'S']), pv_bilhete(), [$pago, $nao_pago], pv_agora())
    );
    // Sem prêmio: só pode_reimprimir.
    assertSameValue(null, PosVenda::motivoNaoReimprime(pv_vendedor(), pv_bilhete(), [pv_item(), pv_item(['sorteado_pago' => 'S'])], pv_agora()));
});

test('PosVenda: motivoNaoCancelaPainel na ordem cancelado, não instantâneo, premiado, dia fechado', function () {
    $aberto = ['cancelado' => 'N'];
    $inst = fn (string $sorteado) => ['extracao_instantanea' => 'S', 'sorteado' => $sorteado];
    assertSameValue('Bilhete já está cancelado', PosVenda::motivoNaoCancelaPainel(['cancelado' => 'S'], [$inst('S')], true));
    assertSameValue('Só bilhete instantâneo pode ser cancelado pelo painel',
        PosVenda::motivoNaoCancelaPainel($aberto, [['extracao_instantanea' => 'N', 'sorteado' => 'S']], true));
    assertSameValue('Só bilhete instantâneo pode ser cancelado pelo painel',
        PosVenda::motivoNaoCancelaPainel($aberto, [$inst('N'), ['extracao_instantanea' => 'N', 'sorteado' => 'N']], false), 'bilhete misto');
    assertSameValue('Bilhete premiado não pode ser cancelado', PosVenda::motivoNaoCancelaPainel($aberto, [$inst('N'), $inst('S')], true));
    assertSameValue('Dia já fechado: o bilhete não pode ser cancelado', PosVenda::motivoNaoCancelaPainel($aberto, [$inst('N')], true));
    assertSameValue(null, PosVenda::motivoNaoCancelaPainel($aberto, [$inst('N')], false));
});
