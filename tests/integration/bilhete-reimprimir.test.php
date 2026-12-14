<?php

declare(strict_types=1);

/**
 * Barreiras da reimpressão (`detalhe` com `reimprimir=1`): tempo e situação do prêmio.
 */

function br_reimprimir(int $jbId): array
{
    return BilheteRestService::detalhe([
        '_auth' => ['id' => fx_vendedor(fx_pdo())['usuario_id']], 'bilhete_id' => $jbId, 'reimprimir' => 1,
    ]);
}

function br_flags(array $over = []): array
{
    return array_merge([
        'pode_reimprimir' => 'S', 'pode_reimprimir_qtde' => 0, 'pode_reimprimir_tempo' => '00:00:00',
        'pode_reimprimir_sort_pago' => 'N', 'pode_reimprimir_sort_naopg' => 'N',
    ], $over);
}

test('reimprimir: depois do tempo limite é recusado', function () {
    pv_com_flags(br_flags(['pode_reimprimir_tempo' => '00:10:00']), function () {
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
            $jbId = fd_vender($pdo, $sorteioId)['jb_id'];
            assertSameValue(1, br_reimprimir($jbId)['reimpressao']);

            $pdo->exec("UPDATE mov_jb SET data_hora = data_hora - interval '11 minutes' WHERE jb_id = {$jbId}");
            assertThrows(fn () => br_reimprimir($jbId), 'Tempo limite para reimpressão esgotado');
        });
    });
});

test('reimprimir: premiado pago depende de pode_reimprimir_sort_pago', function () {
    pv_com_flags(br_flags(), function () {
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
            $jbId = fd_vender($pdo, $sorteioId)['jb_id'];
            $pdo->exec("UPDATE mov_jb_sorteio SET sorteado = 'S', sorteado_valor = 10, sorteado_pago = 'S' WHERE jb_id = {$jbId}");

            assertThrows(fn () => br_reimprimir($jbId), 'Sem permissão para reimprimir bilhete premiado pago');
            assertSameValue(0, (int) $pdo->query("SELECT reimpressao FROM mov_jb WHERE jb_id = {$jbId}")->fetchColumn());

            pv_com_flags(['pode_reimprimir_sort_pago' => 'S'], function () use ($pdo, $jbId) {
                assertSameValue(1, br_reimprimir($jbId)['reimpressao']);
                $jb = $pdo->query("SELECT reimpressao, data_reimpressao, cancelado FROM mov_jb WHERE jb_id = {$jbId}")->fetch();
                assertSameValue(1, (int) $jb['reimpressao']);
                assertTrue($jb['data_reimpressao'] !== null, 'grava data_reimpressao');
                assertSameValue('N', $jb['cancelado']);
            });
        });
    });
});
