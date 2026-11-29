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

/** Modalidade Milhar Brinde (a mesma de fx_aposta). */
function fd_modalidade_mb(PDO $pdo): int
{
    return (int) $pdo->query(
        "SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
         WHERE trim(j.abreviacao) IN ('MB', 'MBP') ORDER BY m.modalidade_id LIMIT 1"
    )->fetchColumn();
}

/** Venda real de R$ 1 no sorteio informado. */
function fd_vender(PDO $pdo, int $sorteioId): array
{
    $vendedor = fx_vendedor($pdo);
    return BilheteRestService::registrar([
        '_auth' => fd_auth(),
        'data'  => [
            'terminal_id' => bm_terminal($pdo, $vendedor),
            'jogos'       => [[
                'sorteio_id'        => $sorteioId,
                'modalidade_id'     => fd_modalidade_mb($pdo),
                'palpites'          => ['1234'],
                'colocacao_inicial' => 1,
                'colocacao_final'   => 1,
                'valor_palpite'     => 1.00,
            ]],
        ],
    ]);
}

/** Segunda conexão (outra sessão do PostgreSQL) para testar o lock. */
function fd_outra_conexao(): PDO
{
    $cfg = require dirname(__DIR__, 2) . '/app/config/teste.php';
    return new PDO(
        "pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']}",
        $cfg['user'],
        $cfg['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

test('rest fechamento: dia começa aberto e sem resumo', function () {
    fd_com_dia_limpo(function () {
        $s = FechamentoDiaRestService::situacao(['_auth' => fd_auth()]);
        assertSameValue(false, $s['fechado']);
        assertSameValue(fx_hoje(), $s['data']);
        assertSameValue(null, $s['fechado_em']);
        assertTrue(!array_key_exists('resumo', $s), 'dia aberto não traz resumo');
    });
});

test('rest fechamento: fechar fecha o dia e devolve o resumo do dia', function () {
    fd_com_dia_limpo(function () {
        $r = FechamentoDiaRestService::fechar(['_auth' => fd_auth(), 'data' => fx_hoje()]);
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

test('rest fechamento: fechar com `data` de outro dia é recusado e não fecha nada', function () {
    fd_com_dia_limpo(function () {
        $e = null;
        try {
            FechamentoDiaRestService::fechar(['_auth' => fd_auth(), 'data' => fx_hoje(-1)]);
        } catch (Throwable $t) {
            $e = $t;
        }
        assertTrue($e instanceof BusinessException, 'BusinessException');
        assertTrue(strpos($e->getMessage(), 'O dia mudou') !== false, $e->getMessage());
        assertSameValue(false, FechamentoDiaRestService::situacao(['_auth' => fd_auth()])['fechado']);
    });
});

test('rest fechamento: reimpressão (situacao) devolve o retrato gravado, não um recálculo', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        fd_com_dia_limpo(function () use ($pdo, $id) {
            $f = FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
            // Movimento depois do fechamento (ex.: cancelamento/pagamento; aqui um insert direto).
            fx_aposta($pdo, sd_sorteio_na_data($pdo, $id, fx_hoje()));

            $s = FechamentoDiaRestService::situacao(['_auth' => fd_auth()]);
            $b = FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
            $agora = CaixaRestService::resumo(['_auth' => fd_auth()]);

            assertSameValue($f['resumo'], $s['resumo'], 'situacao = retrato do fechamento');
            assertSameValue($f['resumo'], $b['resumo'], 'fechar idempotente = mesmo retrato');
            assertSameValue(true, $s['ja_fechado']);
            assertSameValue($f['resumo']['qtde_bilhetes'] + 1, $agora['qtde_bilhetes'], 'o caixa ao vivo enxerga o novo bilhete');
        });
    });
});

test('rest fechamento: dia aberto vende; fechado bloqueia com BusinessException; sem fechamento vende de novo', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        fd_com_dia_limpo(function () use ($pdo, $id) {
            $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
            $vendido = fd_vender($pdo, $sid);
            assertTrue(!empty($vendido), 'venda com dia aberto registra o bilhete');

            FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);
            $e = null;
            try {
                fd_vender($pdo, $sid);
            } catch (Throwable $t) {
                $e = $t;
            }
            assertTrue($e instanceof BusinessException, 'bloqueio é BusinessException (mensagem chega ao app)');
            assertTrue(strpos($e->getMessage(), 'Dia fechado') !== false, $e->getMessage());

            fd_limpar();
            assertTrue(!empty(fd_vender($pdo, $sid)), 'sem fechamento a venda volta a passar');
        });
    });
});

test('rest fechamento: fechamento de ontem não bloqueia hoje', function () {
    fd_com_dia_limpo(function () {
        $v = fx_vendedor(fx_pdo());
        fx_pdo()->prepare('INSERT INTO mov_fechamento_dia (vendedor_id, data_referencia) VALUES (?, ?)')
            ->execute([$v['vendedor_id'], fx_hoje(-1)]);
        assertSameValue(false, FechamentoDiaRestService::situacao(['_auth' => fd_auth()])['fechado']);
    });
});

test('fechamento: DEFAULT de data_hora grava hora local (America/Sao_Paulo)', function () {
    fd_com_dia_limpo(function () {
        $v = fx_vendedor(fx_pdo());
        $hora = fx_pdo()->query(
            "INSERT INTO mov_fechamento_dia (vendedor_id, data_referencia) VALUES ({$v['vendedor_id']}, '" . fx_hoje(-1) . "')
             RETURNING data_hora"
        )->fetchColumn();
        $local = (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        $diff  = abs(strtotime(substr((string) $hora, 0, 19)) - strtotime($local));
        assertTrue($diff < 120, "data_hora local, diferença {$diff}s");
    });
});

test('fechamento: lock do fechamento bloqueia a venda; o da venda não bloqueia outra venda', function () {
    $v = fx_vendedor(fx_pdo())['vendedor_id'];
    $a = fd_outra_conexao();
    $b = fd_outra_conexao();
    $tentarVenda = function (PDO $conn) use ($v): bool {
        return (bool) $conn->query("SELECT pg_try_advisory_xact_lock_shared(70001, {$v})")->fetchColumn();
    };

    $a->beginTransaction();
    $b->beginTransaction();
    try {
        FechamentoDia::travarFechamento($a, $v);
        assertSameValue(false, $tentarVenda($b), 'venda espera o fechamento');
    } finally {
        $a->rollBack();
        $b->rollBack();
    }

    $a->beginTransaction();
    $b->beginTransaction();
    try {
        FechamentoDia::travarVenda($a, $v);
        assertSameValue(true, $tentarVenda($b), 'vendas do mesmo vendedor seguem em paralelo');
        $fechar = (bool) $b->query("SELECT pg_try_advisory_xact_lock(70001, {$v})")->fetchColumn();
        assertSameValue(false, $fechar, 'fechamento espera a venda em andamento');
    } finally {
        $a->rollBack();
        $b->rollBack();
    }
});
