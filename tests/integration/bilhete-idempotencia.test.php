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
        $pdo->exec("DELETE FROM mov_jb_descarte WHERE chave_idempotencia LIKE 'teste-%' OR chave_idempotencia LIKE 'barreira-%'");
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
        . ' VALUES (?, ?, ?, \'0\', 1, ?, 999998, now() AT TIME ZONE \'America/Sao_Paulo\', 1, 0, ?)")'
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

// ─── CR-01: vendas concorrentes (processos reais, conexões próprias) ─────────────────────────────

const CC_BARREIRA_JB      = 99001;
const CC_BARREIRA_SORTEIO = 99002;

/** Segundo vendedor da mesma área, com terminal próprio, só para os testes de corrida. */
function cc_criar_vendedor2(PDO $pdo): array
{
    $v = fx_vendedor($pdo);
    $usuario = (int) $pdo->query(
        'SELECT id FROM system_users WHERE id NOT IN (SELECT usuario_id FROM cad_vendedor WHERE usuario_id IS NOT NULL)
         ORDER BY id DESC LIMIT 1'
    )->fetchColumn();
    assertTrue($usuario > 0, 'banco teste sem system_users livre para o segundo vendedor');

    $pdo->exec("SELECT setval(pg_get_serial_sequence('cad_vendedor', 'vendedor_id'), GREATEST((SELECT MAX(vendedor_id) FROM cad_vendedor), 1))");
    $pdo->exec("SELECT setval(pg_get_serial_sequence('cad_terminal', 'terminal_id'), GREATEST((SELECT MAX(terminal_id) FROM cad_terminal), 1))");
    $ins = $pdo->prepare(
        "INSERT INTO cad_vendedor (area_id, coletor_id, nome, comissao, pode_cancelar, limite_venda, exibe_comissao,
                                   exibe_premiacao, treinamento, usuario_id, ativo)
         SELECT area_id, coletor_id, 'TESTE-CC 2', comissao, pode_cancelar, limite_venda, exibe_comissao,
                exibe_premiacao, treinamento, ?, 'S'
         FROM cad_vendedor WHERE vendedor_id = ? RETURNING vendedor_id"
    );
    $ins->execute([$usuario, $v['vendedor_id']]);
    $vendedorId = (int) $ins->fetchColumn();

    $term = $pdo->prepare(
        "INSERT INTO cad_terminal (vendedor_id, tipo, serial, multi_usuario, ativo) VALUES (?, 'APP', ?, 'N', 'S') RETURNING terminal_id"
    );
    $term->execute([$vendedorId, 'cc-' . bin2hex(random_bytes(6))]);

    return [
        'usuario_id' => $usuario, 'area_id' => $v['area_id'], 'coletor_id' => $v['coletor_id'],
        'vendedor_id' => $vendedorId, 'terminal_id' => (int) $term->fetchColumn(),
    ];
}

function cc_remover_vendedor2(PDO $pdo, int $vendedorId): void
{
    $pdo->prepare('DELETE FROM mov_jb WHERE vendedor_id = ?')->execute([$vendedorId]);
    $pdo->prepare('DELETE FROM mov_fechamento_dia WHERE vendedor_id = ?')->execute([$vendedorId]);
    $pdo->prepare('DELETE FROM cad_terminal WHERE vendedor_id = ?')->execute([$vendedorId]);
    $pdo->prepare('DELETE FROM cad_vendedor WHERE vendedor_id = ?')->execute([$vendedorId]);
}

/** Barreira nos INSERTs de vendas com chave `barreira-*`: cada um espera o advisory lock do teste. */
function cc_criar_barreira(PDO $pdo): void
{
    $pdo->exec(
        "CREATE OR REPLACE FUNCTION tst_barreira_venda() RETURNS trigger LANGUAGE plpgsql AS \$\$
         BEGIN
           IF TG_TABLE_NAME = 'mov_jb' THEN
             IF NEW.chave_idempotencia LIKE 'barreira-%' THEN PERFORM pg_advisory_xact_lock_shared(" . CC_BARREIRA_JB . "); END IF;
           ELSIF EXISTS (SELECT 1 FROM mov_jb WHERE jb_id = NEW.jb_id AND chave_idempotencia LIKE 'barreira-%') THEN
             PERFORM pg_advisory_xact_lock_shared(" . CC_BARREIRA_SORTEIO . ");
           END IF;
           RETURN NEW;
         END \$\$"
    );
    foreach (['mov_jb', 'mov_jb_sorteio'] as $tabela) {
        $pdo->exec("DROP TRIGGER IF EXISTS tst_barreira ON {$tabela}");
        $pdo->exec("CREATE TRIGGER tst_barreira BEFORE INSERT ON {$tabela} FOR EACH ROW EXECUTE FUNCTION tst_barreira_venda()");
    }
}

function cc_remover_barreira(PDO $pdo): void
{
    $pdo->exec('DROP TRIGGER IF EXISTS tst_barreira ON mov_jb');
    $pdo->exec('DROP TRIGGER IF EXISTS tst_barreira ON mov_jb_sorteio');
    $pdo->exec('DROP FUNCTION IF EXISTS tst_barreira_venda()');
    $pdo->exec("DELETE FROM mov_jb WHERE chave_idempotencia LIKE 'barreira-%'");
}

/** Sessões esperando um advisory lock (chave `bigint` ou par de `int`). */
function cc_esperando(PDO $pdo, int $classid, int $objid, int $objsubid): int
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted
         AND classid = ? AND objid = ? AND objsubid = ?"
    );
    $stmt->execute([$classid, $objid, $objsubid]);
    return (int) $stmt->fetchColumn();
}

/**
 * Espera até $minimo sessões bloqueadas no advisory lock. Falha se o prazo vence ou se todos os filhos
 * terminam antes (barreira que não fechou não pode virar teste verde por execução sequencial).
 */
function cc_esperar(PDO $pdo, array $filhos, int $classid, int $objid, int $objsubid, int $minimo, float $prazo = 30.0): void
{
    $limite = microtime(true) + $prazo;
    while (cc_esperando($pdo, $classid, $objid, $objsubid) < $minimo) {
        $vivo = false;
        foreach ($filhos as $f) {
            $vivo = $vivo || proc_get_status($f['proc'])['running'];
        }
        if (!$vivo) {
            throw new RuntimeException("barreira {$classid}/{$objid}: os filhos terminaram sem chegar a {$minimo} sessão(ões) bloqueada(s)");
        }
        if (microtime(true) > $limite) {
            throw new RuntimeException("barreira {$classid}/{$objid}: {$minimo} sessão(ões) não chegaram em {$prazo}s");
        }
        usleep(50_000);
    }
}

function cc_param_venda(array $vendedor, int $sorteioId, int $modalidadeId, ?string $chave, array $palpites = [['1234'], ['5678']]): array
{
    return [
        '_auth' => ['id' => $vendedor['usuario_id']],
        'data'  => [
            'terminal_id'        => $vendedor['terminal_id'],
            'chave_idempotencia' => $chave,
            'jogos'              => array_map(fn(array $p) => [
                'sorteio_id' => $sorteioId, 'modalidade_id' => $modalidadeId, 'palpites' => $p,
                'colocacao_inicial' => 1, 'colocacao_final' => 1, 'valor_palpite' => 1.00,
            ], $palpites),
        ],
    ];
}

function cc_iniciar(array $param): array
{
    $script = __DIR__ . '/support/venda-filho.php';
    $proc = proc_open(
        [PHP_BINARY, $script, base64_encode((string) json_encode($param))],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes
    );
    return ['proc' => $proc, 'pipes' => $pipes];
}

/** Encerra o filho se ainda vivo e fecha os pipes (idempotente). */
function cc_encerrar(array $filho): void
{
    if (is_resource($filho['proc'])) {
        if (proc_get_status($filho['proc'])['running']) {
            proc_terminate($filho['proc']);
        }
        foreach ($filho['pipes'] as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }
        proc_close($filho['proc']);
    }
}

/** Resposta do filho (a última linha JSON); filho que passa de $prazo é morto e vira erro. */
function cc_colher(array $filho, float $prazo = 60.0): array
{
    $limite = microtime(true) + $prazo;
    while (proc_get_status($filho['proc'])['running'] && microtime(true) < $limite) {
        usleep(50_000);
    }
    if (proc_get_status($filho['proc'])['running']) {
        cc_encerrar($filho);
        return ['ok' => false, 'erro' => "filho não terminou em {$prazo}s"];
    }
    $saida = trim((string) stream_get_contents($filho['pipes'][1]));
    $erro  = (string) stream_get_contents($filho['pipes'][2]);
    cc_encerrar($filho);
    $r = json_decode((string) strrchr("\n" . $saida, "\n"), true);
    return is_array($r) ? $r : ['ok' => false, 'erro' => "filho sem resposta: {$saida} {$erro}"];
}

/**
 * Dispara as vendas em processos próprios, segura $naBarreira no INSERT do cabeçalho e do item
 * (barreira) e solta juntas. As demais, do mesmo vendedor, esperam a trava de venda do vendedor
 * ($vendedorFila): o teste exige que cheguem lá antes de soltar a barreira.
 */
function cc_vender_em_paralelo(PDO $pdo, array $params, int $naBarreira, ?int $vendedorFila = null): array
{
    $trava = fd_outra_conexao();
    $trava->exec('SELECT pg_advisory_lock(' . CC_BARREIRA_JB . ')');
    $trava->exec('SELECT pg_advisory_lock(' . CC_BARREIRA_SORTEIO . ')');
    $filhos = [];
    try {
        foreach ($params as $p) {
            $filhos[] = cc_iniciar($p);
        }
        cc_esperar($pdo, $filhos, 0, CC_BARREIRA_JB, 1, $naBarreira);
        if ($vendedorFila !== null) {
            cc_esperar($pdo, $filhos, 70003, $vendedorFila, 2, count($params) - $naBarreira);
        }
        usleep(500_000); // a espera acima prova a chegada; o respiro cobre o resto da fila
        $trava->exec('SELECT pg_advisory_unlock(' . CC_BARREIRA_JB . ')');
        cc_esperar($pdo, $filhos, 0, CC_BARREIRA_SORTEIO, 1, $naBarreira, 10.0);
        $trava->exec('SELECT pg_advisory_unlock_all()');
        return array_map('cc_colher', $filhos);
    } finally {
        array_map('cc_encerrar', $filhos); // primeiro os filhos, depois as travas: nenhum vende na limpeza
        $trava->exec('SELECT pg_advisory_unlock_all()');
    }
}

/** Sorteio aberto + barreira + segundo vendedor; limpa tudo no fim. */
function cc_cenario(callable $fn): void
{
    $pdo = fx_pdo();
    $v2 = null;
    cc_remover_barreira($pdo);
    try {
        $v2 = cc_criar_vendedor2($pdo);
        cc_criar_barreira($pdo);
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) use ($fn, $v2) {
            $v1 = fx_vendedor($pdo) + ['terminal_id' => bm_terminal($pdo, fx_vendedor($pdo))];
            $fn($pdo, $sorteioId, $v1, $v2);
        });
    } finally {
        cc_remover_barreira($pdo);
        if ($v2) {
            cc_remover_vendedor2($pdo, $v2['vendedor_id']);
        }
    }
}

/** Mantém texto como está e números inteiros como int (para comparar linha do banco). */
function intval_ou_texto($v)
{
    return is_numeric($v) ? (int) $v : $v;
}

function cc_chave(): string
{
    return 'barreira-' . bin2hex(random_bytes(8));
}

test('concorrência: duas vendas simultâneas de vendedores diferentes têm IDs únicos e itens no cabeçalho certo', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1, array $v2) {
        $mod = fd_modalidade_mb($pdo);
        $chaves = [cc_chave(), cc_chave()];
        $palpites = [[['1111'], ['2222']], [['3333'], ['4444']]];
        $r = cc_vender_em_paralelo($pdo, [
            cc_param_venda($v1, $sorteioId, $mod, $chaves[0], $palpites[0]),
            cc_param_venda($v2, $sorteioId, $mod, $chaves[1], $palpites[1]),
        ], 2);

        assertSameValue([true, true], [$r[0]['ok'], $r[1]['ok']], json_encode($r));
        assertTrue($r[0]['jb_id'] !== $r[1]['jb_id'], 'jb_id repetido');

        $stmt = $pdo->prepare(
            'SELECT jb_id, COUNT(*) qtde, COUNT(DISTINCT jb_sorteio_id) distintos FROM mov_jb_sorteio WHERE jb_id IN (?, ?) GROUP BY jb_id'
        );
        $stmt->execute([$r[0]['jb_id'], $r[1]['jb_id']]);
        $itens = $stmt->fetchAll();
        assertSameValue(2, count($itens), 'cada bilhete tem os seus itens');
        foreach ($itens as $i) {
            assertSameValue([2, 2], [(int) $i['qtde'], (int) $i['distintos']]);
        }
        $total = $pdo->prepare('SELECT COUNT(DISTINCT jb_sorteio_id) FROM mov_jb_sorteio WHERE jb_id IN (?, ?)');
        $total->execute([$r[0]['jb_id'], $r[1]['jb_id']]);
        assertSameValue(4, (int) $total->fetchColumn(), 'jb_sorteio_id único entre os dois bilhetes');

        $pal = $pdo->prepare('SELECT COUNT(*) FROM mov_jb_sort_palpite WHERE jb_id IN (?, ?)');
        $pal->execute([$r[0]['jb_id'], $r[1]['jb_id']]);
        assertSameValue(4, (int) $pal->fetchColumn(), 'a apuração não duplica palpites');

        // cada item e cada palpite apurado pertence ao cabeçalho (chave, vendedor) que o vendeu
        foreach ([0 => $v1, 1 => $v2] as $k => $vend) {
            $cab = $pdo->prepare('SELECT chave_idempotencia, vendedor_id FROM mov_jb WHERE jb_id = ?');
            $cab->execute([$r[$k]['jb_id']]);
            assertSameValue([$chaves[$k], $vend['vendedor_id']], array_values(array_map('intval_ou_texto', $cab->fetch())));
            $itens = $pdo->prepare('SELECT palpites FROM mov_jb_sorteio WHERE jb_id = ? ORDER BY palpites');
            $itens->execute([$r[$k]['jb_id']]);
            assertSameValue(array_merge(...$palpites[$k]), $itens->fetchAll(PDO::FETCH_COLUMN), 'itens do bilhete ' . $k);
            $ap = $pdo->prepare('SELECT palpite FROM mov_jb_sort_palpite WHERE jb_id = ? ORDER BY palpite');
            $ap->execute([$r[$k]['jb_id']]);
            assertSameValue(array_merge(...$palpites[$k]), $ap->fetchAll(PDO::FETCH_COLUMN), 'palpites apurados do bilhete ' . $k);
        }
    });
});

test('concorrência: mesmo vendedor, chaves diferentes, números distintos e consecutivos no dia', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1) {
        $mod = fd_modalidade_mb($pdo);
        $r = cc_vender_em_paralelo($pdo, [
            cc_param_venda($v1, $sorteioId, $mod, cc_chave(), [['1234']]),
            cc_param_venda($v1, $sorteioId, $mod, cc_chave(), [['5678']]),
        ], 1, $v1['vendedor_id']);

        assertSameValue([true, true], [$r[0]['ok'], $r[1]['ok']], json_encode($r));
        assertTrue($r[0]['jb_id'] !== $r[1]['jb_id'], 'dois bilhetes');
        $numeros = [$r[0]['bilhete_numero'], $r[1]['bilhete_numero']];
        sort($numeros);
        assertSameValue($numeros[0] + 1, $numeros[1], 'números consecutivos: ' . json_encode($numeros));
    });
});

test('concorrência: mesmo vendedor e mesma chave simultâneos gravam um bilhete só e devolvem o mesmo comprovante', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1) {
        $mod = fd_modalidade_mb($pdo);
        $chave = cc_chave();
        $r = cc_vender_em_paralelo($pdo, [
            cc_param_venda($v1, $sorteioId, $mod, $chave, [['1234']]),
            cc_param_venda($v1, $sorteioId, $mod, $chave, [['1234']]),
        ], 1, $v1['vendedor_id']);

        assertSameValue([true, true], [$r[0]['ok'], $r[1]['ok']], json_encode($r));
        assertSameValue($r[0]['jb_id'], $r[1]['jb_id']);
        $a = $r[0]['resposta'];
        $b = $r[1]['resposta'];
        unset($a['reenvio'], $b['reenvio']);
        assertSameValue($a, $b, 'mesmo comprovante nas duas respostas');
        assertSameValue($r[0]['bilhete_numero'], $r[1]['bilhete_numero']);
        assertSameValue(1, count(array_filter($r, fn($x) => $x['reenvio'] === false)), 'só uma grava; a outra é reenvio');
        assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
        $itens = $pdo->prepare('SELECT COUNT(*) FROM mov_jb_sorteio WHERE jb_id = ?');
        $itens->execute([$r[0]['jb_id']]);
        assertSameValue(1, (int) $itens->fetchColumn(), 'um único conjunto de sorteios');
    });
});

test('concorrência: número diário recomeça no dia seguinte e ignora bilhetes de outros dias', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $v = fx_vendedor($pdo);
        $term = bm_terminal($pdo, $v);
        $ontem = $pdo->prepare(
            "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                                 bilhete_numero, data_hora, total_bilhete, comissao_valor, chave_idempotencia)
             VALUES (?, ?, ?, '0', 1, ?, 4321, ?, 1, 0, ?) RETURNING jb_id"
        );
        $ontem->execute([$v['area_id'], $v['coletor_id'], $term, $v['vendedor_id'], fx_hoje(-1) . ' 12:00:00', bi_chave()]);
        $ontemId = (int) $ontem->fetchColumn();
        try {
            $max = $pdo->prepare('SELECT COALESCE(MAX(bilhete_numero), 0) FROM mov_jb WHERE vendedor_id = ? AND data_hora >= ?');
            $max->execute([$v['vendedor_id'], fx_hoje()]);
            $esperado = (int) $max->fetchColumn() + 1;

            $venda = bi_vender($pdo, $sorteioId, bi_chave());
            assertSameValue($esperado, $venda['bilhete_numero']);
            assertTrue($venda['bilhete_numero'] < 4321, 'não herda o número de ontem');
        } finally {
            $pdo->prepare('DELETE FROM mov_jb WHERE jb_id = ?')->execute([$ontemId]);
        }
    });
});

function cc_proximo_id(PDO $pdo, string $tabela, string $pk): int
{
    return (int) $pdo->query("SELECT nextval(pg_get_serial_sequence('{$tabela}', '{$pk}'))")->fetchColumn();
}

test('concorrência: migration das sequências sobe acima do maior ID, não recua e é idempotente', function () {
    $pdo = fx_pdo();
    $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/app/migrations/2026-12-21_mov_jb_sequencias.sql');
    $v = fx_vendedor($pdo);
    $alto = cc_proximo_id($pdo, 'mov_jb', 'jb_id') + 5000;
    $pdo->prepare(
        "INSERT INTO mov_jb (jb_id, area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                             bilhete_numero, data_hora, total_bilhete, comissao_valor)
         VALUES (?, ?, ?, ?, '0', 1, ?, 999996, now() AT TIME ZONE 'America/Sao_Paulo', 1, 0)"
    )->execute([$alto, $v['area_id'], $v['coletor_id'], bm_terminal($pdo, $v), $v['vendedor_id']]);
    try {
        // ID explícito acima da sequência (o que o MAX+1 antigo deixava): a migration alinha acima dele
        $pdo->exec($sql);
        $depois = cc_proximo_id($pdo, 'mov_jb', 'jb_id');
        assertSameValue($alto + 1, $depois, 'próxima emissão logo acima do maior ID existente');

        // reaplicar não recua nem avança além do que foi emitido
        $pdo->exec($sql);
        assertSameValue($depois + 1, cc_proximo_id($pdo, 'mov_jb', 'jb_id'));

        // transação desfeita não repete ID: a sequência segue em frente
        $pdo->beginTransaction();
        $dentro = cc_proximo_id($pdo, 'mov_jb', 'jb_id');
        $pdo->rollBack();
        assertTrue(cc_proximo_id($pdo, 'mov_jb', 'jb_id') > $dentro, 'ID de transação desfeita não volta');
    } finally {
        $pdo->prepare('DELETE FROM mov_jb WHERE jb_id = ?')->execute([$alto]);
    }
});

test('concorrência: migration alinha mov_jb_sorteio e mov_jb_sort_palpite atrás do MAX e não recua a que está adiante', function () {
    $pdo = fx_pdo();
    $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/app/migrations/2026-12-21_mov_jb_sequencias.sql');
    try {
        // venda própria: garante itens e palpites (MAX > 0) mesmo num banco sem movimento; o sorteio é removido no fim
        bi_com_sorteio(function (PDO $pdo, int $sorteioId) use ($sql) {
            bi_vender($pdo, $sorteioId, bi_chave());
            foreach ([['mov_jb_sorteio', 'jb_sorteio_id'], ['mov_jb_sort_palpite', 'jb_palpites_id']] as [$tabela, $pk]) {
                $maior = (int) $pdo->query("SELECT COALESCE(MAX({$pk}), 0) FROM {$tabela}")->fetchColumn();
                assertTrue($maior > 0, "{$tabela} sem linhas");
                // sequência atrás do MAX (o que o MAX+1 explícito deixa): a migration sobe acima dele
                $pdo->exec("SELECT setval(pg_get_serial_sequence('{$tabela}', '{$pk}'), 1, false)");
                $pdo->exec($sql);
                assertSameValue($maior + 1, cc_proximo_id($pdo, $tabela, $pk), "{$tabela}: sequência atrasada volta a ficar acima do MAX");

                // sequência adiante do MAX: não recua
                $alto = $maior + 9000;
                $pdo->exec("SELECT setval(pg_get_serial_sequence('{$tabela}', '{$pk}'), {$alto})");
                $pdo->exec($sql);
                assertSameValue($alto + 1, cc_proximo_id($pdo, $tabela, $pk), "{$tabela}: sequência adiantada não recua");
            }
        });
    } finally {
        $pdo->exec($sql); // se uma asserção falhou com a sequência atrasada, deixa o banco alinhado
    }
});

test('concorrência: venda que falha depois do cabeçalho não deixa registro parcial e a próxima venda grava', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = 'falha-' . bin2hex(random_bytes(6));
        $pdo->exec(
            "CREATE OR REPLACE FUNCTION tst_falha_item() RETURNS trigger LANGUAGE plpgsql AS \$\$
             BEGIN
               IF EXISTS (SELECT 1 FROM mov_jb WHERE jb_id = NEW.jb_id AND chave_idempotencia LIKE 'falha-%') THEN
                 RAISE EXCEPTION 'falha de teste no item';
               END IF;
               RETURN NEW;
             END \$\$"
        );
        $pdo->exec('DROP TRIGGER IF EXISTS tst_falha ON mov_jb_sorteio');
        $pdo->exec('CREATE TRIGGER tst_falha BEFORE INSERT ON mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION tst_falha_item()');
        try {
            assertThrows(fn() => bi_vender($pdo, $sorteioId, $chave), 'falha de teste no item');
            assertSameValue(0, bi_qtde_com_chave($pdo, $chave), 'cabeçalho desfeito junto com o item');
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS tst_falha ON mov_jb_sorteio');
            $pdo->exec('DROP FUNCTION IF EXISTS tst_falha_item()');
        }
        $depois = bi_vender($pdo, $sorteioId, bi_chave());
        assertSameValue(false, $depois['reenvio']);
    });
});

test('concorrência: venda depois de ID explícito alto usa ID acima dele (sequência adiantada pela migration)', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $v = fx_vendedor($pdo);
        $alto = cc_proximo_id($pdo, 'mov_jb', 'jb_id') + 7000;
        $pdo->prepare(
            "INSERT INTO mov_jb (jb_id, area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                                 bilhete_numero, data_hora, total_bilhete, comissao_valor)
             VALUES (?, ?, ?, ?, '0', 1, ?, 999995, now() AT TIME ZONE 'America/Sao_Paulo', 1, 0)"
        )->execute([$alto, $v['area_id'], $v['coletor_id'], bm_terminal($pdo, $v), $v['vendedor_id']]);
        try {
            $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/app/migrations/2026-12-21_mov_jb_sequencias.sql'));
            $venda = bi_vender($pdo, $sorteioId, bi_chave());
            assertTrue($venda['jb_id'] > $alto, 'ID da venda acima do ID explícito');
        } finally {
            $pdo->prepare('DELETE FROM mov_jb WHERE jb_id = ?')->execute([$alto]);
        }
    });
});

// ─── CR-07: descarte conclusivo ──────────────────────────────────────────────────────────────────

function cd_resolver(array $vendedor, string $chave): array
{
    return BilheteRestService::resolverPendencia([
        '_auth' => ['id' => $vendedor['usuario_id']], 'chave_idempotencia' => $chave,
    ]);
}

test('descarte: sem bilhete fica descartada, repetido é estável e a gravação tardia é recusada', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        $v = fx_vendedor($pdo);

        assertSameValue(['estado' => 'descartada'], cd_resolver($v, $chave));
        assertSameValue(['estado' => 'descartada'], cd_resolver($v, $chave));
        assertThrows(fn () => bi_vender($pdo, $sorteioId, $chave), 'Esta venda foi descartada');
        assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
        // porChave segue somente leitura, sem estado de descarte.
        assertSameValue(null, BilheteRestService::porChave(['_auth' => fd_auth(), 'chave_idempotencia' => $chave]));
    });
});

test('descarte: venda já gravada (resposta perdida) volta confirmada com o bilhete', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        $vendido = bi_vender($pdo, $sorteioId, $chave);

        $r = cd_resolver(fx_vendedor($pdo), $chave);
        assertSameValue('confirmada', $r['estado']);
        assertSameValue($vendido['jb_id'], $r['bilhete']['jb_id']);
        assertSameValue($vendido['sorteios'], $r['bilhete']['sorteios']);
        // A consulta não marcou descarte: o reenvio continua devolvendo o bilhete.
        assertSameValue(true, bi_vender($pdo, $sorteioId, $chave)['reenvio']);
    });
});

test('descarte: chave ausente ou inválida é recusada', function () {
    assertThrows(fn () => cd_resolver(fx_vendedor(fx_pdo()), ''), 'chave_idempotencia é obrigatória');
    assertThrows(fn () => cd_resolver(fx_vendedor(fx_pdo()), 'a b'), 'chave_idempotencia inválida');
});

test('descarte: a mesma chave de outro vendedor não é afetada', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1, array $v2) {
        $chave = bi_chave();
        assertSameValue(['estado' => 'descartada'], cd_resolver($v1, $chave));

        $venda = BilheteRestService::registrar(cc_param_venda($v2, $sorteioId, fd_modalidade_mb($pdo), $chave));
        assertSameValue(false, $venda['reenvio']);
        assertSameValue('confirmada', cd_resolver($v2, $chave)['estado']);
        assertSameValue(['estado' => 'descartada'], cd_resolver($v1, $chave));
    });
});

test('descarte concorrente: registrar na frente grava e o descarte vê o bilhete', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1) {
        $chave = cc_chave();
        $trava = fd_outra_conexao();
        $trava->exec('SELECT pg_advisory_lock(' . CC_BARREIRA_JB . ')');
        $filhos = [];
        try {
            $filhos[] = cc_iniciar(cc_param_venda($v1, $sorteioId, fd_modalidade_mb($pdo), $chave));
            cc_esperar($pdo, $filhos, 0, CC_BARREIRA_JB, 1, 1);
            $filhos[] = cc_iniciar(['__metodo' => 'resolverPendencia', '_auth' => ['id' => $v1['usuario_id']], 'chave_idempotencia' => $chave]);
            cc_esperar($pdo, $filhos, 70003, $v1['vendedor_id'], 2, 1);
            $trava->exec('SELECT pg_advisory_unlock_all()');
            [$venda, $descarte] = array_map('cc_colher', $filhos);
        } finally {
            array_map('cc_encerrar', $filhos);
            $trava->exec('SELECT pg_advisory_unlock_all()');
        }
        assertSameValue([true, true], [$venda['ok'], $descarte['ok']], json_encode([$venda, $descarte]));
        assertSameValue('confirmada', $descarte['resposta']['estado']);
        assertSameValue($venda['jb_id'], $descarte['resposta']['bilhete']['jb_id']);
        assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
    });
});

test('descarte concorrente: descarte na frente impede a gravação', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1) {
        $chave = bi_chave();
        $trava = fd_outra_conexao();
        $trava->exec("SELECT pg_advisory_lock(70003, {$v1['vendedor_id']})");
        $filhos = [];
        try {
            $filhos[] = cc_iniciar(['__metodo' => 'resolverPendencia', '_auth' => ['id' => $v1['usuario_id']], 'chave_idempotencia' => $chave]);
            cc_esperar($pdo, $filhos, 70003, $v1['vendedor_id'], 2, 1);
            $filhos[] = cc_iniciar(cc_param_venda($v1, $sorteioId, fd_modalidade_mb($pdo), $chave));
            cc_esperar($pdo, $filhos, 70003, $v1['vendedor_id'], 2, 2);
            $trava->exec('SELECT pg_advisory_unlock_all()');
            [$descarte, $venda] = array_map('cc_colher', $filhos);
        } finally {
            array_map('cc_encerrar', $filhos);
            $trava->exec('SELECT pg_advisory_unlock_all()');
        }
        assertSameValue('descartada', $descarte['resposta']['estado'] ?? null, json_encode($descarte));
        assertSameValue(false, $venda['ok'], json_encode($venda));
        assertContainsText('Esta venda foi descartada', $venda['erro']);
        assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
    });
});

/** O vínculo do usuário passa para o outro vendedor (o anterior fica inativo). */
function cd_trocar_vinculo_sql(array $de, array $para): string
{
    return "UPDATE cad_vendedor SET ativo = 'N' WHERE vendedor_id = {$de['vendedor_id']};
            UPDATE cad_vendedor SET usuario_id = {$de['usuario_id']} WHERE vendedor_id = {$para['vendedor_id']};";
}

function cd_nao_e_de_negocio(callable $fn): void
{
    try {
        $fn();
    } catch (Exception $e) {
        assertTrue(!$e instanceof BusinessException, 'erro técnico (500, pendência mantida), não recusa: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('esperava erro');
}

test('CR-15: reenvio de venda gravada com o vendedor desativado não vira recusa de negócio', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        $v = fx_vendedor($pdo);
        bi_vender($pdo, $sorteioId, $chave);
        $param = cc_param_venda($v + ['terminal_id' => bm_terminal($pdo, $v)], $sorteioId, fd_modalidade_mb($pdo), $chave, [['1234']]);
        $pdo->exec("UPDATE cad_vendedor SET ativo = 'N' WHERE vendedor_id = {$v['vendedor_id']}");
        try {
            cd_nao_e_de_negocio(fn () => BilheteRestService::registrar($param));
        } finally {
            $pdo->exec("UPDATE cad_vendedor SET ativo = 'S' WHERE vendedor_id = {$v['vendedor_id']}");
        }
    });
});

test('CR-15: falha ao montar a resposta depois do commit não vira recusa de negócio', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1, array $v2) {
        $chave = 'troca-' . bin2hex(random_bytes(8));
        $pdo->exec(
            "CREATE OR REPLACE FUNCTION tst_troca_vinculo() RETURNS trigger LANGUAGE plpgsql AS \$\$
             BEGIN " . cd_trocar_vinculo_sql($v1, $v2) . " RETURN NEW; END \$\$;
             CREATE TRIGGER tst_troca AFTER INSERT ON mov_jb FOR EACH ROW
             WHEN (NEW.chave_idempotencia LIKE 'troca-%') EXECUTE FUNCTION tst_troca_vinculo()"
        );
        try {
            cd_nao_e_de_negocio(fn () => BilheteRestService::registrar(cc_param_venda($v1, $sorteioId, fd_modalidade_mb($pdo), $chave)));
            assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS tst_troca ON mov_jb; DROP FUNCTION IF EXISTS tst_troca_vinculo()');
            $pdo->exec("UPDATE cad_vendedor SET ativo = 'S' WHERE vendedor_id = {$v1['vendedor_id']}");
        }
    });
});

test('descarte concorrente: vínculo do vendedor que muda durante a espera não descarta no cadastro antigo', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1, array $v2) {
        $chave = bi_chave();
        $trava = fd_outra_conexao();
        $trava->exec("SELECT pg_advisory_lock(70003, {$v1['vendedor_id']})");
        $filhos = [];
        try {
            $filhos[] = cc_iniciar(['__metodo' => 'resolverPendencia', '_auth' => ['id' => $v1['usuario_id']], 'chave_idempotencia' => $chave]);
            cc_esperar($pdo, $filhos, 70003, $v1['vendedor_id'], 2, 1);
            $pdo->exec(cd_trocar_vinculo_sql($v1, $v2));
            $trava->exec('SELECT pg_advisory_unlock_all()');
            $r = cc_colher($filhos[0]);
        } finally {
            array_map('cc_encerrar', $filhos);
            $trava->exec('SELECT pg_advisory_unlock_all()');
            $pdo->exec("UPDATE cad_vendedor SET ativo = 'S' WHERE vendedor_id = {$v1['vendedor_id']}");
        }
        assertSameValue(false, $r['ok'], json_encode($r));
        assertContainsText('mudou', $r['erro']);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM mov_jb_descarte WHERE chave_idempotencia = ?');
        $stmt->execute([$chave]);
        assertSameValue(0, (int) $stmt->fetchColumn());
    });
});

test('descarte: reenvio recusado não encerra a chave; só o descarte barra a requisição atrasada', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        $v = fx_vendedor($pdo);
        $anterior = $pdo->query("SELECT limite_venda FROM cad_vendedor WHERE vendedor_id = {$v['vendedor_id']}")->fetchColumn();
        $limite = $pdo->prepare('UPDATE cad_vendedor SET limite_venda = ? WHERE vendedor_id = ?');
        try {
            $limite->execute([0.50, $v['vendedor_id']]);
            assertThrows(fn () => bi_vender($pdo, $sorteioId, $chave), 'excede o limite de venda');
            assertSameValue(['estado' => 'descartada'], cd_resolver($v, $chave));
            $limite->execute([$anterior, $v['vendedor_id']]);
            assertThrows(fn () => bi_vender($pdo, $sorteioId, $chave), 'Esta venda foi descartada');
            assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
        } finally {
            $limite->execute([$anterior, $v['vendedor_id']]);
        }
    });
});

// ─── B27: vendedor esperado (vínculo do usuário trocado de A para B) ─────────────────────────────

const VE_CONFLITO = 'ligado a outro vendedor';

/** Parâmetros das três chamadas da pendência, com o vendedor que o app gravou como dono. */
function ve_params(array $v, int $sorteioId, int $modalidadeId, string $chave, $esperado): array
{
    $venda = cc_param_venda($v, $sorteioId, $modalidadeId, $chave);
    $venda['data']['vendedor_esperado'] = $esperado;
    $plano = ['_auth' => ['id' => $v['usuario_id']], 'chave_idempotencia' => $chave, 'vendedor_esperado' => $esperado];
    return ['registrar' => $venda, 'porChave' => $plano, 'resolverPendencia' => $plano];
}

/** Exige o conflito: 409, mensagem sem identificar nenhum dos vendedores. */
function ve_exigir_conflito(string $metodo, array $param, array $vendedores): void
{
    http_response_code(200);
    try {
        BilheteRestService::$metodo($param);
    } catch (BusinessException $e) {
        assertContainsText(VE_CONFLITO, $e->getMessage(), $metodo);
        assertSameValue(409, http_response_code(), $metodo);
        foreach ($vendedores as $v) {
            assertTrue(strpos($e->getMessage(), (string) $v['vendedor_id']) === false, "{$metodo}: a mensagem não cita vendedor");
        }
        return;
    } finally {
        http_response_code(200);
    }
    throw new RuntimeException("{$metodo}: esperava conflito de vendedor");
}

function ve_descartes(PDO $pdo, string $chave): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM mov_jb_descarte WHERE chave_idempotencia = ?');
    $stmt->execute([$chave]);
    return (int) $stmt->fetchColumn();
}

/** Devolve o usuário ao vendedor A, como o cadastro faria. */
function ve_voltar(PDO $pdo, array $a, array $b): void
{
    $pdo->exec("UPDATE cad_vendedor SET usuario_id = {$b['usuario_id']} WHERE vendedor_id = {$b['vendedor_id']};
                UPDATE cad_vendedor SET ativo = 'S' WHERE vendedor_id = {$a['vendedor_id']};");
}

test('vendedor esperado: transferido de A para B, nada é vendido, mostrado nem descartado; de volta a A acha o bilhete único', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $a, array $b) {
        $mod = fd_modalidade_mb($pdo);
        $gravada = bi_chave();
        $perdida = bi_chave();
        $pGravada = ve_params($a, $sorteioId, $mod, $gravada, $a['vendedor_id']);
        $pPerdida = ve_params($a, $sorteioId, $mod, $perdida, $a['vendedor_id']);
        try {
            $venda = BilheteRestService::registrar($pGravada['registrar']);
            assertSameValue(false, $venda['reenvio']);

            $pdo->exec(cd_trocar_vinculo_sql($a, $b));
            foreach ([$pGravada, $pPerdida] as $params) {
                foreach ($params as $metodo => $param) {
                    ve_exigir_conflito($metodo, $param, [$a, $b]);
                }
            }
            assertSameValue([1, 0], [bi_qtde_com_chave($pdo, $gravada), bi_qtde_com_chave($pdo, $perdida)]);
            assertSameValue([0, 0], [ve_descartes($pdo, $gravada), ve_descartes($pdo, $perdida)]);

            ve_voltar($pdo, $a, $b);
            $reenvio = BilheteRestService::registrar($pGravada['registrar']);
            assertSameValue([true, $venda['jb_id']], [$reenvio['reenvio'], $reenvio['jb_id']]);
            assertSameValue($venda['jb_id'], BilheteRestService::porChave($pGravada['porChave'])['jb_id']);
            assertSameValue('confirmada', BilheteRestService::resolverPendencia($pGravada['resolverPendencia'])['estado']);
            assertSameValue(1, bi_qtde_com_chave($pdo, $gravada));
            assertSameValue(['estado' => 'descartada'], BilheteRestService::resolverPendencia($pPerdida['resolverPendencia']));
        } finally {
            ve_voltar($pdo, $a, $b);
        }
    });
});

test('vendedor esperado: vínculo que muda durante a espera da trava responde conflito, com e sem bilhete gravado', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $a, array $b) {
        $mod = fd_modalidade_mb($pdo);
        foreach (['registrar', 'resolverPendencia'] as $metodo) {
            foreach ([false, true] as $gravaNaEspera) {
                $caso = $metodo . ($gravaNaEspera ? ' com bilhete' : ' sem bilhete');
                $chave = bi_chave();
                $param = ve_params($a, $sorteioId, $mod, $chave, $a['vendedor_id'])[$metodo] + ['__metodo' => $metodo];
                $trava = fd_outra_conexao();
                $trava->exec("SELECT pg_advisory_lock(70003, {$a['vendedor_id']})");
                $filho = cc_iniciar($param);
                try {
                    cc_esperar($pdo, [$filho], 70003, $a['vendedor_id'], 2, 1);
                    if ($gravaNaEspera) {
                        $pdo->prepare(
                            "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                                                 bilhete_numero, data_hora, total_bilhete, comissao_valor, chave_idempotencia)
                             VALUES (?, ?, ?, '0', 1, ?, 999994, now() AT TIME ZONE 'America/Sao_Paulo', 1, 0, ?)"
                        )->execute([$a['area_id'], $a['coletor_id'], $a['terminal_id'], $a['vendedor_id'], $chave]);
                    }
                    $pdo->exec(cd_trocar_vinculo_sql($a, $b));
                    $trava->exec('SELECT pg_advisory_unlock_all()');
                    $r = cc_colher($filho);
                } finally {
                    cc_encerrar($filho);
                    $trava->exec('SELECT pg_advisory_unlock_all()');
                    ve_voltar($pdo, $a, $b);
                }
                $gravados = bi_qtde_com_chave($pdo, $chave);
                $pdo->prepare('DELETE FROM mov_jb WHERE chave_idempotencia = ?')->execute([$chave]); // sem item: a limpeza da extração não o acha
                assertSameValue([false, 409], [$r['ok'], $r['http'] ?? null], $caso . ' ' . json_encode($r));
                assertContainsText(VE_CONFLITO, $r['erro'], $caso);
                assertSameValue($gravaNaEspera ? 1 : 0, $gravados, $caso);
                assertSameValue(0, ve_descartes($pdo, $chave), $caso);
            }
        }
    });
});

test('vendedor esperado: vínculo que muda na espera do cadastro (última trava) não vende nem descarta, e o conflito vem antes da versão do app', function () {
    // Mínima 999 e filho sem versão: sem a ordem certa, a venda responderia "desatualizada" (422).
    av_com_config(999, null, null, fn () => cc_cenario(function (PDO $pdo, int $sorteioId, array $a, array $b) {
        foreach (['registrar', 'resolverPendencia'] as $metodo) {
            $chave = bi_chave();
            $param = ve_params($a, $sorteioId, fd_modalidade_mb($pdo), $chave, $a['vendedor_id'])[$metodo] + ['__metodo' => $metodo];
            $outra = fd_outra_conexao();
            $pid = (int) $outra->query('SELECT pg_backend_pid()')->fetchColumn();
            $outra->beginTransaction();
            $outra->exec(cd_trocar_vinculo_sql($a, $b)); // sem commit: o filho para no FOR SHARE do vendedor
            $filho = cc_iniciar($param);
            try {
                $limite = microtime(true) + 30;
                while (!$pdo->query("SELECT 1 FROM pg_stat_activity WHERE {$pid} = ANY(pg_blocking_pids(pid))")->fetchColumn()) {
                    assertTrue(proc_get_status($filho['proc'])['running'], "{$metodo}: terminou sem esperar o cadastro");
                    assertTrue(microtime(true) < $limite, "{$metodo}: não chegou à trava do cadastro");
                    usleep(50_000);
                }
                $outra->commit();
                $r = cc_colher($filho);
            } finally {
                cc_encerrar($filho);
                if ($outra->inTransaction()) {
                    $outra->rollBack();
                }
                ve_voltar($pdo, $a, $b);
            }
            assertSameValue([false, 409], [$r['ok'], $r['http'] ?? null], $metodo . ' ' . json_encode($r));
            assertSameValue([0, 0], [bi_qtde_com_chave($pdo, $chave), ve_descartes($pdo, $chave)], $metodo);
        }
    }));
});

test('vendedor esperado: vínculo que muda depois do commit responde conflito e o bilhete fica em A', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $a, array $b) {
        $chave = 'troca-' . bin2hex(random_bytes(8));
        $param = ve_params($a, $sorteioId, fd_modalidade_mb($pdo), $chave, $a['vendedor_id'])['registrar'];
        $pdo->exec(
            "CREATE OR REPLACE FUNCTION tst_troca_vinculo() RETURNS trigger LANGUAGE plpgsql AS \$\$
             BEGIN " . cd_trocar_vinculo_sql($a, $b) . " RETURN NEW; END \$\$;
             CREATE TRIGGER tst_troca AFTER INSERT ON mov_jb FOR EACH ROW
             WHEN (NEW.chave_idempotencia LIKE 'troca-%') EXECUTE FUNCTION tst_troca_vinculo()"
        );
        try {
            ve_exigir_conflito('registrar', $param, [$a, $b]);
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS tst_troca ON mov_jb; DROP FUNCTION IF EXISTS tst_troca_vinculo()');
            ve_voltar($pdo, $a, $b);
        }
        $reenvio = BilheteRestService::registrar($param);
        assertSameValue(true, $reenvio['reenvio']);
        assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
    });
});

test('vendedor esperado: pedido antigo, sem o campo, continua valendo pelo vendedor autenticado', function () {
    cc_cenario(function (PDO $pdo, int $sorteioId, array $a, array $b) {
        $chave = bi_chave();
        $venda = BilheteRestService::registrar(cc_param_venda($a, $sorteioId, fd_modalidade_mb($pdo), $chave));
        try {
            $pdo->exec(cd_trocar_vinculo_sql($a, $b));
            assertSameValue(null, BilheteRestService::porChave(['_auth' => ['id' => $a['usuario_id']], 'chave_idempotencia' => $chave]));
            assertSameValue(['estado' => 'descartada'], cd_resolver($a, $chave)); // limite conhecido do app antigo
        } finally {
            ve_voltar($pdo, $a, $b);
        }
        assertSameValue($venda['jb_id'], cd_resolver($a, $chave)['bilhete']['jb_id']);
    });
});

test('vendedor esperado: valor malformado é recusado, nunca tratado como ausente', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $v = fx_vendedor($pdo);
        $v += ['terminal_id' => bm_terminal($pdo, $v)];
        $chave = bi_chave();
        foreach (['', 'abc', 0, -1, 1.5, false, true, [1], '99999999999999999999'] as $valor) {
            foreach (ve_params($v, $sorteioId, fd_modalidade_mb($pdo), $chave, $valor) as $metodo => $param) {
                assertThrows(fn () => BilheteRestService::$metodo($param), 'vendedor_esperado inválido');
            }
        }
        assertSameValue([0, 0], [bi_qtde_com_chave($pdo, $chave), ve_descartes($pdo, $chave)]);
        // Texto numérico é aceito como o inteiro.
        $ok = ve_params($v, $sorteioId, fd_modalidade_mb($pdo), $chave, (string) $v['vendedor_id']);
        assertSameValue(false, BilheteRestService::registrar($ok['registrar'])['reenvio']);
    });
});

// ─── B26: descarte sem prazo ─────────────────────────────────────────────────────────────────────

test('descarte: chave descartada há anos continua recusada (sem expurgo)', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $chave = bi_chave();
        cd_resolver(fx_vendedor($pdo), $chave);
        $pdo->prepare("UPDATE mov_jb_descarte SET descartado_em = '2000-01-01' WHERE chave_idempotencia = ?")->execute([$chave]);
        assertThrows(fn () => bi_vender($pdo, $sorteioId, $chave), 'Esta venda foi descartada');
        assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
    });
});

test('sequência B69: palpite gravado pelo model intercalado com a trigger não colide nem usa o máximo', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $jb = (int) bi_vender($pdo, $sorteioId, bi_chave())['jb_id'];
        $idsDaVenda = fn (int $id) => array_map('intval', $pdo->query(
            "SELECT jb_palpites_id FROM mov_jb_sort_palpite WHERE jb_id = {$id}"
        )->fetchAll(PDO::FETCH_COLUMN));
        $modelo = $pdo->query("SELECT * FROM mov_jb_sort_palpite WHERE jb_id = {$jb} LIMIT 1")->fetch();
        unset($modelo['jb_palpites_id']);
        $peloModel = function () use ($modelo): int {
            TTransaction::open('permission');
            try {
                $palpite = new MovJbSortPalpite;
                $palpite->fromArray($modelo);
                $palpite->store();
                TTransaction::close();
                return (int) $palpite->jb_palpites_id;
            } catch (Throwable $e) {
                TTransaction::rollback();
                throw $e;
            }
        };

        $ids = $idsDaVenda($jb);
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $peloModel();
            array_push($ids, ...$idsDaVenda((int) bi_vender($pdo, $sorteioId, bi_chave())['jb_id']));
        }
        assertSameValue(count($ids), count(array_unique($ids)), 'ID repetido: ' . json_encode($ids));

        // Apagar o maior ID distingue a sequência do MAX + 1, que o devolveria de novo.
        $ultimo = $peloModel();
        $pdo->exec("DELETE FROM mov_jb_sort_palpite WHERE jb_palpites_id = {$ultimo}");
        assertTrue($peloModel() > $ultimo, 'o ID apagado foi reaproveitado');
    });
});

test('concorrência B19: vendas instantâneas simultâneas de dois vendedores respeitam o limite somado do dia', function () {
    // 1 colocação, 90 dezenas a R$ 1: cada prêmio vale 60 e só um cabe no limite do dia.
    // A modalidade fica por dentro: ela precisa dos bilhetes do segundo vendedor para achar os sorteios que apaga.
    cc_cenario(function (PDO $pdo, int $sorteioId, array $v1, array $v2) {
        ji_com_modalidade(39, function (PDO $pdo, int $m) use ($v1, $v2) {
            $trava = fd_outra_conexao();
            $chave = "hashtext('func_sorteio_milhar_instanaea')";
            $trava->exec("SELECT pg_advisory_lock({$chave})");
            $id = $pdo->query("SELECT ({$chave}::bigint >> 32) & 4294967295 AS classid, {$chave}::bigint & 4294967295 AS objid")->fetch();
            $filhos = [];
            try {
                foreach ([$v1, $v2] as $v) {
                    $param = cc_param_venda($v, 0, $m, bi_chave(), [ji_numeros(2, 90)]);
                    $param['data']['jogos'][0]['rateado'] = false;
                    $filhos[] = cc_iniciar($param);
                }
                cc_esperar($pdo, $filhos, (int) $id['classid'], (int) $id['objid'], 1, 2);
                $trava->exec('SELECT pg_advisory_unlock_all()');
                $r = array_map('cc_colher', $filhos);
            } finally {
                array_map('cc_encerrar', $filhos);
                $trava->exec('SELECT pg_advisory_unlock_all()');
            }

            foreach ($r as $venda) {
                assertTrue($venda['ok'] || str_contains($venda['erro'], 'dentro do limite da banca'), json_encode($venda));
            }
            assertTrue($r[0]['ok'] || $r[1]['ok'], 'a primeira venda sempre cabe no limite');
            $soma = (float) $pdo->query("SELECT COALESCE(SUM(sorteado_valor), 0) FROM mov_jb_sorteio WHERE modalidade_id = {$m}")->fetchColumn();
            assertTrue($soma <= 60.0, "prêmios do dia somam {$soma}, acima do limite de 60");
        }, ['qtd_premios' => 1, 'limite_min_sorteio_diario' => 60]);
    });
});
