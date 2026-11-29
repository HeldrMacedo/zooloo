<?php

declare(strict_types=1);

function fd_auth(): array
{
    return ['id' => fx_vendedor(fx_pdo())['usuario_id']];
}

function fd_limpar(): void
{
    $v = fx_vendedor(fx_pdo());
    fx_pdo()->prepare('DELETE FROM mov_fechamento_dia WHERE vendedor_id = ?')->execute([$v['vendedor_id']]);
}

function fd_com_dia_limpo(callable $fn): void
{
    fd_limpar();
    try {
        $fn();
    } finally {
        fd_limpar();
    }
}

function fd_registrar(): array
{
    return BilheteRestService::registrar([
        '_auth' => fd_auth(),
        'data'  => ['terminal_id' => 1, 'jogos' => [['sorteio_id' => 1, 'modalidade_id' => 1, 'palpites' => ['1234']]]],
    ]);
}

test('rest fechamento: dia começa aberto', function () {
    fd_com_dia_limpo(function () {
        $s = FechamentoDiaRestService::situacao(['_auth' => fd_auth()]);
        assertSameValue(false, $s['fechado']);
        assertSameValue(fx_hoje(), $s['data']);
        assertSameValue(null, $s['fechado_em']);
    });
});

test('rest fechamento: fechar fecha o dia e devolve o resumo do dia', function () {
    fd_com_dia_limpo(function () {
        $r = FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
        assertSameValue(true, $r['fechado']);
        assertSameValue(false, $r['ja_fechado']);
        assertSameValue(fx_hoje(), $r['data']);
        assertTrue($r['fechado_em'] !== null, 'fechado_em preenchido');
        assertSameValue(fx_hoje(), $r['resumo']['data_inicio']);
        assertSameValue(true, FechamentoDiaRestService::situacao(['_auth' => fd_auth()])['fechado']);
    });
});

test('rest fechamento: fechar de novo é idempotente (uma linha, mesmo instante)', function () {
    fd_com_dia_limpo(function () {
        $a = FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
        $b = FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
        assertSameValue(true, $b['ja_fechado']);
        assertSameValue($a['fechado_em'], $b['fechado_em']);
        $v = fx_vendedor(fx_pdo());
        $n = (int) fx_pdo()->query("SELECT count(*) FROM mov_fechamento_dia WHERE vendedor_id = {$v['vendedor_id']}")->fetchColumn();
        assertSameValue(1, $n);
    });
});

test('rest fechamento: dia fechado bloqueia nova venda', function () {
    fd_com_dia_limpo(function () {
        FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
        assertThrows(fn () => fd_registrar(), 'Dia fechado');
    });
});

test('rest fechamento: dia aberto não bloqueia a venda (segue para as demais validações)', function () {
    fd_com_dia_limpo(function () {
        $msg = '';
        try {
            fd_registrar();
        } catch (Throwable $e) {
            $msg = $e->getMessage();
        }
        assertTrue(strpos($msg, 'Dia fechado') === false, "não deveria bloquear por fechamento: {$msg}");
    });
});

test('rest fechamento: fechamento de ontem não bloqueia hoje', function () {
    fd_com_dia_limpo(function () {
        $v = fx_vendedor(fx_pdo());
        fx_pdo()->prepare('INSERT INTO mov_fechamento_dia (vendedor_id, data_referencia, data_hora) VALUES (?, ?, now())')
            ->execute([$v['vendedor_id'], fx_hoje(-1)]);
        assertSameValue(false, FechamentoDiaRestService::situacao(['_auth' => fd_auth()])['fechado']);
    });
});
