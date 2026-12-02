<?php

declare(strict_types=1);

/**
 * Leitura do QR Code do pule: o QR traz só o `string_autorizacao` e o app busca o bilhete por ele.
 * Helpers `bi_*` em bilhete-idempotencia.test.php e `fd_*` em fechamento-dia.test.php.
 */

test('bilhete por autorização: acha o bilhete do vendedor no formato de detalhe', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $vendido = fd_vender($pdo, $sorteioId);
        $auth = fd_auth();

        $achado = BilheteRestService::porAutorizacao(['_auth' => $auth, 'autorizacao' => $vendido['string_autorizacao']]);
        $detalhe = BilheteRestService::detalhe(['_auth' => $auth, 'bilhete_id' => $vendido['jb_id']]);
        assertSameValue($detalhe, $achado);
    });
});

test('bilhete por autorização: aceita o código digitado em minúsculas e com espaços', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $vendido = fd_vender($pdo, $sorteioId);
        $digitado = '  ' . strtolower($vendido['string_autorizacao']) . "\n";

        $achado = BilheteRestService::porAutorizacao(['_auth' => fd_auth(), 'autorizacao' => $digitado]);
        assertSameValue($vendido['jb_id'], $achado['jb_id']);
    });
});

test('bilhete por autorização: código de bilhete que não existe dá "Bilhete não encontrado"', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        fd_vender($pdo, $sorteioId);
        assertThrows(
            fn () => BilheteRestService::porAutorizacao(['_auth' => fd_auth(), 'autorizacao' => '000000ZZZZZZ']),
            'Bilhete não encontrado'
        );
    });
});

test('bilhete por autorização: bilhete de outro vendedor não é encontrado', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $vendido = fd_vender($pdo, $sorteioId);
        $vendedor = fx_vendedor($pdo);
        // O banco de teste tem um vendedor só: cria outro (sem usuário) e passa o bilhete para ele.
        $outro = (int) $pdo->query(
            "INSERT INTO cad_vendedor (vendedor_id, area_id, coletor_id, nome, comissao, pode_cancelar, limite_venda,
                                       exibe_comissao, exibe_premiacao, treinamento)
             SELECT (SELECT MAX(vendedor_id) + 1 FROM cad_vendedor), area_id, coletor_id, 'TESTE-OUTRO-VENDEDOR', comissao, pode_cancelar, limite_venda,
                    exibe_comissao, exibe_premiacao, treinamento
             FROM cad_vendedor WHERE vendedor_id = {$vendedor['vendedor_id']}
             RETURNING vendedor_id"
        )->fetchColumn();
        try {
            $pdo->prepare('UPDATE mov_jb SET vendedor_id = ? WHERE jb_id = ?')->execute([$outro, $vendido['jb_id']]);
            assertThrows(
                fn () => BilheteRestService::porAutorizacao(['_auth' => fd_auth(), 'autorizacao' => $vendido['string_autorizacao']]),
                'Bilhete não encontrado'
            );
        } finally {
            $pdo->prepare('UPDATE mov_jb SET vendedor_id = ? WHERE jb_id = ?')->execute([$vendedor['vendedor_id'], $vendido['jb_id']]);
            $pdo->prepare('DELETE FROM cad_vendedor WHERE vendedor_id = ?')->execute([$outro]);
        }
    });
});
