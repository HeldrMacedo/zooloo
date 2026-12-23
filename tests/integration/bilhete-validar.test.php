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

/** CR-15: recusa prevista é BusinessException (422 legível com debug desligado) e não grava. */
function bvl_recusa(PDO $pdo, callable $fn, string $mensagem): void
{
    $antes = bvl_bilhetes($pdo);
    try {
        $fn();
        throw new RuntimeException("esperava a recusa: {$mensagem}");
    } catch (BusinessException $e) {
        assertContainsText($mensagem, $e->getMessage());
    }
    assertSameValue($antes, bvl_bilhetes($pdo));
}

test('bilhete validar: limite de venda recusa acima e aceita igual, nas duas chamadas', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mb = fd_modalidade_mb($pdo);
        $v = fx_vendedor($pdo);
        $anterior = $pdo->query("SELECT limite_venda FROM cad_vendedor WHERE vendedor_id = {$v['vendedor_id']}")->fetchColumn();
        $pdo->exec("UPDATE cad_vendedor SET limite_venda = 3 WHERE vendedor_id = {$v['vendedor_id']}");
        try {
            $igual = [bm_jogo($sorteioId, $mb, ['1234'], 1, 1, 3.00, true)];
            $acima = [bm_jogo($sorteioId, $mb, ['1234'], 1, 1, 3.01, true)];
            assertSameValue(true, bvl_validar($pdo, $igual)['valido']);
            assertContainsText('excede o limite de venda', bvl_validar($pdo, $acima)['erro_geral']);
            bvl_recusa($pdo, fn () => br_registrar($pdo, $acima), 'excede o limite de venda');
            assertSameValue(3.0, br_registrar($pdo, $igual)['total_bilhete']);
        } finally {
            $pdo->prepare('UPDATE cad_vendedor SET limite_venda = ? WHERE vendedor_id = ?')->execute([$anterior, $v['vendedor_id']]);
        }
    });
});

test('bilhete validar: sorteio que encerra depois da pré-validação recusa o registrar', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $jogos = [bm_jogo($sorteioId, fd_modalidade_mb($pdo), ['1234'], 1, 1, 1.00, true)];
        assertSameValue(true, bvl_validar($pdo, $jogos)['valido']);
        fx_encerrar($pdo, $sorteioId);
        bvl_recusa($pdo, fn () => br_registrar($pdo, $jogos), 'não disponível');
    });
});

test('bilhete validar: recusas previstas do item e do terminal são de negócio', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $mb = fd_modalidade_mb($pdo);
        bvl_recusa($pdo, fn () => br_registrar($pdo, []), 'Nenhum jogo informado');
        bvl_recusa($pdo, fn () => br_registrar($pdo, [bm_jogo($sorteioId, $mb, ['1234'], 1, 1, 0, true)]), 'maior que zero');
        bvl_recusa($pdo, fn () => br_registrar($pdo, [bm_jogo($sorteioId, $mb, [], 1, 1, 1.00, true)]), 'Palpites não informados');
        bvl_recusa($pdo, fn () => br_registrar($pdo, [bm_jogo($sorteioId, 999999, ['1234'], 1, 1, 1.00, true)]), 'não encontrada');
        $v = fx_vendedor($pdo);
        bvl_recusa($pdo, fn () => BilheteRestService::registrar([
            '_auth' => ['id' => $v['usuario_id']],
            'data'  => ['terminal_id' => 999999, 'jogos' => [bm_jogo($sorteioId, $mb, ['1234'], 1, 1, 1.00, true)]],
        ]), 'Terminal inválido');
    });
});

test('B24: falha técnica ao validar o terminal não vira recusa, mesmo com "bloqueado" no texto', function () {
    $validar = new ReflectionMethod(BilheteRestService::class, 'validarTerminal');
    TTransaction::open('permission');
    try {
        // A view temporária encobre cad_terminal só nesta transação.
        TTransaction::get()->exec("CREATE FUNCTION pg_temp.falha() RETURNS int LANGUAGE plpgsql AS
            $$ BEGIN RAISE EXCEPTION 'recurso bloqueado'; END $$");
        TTransaction::get()->exec('CREATE TEMP VIEW cad_terminal AS
            SELECT pg_temp.falha() AS terminal_id, 1 AS vendedor_id, 1 AS tipo, 1 AS serial, 1 AS multi_usuario, 1 AS ativo');
        $erro = null;
        try {
            $validar->invoke(null, 1, 1);
        } catch (Throwable $e) {
            $erro = $e;
        }
    } finally {
        TTransaction::rollback();
    }
    assertContainsText('recurso bloqueado', $erro ? $erro->getMessage() : '(sem erro)');
    assertSameValue(false, $erro instanceof BusinessException);
});

test('bilhete validar: jogos que não é lista é recusado sem gravar', function () {
    $pdo = fx_pdo();
    $v = fx_vendedor($pdo);
    $param = ['_auth' => ['id' => $v['usuario_id']], 'data' => ['terminal_id' => bm_terminal($pdo, $v), 'jogos' => 'invalido']];
    bvl_recusa($pdo, fn () => BilheteRestService::registrar($param), 'Nenhum jogo informado');
    bvl_recusa($pdo, fn () => BilheteRestService::validar($param), 'Nenhum jogo informado');
});

test('bilhete validar: só recusa de negócio expõe a mensagem; erro técnico fica genérico', function () {
    $metodo = new ReflectionMethod(BilheteRestService::class, 'mensagemValidacao');
    $metodo->setAccessible(true);
    assertSameValue('Limite', $metodo->invoke(null, new BusinessException('Limite')));
    assertSameValue('Não foi possível validar esta aposta.', $metodo->invoke(null, new Exception('/var/www/segredo.php')));
});
