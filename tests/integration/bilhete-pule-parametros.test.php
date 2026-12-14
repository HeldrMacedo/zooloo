<?php

declare(strict_types=1);

/**
 * Bloco `pule` do `detalhe` (e do `registrar`): textos do comprovante vindos de cfg_parametros.
 * Usa bd_com_parametros (bilhete-dezenas), bi_com_sorteio (bilhete-idempotencia), fd_vender
 * (fechamento-dia) e ji_com_modalidade/bji_* (jogos instantâneos).
 */

function bpp_parametros(array $over = []): array
{
    return array_merge([
        'nome_banca' => 'Banca X', 'dias_prazo_premio' => 3, 'ativo_milharpremiada' => 'S',
        'valor_milhar_brinde' => '5', 'valor_milharpremiada' => '300',
    ], $over);
}

function bpp_detalhe(int $jbId): array
{
    return BilheteRestService::detalhe(['_auth' => fd_auth(), 'bilhete_id' => $jbId]);
}

test('pule: registrar e detalhe trazem nome da banca, prazo e milhar brinde de cfg_parametros', function () {
    bd_com_parametros(bpp_parametros(), function () {
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
            $venda = fd_vender($pdo, $sorteioId);
            $esperado = [
                'nome_banca'      => 'Banca X',
                'dias_reclamacao' => 3,
                'milhar_brinde'   => ['valor_minimo' => '5.00', 'valor_premio' => '300.00'],
            ];
            assertSameValue($esperado, $venda['pule']);
            assertSameValue($esperado, bpp_detalhe($venda['jb_id'])['pule']);
        });
    });
});

test('pule: milhar brinde desligada, sem valor ou com prêmio zero vira null', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $jbId = 0;
        bd_com_parametros(bpp_parametros(), function () use ($pdo, $sorteioId, &$jbId) {
            $jbId = fd_vender($pdo, $sorteioId)['jb_id'];
        });
        $casos = [
            ['ativo_milharpremiada' => 'N'],
            ['valor_milhar_brinde' => null],
            ['valor_milharpremiada' => null],
            ['valor_milharpremiada' => '0'],
        ];
        foreach ($casos as $caso) {
            bd_com_parametros(bpp_parametros($caso), function () use ($jbId, $caso) {
                $pule = bpp_detalhe($jbId)['pule'];
                assertSameValue(null, $pule['milhar_brinde'], json_encode($caso));
                assertSameValue('Banca X', $pule['nome_banca']);
            });
        }
    });
});

test('pule: reimpressão mostra o parâmetro vigente, não o da venda', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $jbId = 0;
        bd_com_parametros(bpp_parametros(), function () use ($pdo, $sorteioId, &$jbId) {
            $jbId = fd_vender($pdo, $sorteioId)['jb_id'];
        });
        bd_com_parametros(bpp_parametros(['nome_banca' => 'Banca Y', 'dias_prazo_premio' => 9]), function () use ($jbId) {
            pv_com_flags(br_flags(), function () use ($jbId) {
                $pule = br_reimprimir($jbId)['pule'];
                assertSameValue('Banca Y', $pule['nome_banca']);
                assertSameValue(9, $pule['dias_reclamacao']);
            });
        });
    });
});

test('pule: bilhete instantâneo não tem milhar brinde', function () {
    bd_com_parametros(bpp_parametros(['ativo_instantaneo' => 'S']), function () {
        ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
            $pule = bji_registrar([bji_item($modalidadeId)])['pule'];
            assertSameValue(null, $pule['milhar_brinde']);
            assertSameValue('Banca X', $pule['nome_banca']);
            assertSameValue(3, $pule['dias_reclamacao']);
        });
    });
});
