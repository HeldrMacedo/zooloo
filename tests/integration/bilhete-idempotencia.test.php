<?php

declare(strict_types=1);

/**
 * Venda idempotente: reenviar o mesmo `registrar` com a mesma `chave_idempotencia` (resposta
 * perdida por rede) devolve o bilhete já gravado em vez de criar outro.
 */

function bi_chave(): string
{
    return 'teste-' . bin2hex(random_bytes(12));
}

/** Venda de R$ 1 (Milhar Brinde) com a chave informada. */
function bi_vender(PDO $pdo, int $sorteioId, string $chave, float $valor = 1.00): array
{
    $vendedor = fx_vendedor($pdo);
    return BilheteRestService::registrar([
        '_auth' => ['id' => $vendedor['usuario_id']],
        'data'  => [
            'terminal_id'        => bm_terminal($pdo, $vendedor),
            'chave_idempotencia' => $chave,
            'jogos'              => [[
                'sorteio_id'        => $sorteioId,
                'modalidade_id'     => fd_modalidade_mb($pdo),
                'palpites'          => ['1234'],
                'colocacao_inicial' => 1,
                'colocacao_final'   => 1,
                'valor_palpite'     => $valor,
            ]],
        ],
    ]);
}

function bi_qtde_com_chave(PDO $pdo, string $chave): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM mov_jb WHERE chave_idempotencia = ?');
    $stmt->execute([$chave]);
    return (int) $stmt->fetchColumn();
}

/** Sorteio aberto numa extração de teste; limpa extração, bilhetes e fechamento no fim. */
function bi_com_sorteio(callable $fn): void
{
    $pdo = fx_pdo();
    $extracaoId = 0;
    fd_limpar();
    try {
        [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, fx_vendedor($pdo));
        $fn($pdo, $sorteioId);
    } finally {
        fd_limpar();
        if ($extracaoId) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
    }
}

test('bilhete idempotente: mesma chave duas vezes grava um bilhete e devolve o mesmo', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        $primeiro = bi_vender($pdo, $sorteioId, $chave);
        $segundo  = bi_vender($pdo, $sorteioId, $chave);

        assertSameValue(false, $primeiro['reenvio']);
        assertSameValue(true, $segundo['reenvio']);
        assertSameValue($primeiro['jb_id'], $segundo['jb_id']);
        assertSameValue($primeiro['bilhete_numero'], $segundo['bilhete_numero']);
        assertSameValue($primeiro['string_autorizacao'], $segundo['string_autorizacao']);
        assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
    });
});

test('bilhete idempotente: chaves diferentes gravam bilhetes diferentes', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $a = bi_vender($pdo, $sorteioId, bi_chave());
        $b = bi_vender($pdo, $sorteioId, bi_chave());
        assertTrue($a['jb_id'] !== $b['jb_id'], 'cada tentativa nova é um bilhete');
    });
});

test('bilhete idempotente: reenvio devolve o bilhete mesmo com o sorteio encerrado e o dia fechado', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        $primeiro = bi_vender($pdo, $sorteioId, $chave);

        // O que mudou depois da venda não invalida a venda já gravada.
        fx_encerrar($pdo, $sorteioId);
        FechamentoDiaRestService::fechar(['_auth' => fd_auth()]);

        $reenvio = bi_vender($pdo, $sorteioId, $chave);
        assertSameValue(true, $reenvio['reenvio']);
        assertSameValue($primeiro['jb_id'], $reenvio['jb_id']);
    });
});

/**
 * Outro processo grava um bilhete com a chave e segura a transação aberta por $segundos.
 * Devolve o processo quando o INSERT já foi feito (ainda sem COMMIT).
 */
function bi_outro_processo_gravando(PDO $pdo, string $chave, float $segundos)
{
    $v = fx_vendedor($pdo);
    $terminal = bm_terminal($pdo, $v);
    $cfg = dirname(__DIR__, 2) . '/app/config/teste.php';
    $script = '$c = require ' . var_export($cfg, true) . ';'
        . '$p = new PDO("pgsql:host={$c["host"]};port={$c["port"]};dbname={$c["name"]}", $c["user"], $c["pass"],'
        . ' [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
        . '$p->beginTransaction();'
        . '$p->prepare("INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade,'
        . ' vendedor_id, bilhete_numero, data_hora, total_bilhete, comissao_valor, chave_idempotencia)'
        . ' VALUES (?, ?, ?, \'0\', 1, ?, 999998, now(), 1, 0, ?)")'
        . '->execute([' . implode(',', [$v['area_id'], $v['coletor_id'], $terminal, $v['vendedor_id']]) . ', '
        . var_export($chave, true) . ']);'
        . 'fwrite(STDOUT, "gravado\n"); fflush(STDOUT);'
        . '$p->query("SELECT pg_sleep(' . $segundos . ')"); $p->commit();';

    $proc = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $linha = trim((string) fgets($pipes[1]));
    // stderr só é lido na falha: ler antes espera o processo terminar (e confirmar a transação).
    if ($linha !== 'gravado') {
        throw new RuntimeException('processo auxiliar falhou: ' . stream_get_contents($pipes[2]));
    }
    return [$proc, $pipes];
}

test('bilhete idempotente: duas tentativas simultâneas com a mesma chave gravam um bilhete só', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        [$proc, $pipes] = bi_outro_processo_gravando($pdo, $chave, 1.5);
        try {
            // A busca pela chave não enxerga o INSERT sem COMMIT; o INSERT daqui espera no índice
            // único e, quando o outro confirma, falha e devolve o bilhete dele.
            $resposta = bi_vender($pdo, $sorteioId, $chave);
            assertSameValue(true, $resposta['reenvio']);
            assertSameValue(999998, $resposta['bilhete_numero']);
            assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $pdo->prepare('DELETE FROM mov_jb WHERE chave_idempotencia = ?')->execute([$chave]);
        }
    });
});

test('bilhete idempotente: porChave acha o bilhete do vendedor e devolve null para chave desconhecida', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        $vendido = bi_vender($pdo, $sorteioId, $chave);
        $auth = fd_auth();

        $achado = BilheteRestService::porChave(['_auth' => $auth, 'chave_idempotencia' => $chave]);
        assertSameValue($vendido['jb_id'], $achado['jb_id']);
        assertSameValue($vendido['sorteios'], $achado['sorteios']);

        assertSameValue(null, BilheteRestService::porChave(['_auth' => $auth, 'chave_idempotencia' => bi_chave()]));
    });
});

test('bilhete idempotente: venda sem chave continua funcionando e não grava chave', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $vendido = fd_vender($pdo, $sorteioId);
        assertSameValue(false, $vendido['reenvio']);
        $stmt = $pdo->prepare('SELECT chave_idempotencia FROM mov_jb WHERE jb_id = ?');
        $stmt->execute([$vendido['jb_id']]);
        assertSameValue(null, $stmt->fetchColumn());
    });
});
