<?php

declare(strict_types=1);

/**
 * Pré-validação do carrinho (`BilheteRestService::validar`): mesmas regras do `registrar`, erro
 * por jogo e nada gravado. Helpers em bilhete-repetir.test.php e bilhete-modalidades.test.php.
 */

function bvl_validar(PDO $pdo, array $jogos): array
{
    $vendedor = fx_vendedor($pdo);
    return BilheteRestService::validar([
        '_auth' => ['id' => $vendedor['usuario_id']],
        'data'  => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => $jogos],
    ]);
}

function bvl_bilhetes(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM mov_jb')->fetchColumn();
}

test('bilhete validar: carrinho válido devolve o total do registrar sem gravar', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mb = fd_modalidade_mb($pdo);
        $jogos = [bm_jogo($sorteioId, $mb, ['1234', '5678'], 1, 1, 1.50, true)];
        $antes = bvl_bilhetes($pdo);

        $r = bvl_validar($pdo, $jogos);
        assertSameValue(['valido' => true, 'total_bilhete' => 3.0, 'erro_geral' => null, 'erros' => []], $r);
        assertSameValue($antes, bvl_bilhetes($pdo));

        assertSameValue(3.0, (float) br_registrar($pdo, $jogos)['total_bilhete']);
    });
});

test('bilhete validar: erro por jogo com o índice no carrinho', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mb = fd_modalidade_mb($pdo);
        $antes = bvl_bilhetes($pdo);

        $r = bvl_validar($pdo, [
            bm_jogo($sorteioId, $mb, ['1234'], 1, 1, 2.00, true),
            bm_jogo($sorteioId, $mb, ['1234'], 1, 1, 0, true),
            bm_jogo(999999999, $mb, ['1234'], 1, 1, 1.00, true),
        ]);

        assertSameValue(false, $r['valido']);
        assertSameValue(2.0, $r['total_bilhete']);
        assertSameValue(null, $r['erro_geral']);
        assertSameValue([1, 2], array_column($r['erros'], 'indice'));
        assertSameValue('Valor do palpite deve ser maior que zero', $r['erros'][0]['mensagem']);
        assertSameValue(999999999, $r['erros'][1]['sorteio_id']);
        assertSameValue($mb, $r['erros'][1]['modalidade_id']);
        assertSameValue('Sorteio 999999999 não disponível para esta área ou já encerrado', $r['erros'][1]['mensagem']);
        assertSameValue($antes, bvl_bilhetes($pdo));
    });
});

test('bilhete validar: dia fechado vira erro_geral', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        FechamentoDiaRestService::fechar(['_auth' => fd_auth(), 'data' => fx_hoje()]);

        $r = bvl_validar($pdo, [bm_jogo($sorteioId, fd_modalidade_mb($pdo), ['1234'], 1, 1, 1.00, true)]);
        assertSameValue(false, $r['valido']);
        assertSameValue('Dia fechado. Novas vendas só a partir do próximo dia.', $r['erro_geral']);
        assertSameValue([], $r['erros']);
    });
});
