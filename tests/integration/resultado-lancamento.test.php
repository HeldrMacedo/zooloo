<?php

declare(strict_types=1);

/**
 * Lançar, limpar, encerrar e corrigir resultado pelos quatro *ResultadoForm (painel).
 * Plano: docs/exec-plans/completed/2026-12-07-auditoria-resultado.md
 */

/** Form, resultado válido e outro resultado válido de cada banca (filtro_banca). */
const RP_JOGOS = [
    1 => ['ResultadoForm', '1234,2222,3333,4444,5555', '9999,2222,3333,4444,5555'],
    2 => ['QuininhaResultadoForm', '01,05,09,13,22', '02,03,04,06,07'],
    3 => ['SeninhaResultadoForm', '01,02,03,04,05,06', '07,08,09,10,11,12'],
    4 => ['LotinhaResultadoForm', '01,02,03,04,05,06,07,08,09,10,11,12,13,14,15', '11,12,13,14,15,16,17,18,19,20,21,22,23,24,25'],
];

/** Roda $fn($pdo, $sorteioId) com um sorteio da banca (ontem, aberto) e os jogos ligados. */
function rp_com_sorteio(int $banca, callable $fn, array $campos = []): void
{
    bd_com_parametros(['ativo_quininha' => 'S', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'S'], function () use ($banca, $fn, $campos) {
        $pdo = fx_pdo();
        $extracao = fx_criar_extracao($pdo, ['filtro_banca' => $banca]);
        $sorteio = 0;
        try {
            $c = $campos + ['data_sorteio' => fx_hoje(-1), 'hora_sorteio' => '14:00:00', 'situacao' => 'A', 'numeros_sorteados' => ''];
            $stmt = $pdo->prepare(
                'INSERT INTO mov_sorteio (extracao_id, sorteio_numero, data_sorteio, hora_sorteio, situacao, numeros_sorteados)
                 VALUES (?, 1, ?, ?, ?, ?) RETURNING sorteio_id'
            );
            $stmt->execute([$extracao, $c['data_sorteio'], $c['hora_sorteio'], $c['situacao'], $c['numeros_sorteados']]);
            $sorteio = (int) $stmt->fetchColumn();
            $fn($pdo, $sorteio);
        } finally {
            $pdo->exec("DELETE FROM system_change_log WHERE operation = 'Resultado' AND pkvalue = '{$sorteio}'");
            fx_limpar_extracao($pdo, $extracao);
        }
    });
}

/** Chama o método do form como o painel (campos no POST) e devolve a saída. */
function rp_chamar(int $banca, string $metodo, int $sorteio, array $campos = []): string
{
    $classe = RP_JOGOS[$banca][0];
    $post = $campos + ['sorteio_id' => (string) $sorteio];
    $antes = $_POST;
    $_POST = $post;
    try {
        return eg_saida(function () use ($classe, $metodo, $post) {
            $estatico = (new ReflectionMethod($classe, $metodo))->isStatic();
            $estatico ? $classe::$metodo($post) : (new $classe())->$metodo($post);
        });
    } finally {
        $_POST = $antes;
    }
}

/** @return array{numeros_sorteados:string, situacao:string} */
function rp_sorteio(PDO $pdo, int $sorteio): array
{
    $r = $pdo->query("SELECT numeros_sorteados, situacao FROM mov_sorteio WHERE sorteio_id = {$sorteio}")->fetch(PDO::FETCH_ASSOC);
    return ['numeros_sorteados' => (string) $r['numeros_sorteados'], 'situacao' => $r['situacao']];
}

function rp_logs(PDO $pdo, int $sorteio): array
{
    return $pdo->query(
        "SELECT columnname, tablename, primarykey, COALESCE(oldvalue, '') AS oldvalue, COALESCE(newvalue, '') AS newvalue, class_name FROM system_change_log
         WHERE operation = 'Resultado' AND pkvalue = '{$sorteio}' ORDER BY id"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function rp_sorteado(PDO $pdo, int $sorteio): string
{
    return (string) $pdo->query("SELECT string_agg(sorteado, '') FROM mov_jb_sorteio WHERE sorteio_id = {$sorteio}")->fetchColumn();
}

/** Soma do prêmio ganho por palpite (mov_jb_sort_palpite). */
function rp_premio_total(PDO $pdo, int $sorteio): float
{
    $soma = $pdo->query("SELECT SUM(ganhou_premio_total) FROM mov_jb_sort_palpite WHERE sorteio_id = {$sorteio}")->fetchColumn();
    assertTrue($soma !== null, 'sorteio sem palpite ou com prêmio nulo'); // NULL viraria 0.0
    return (float) $soma;
}

// Horário ------------------------------------------------------------------------------------

test('resultado: nenhum form aceita sorteio de amanhã cuja hora já passou hoje', function () {
    foreach (RP_JOGOS as $banca => [$classe, $numeros]) {
        rp_com_sorteio($banca, function (PDO $pdo, int $sorteio) use ($banca, $classe, $numeros) {
            $saida = rp_chamar($banca, 'onSave', $sorteio, ['numeros_sorteados' => $numeros]);
            assertContainsText('O sorteio só pode ser lançado após', $saida, $classe);
            assertSameValue('', rp_sorteio($pdo, $sorteio)['numeros_sorteados'], $classe);

            // Resultado adiantado gravado antes desta regra também não é encerrado.
            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '{$numeros}' WHERE sorteio_id = {$sorteio}");
            assertContainsText('O sorteio só pode ser lançado após', rp_chamar($banca, 'onConfirmCloseDraw', $sorteio), $classe);
            assertSameValue('A', rp_sorteio($pdo, $sorteio)['situacao'], $classe);
        }, ['data_sorteio' => fx_hoje(1), 'hora_sorteio' => '00:00:00']);
    }
});

// Formato e quantidade -----------------------------------------------------------------------

test('resultado JB: recusa salvar e encerrar sem todos os prêmios', function () {
    rp_com_sorteio(1, function (PDO $pdo, int $sorteio) {
        foreach (['1111,2222,3333', '1111,2222,3333,4444,5555,6666'] as $numeros) {
            assertContainsText('Informe os 5 prêmios', rp_chamar(1, 'onSave', $sorteio, ['numeros_sorteados' => $numeros]));
        }
        foreach (['12345,2222,3333,4444,5555', '1234;5678', 'abcd,2222,3333,4444,5555'] as $numeros) {
            assertContainsText('4 dígitos', rp_chamar(1, 'onSave', $sorteio, ['numeros_sorteados' => $numeros]));
        }
        assertSameValue('', rp_sorteio($pdo, $sorteio)['numeros_sorteados']);

        $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '1111,2222,3333' WHERE sorteio_id = {$sorteio}");
        assertContainsText('Informe os 5 prêmios', rp_chamar(1, 'onConfirmCloseDraw', $sorteio));
        assertSameValue('A', rp_sorteio($pdo, $sorteio)['situacao']);
        assertSameValue([], rp_logs($pdo, $sorteio), 'ação recusada não gera log');
    });
});

test('resultado JB: monta os números pelos campos premio_N quando o texto vem vazio', function () {
    rp_com_sorteio(1, function (PDO $pdo, int $sorteio) {
        $campos = ['numeros_sorteados' => '', 'premio_1' => '0000', 'premio_2' => '2222', 'premio_3' => '3333', 'premio_4' => '4444', 'premio_5' => '5555'];
        rp_chamar(1, 'onSave', $sorteio, $campos);
        assertSameValue('0000,2222,3333,4444,5555', rp_sorteio($pdo, $sorteio)['numeros_sorteados']);
    });
});

test('resultado JB: o form do JB não grava em sorteio de outra banca', function () {
    rp_com_sorteio(2, function (PDO $pdo, int $sorteio) {
        $saida = rp_chamar(1, 'onSave', $sorteio, ['numeros_sorteados' => RP_JOGOS[1][1]]);
        assertContainsText('não pertence ao JB', $saida);
        assertSameValue('', rp_sorteio($pdo, $sorteio)['numeros_sorteados']);
    });
});

test('resultado das loterias: recusa dezena repetida e fora da cartela ao salvar e ao encerrar', function () {
    $fora = [2 => '81', 3 => '81', 4 => '26'];
    foreach ($fora as $banca => $dezena) {
        rp_com_sorteio($banca, function (PDO $pdo, int $sorteio) use ($banca, $dezena) {
            [$classe, $numeros] = RP_JOGOS[$banca];
            $repetida = preg_replace('/^\d\d,(\d\d)/', '$1,$1', $numeros);
            $alta = $dezena . substr($numeros, 2);

            assertContainsText('Dezena repetida', rp_chamar($banca, 'onSave', $sorteio, ['numeros_sorteados' => $repetida]), $classe);
            assertContainsText("Dezena {$dezena} fora da cartela", rp_chamar($banca, 'onSave', $sorteio, ['numeros_sorteados' => $alta]), $classe);
            assertSameValue('', rp_sorteio($pdo, $sorteio)['numeros_sorteados'], $classe);

            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '{$repetida}' WHERE sorteio_id = {$sorteio}");
            assertContainsText('Dezena repetida', rp_chamar($banca, 'onConfirmCloseDraw', $sorteio), $classe);
            assertSameValue('A', rp_sorteio($pdo, $sorteio)['situacao'], $classe);
        });
    }
});

// Apuração depois de limpar -------------------------------------------------------------------

test('resultado: limpar zera os ganhadores e lançar de novo volta a apurar', function () {
    rp_com_sorteio(1, function (PDO $pdo, int $sorteio) {
        fx_aposta($pdo, $sorteio); // 1234 no 1º prêmio
        rp_chamar(1, 'onSave', $sorteio, ['numeros_sorteados' => RP_JOGOS[1][1]]);
        assertSameValue('S', rp_sorteado($pdo, $sorteio), 'lançou');
        $premio = rp_premio_total($pdo, $sorteio);
        assertTrue($premio > 0, 'prêmio do palpite ganhador');
        rp_chamar(1, 'onConfirmClear', $sorteio);
        assertSameValue('N', rp_sorteado($pdo, $sorteio), 'limpou');
        assertSameValue(0.0, rp_premio_total($pdo, $sorteio), 'limpar zera o prêmio do palpite');
        rp_chamar(1, 'onSave', $sorteio, ['numeros_sorteados' => RP_JOGOS[1][1]]);
        assertSameValue('S', rp_sorteado($pdo, $sorteio), 'lançou de novo');
        assertSameValue($premio, rp_premio_total($pdo, $sorteio), 'a mesma apuração dá o mesmo prêmio');
    });
});

// Concorrência e prêmio pago -----------------------------------------------------------------

/** Outro processo roda o SQL e segura a transação aberta por $segundos. Devolve com o SQL já feito. */
function rp_outro_processo(string $sql, float $segundos): array
{
    $cfg = dirname(__DIR__, 2) . '/app/config/teste.php';
    $script = '$c = require ' . var_export($cfg, true) . ';'
        . '$p = new PDO("pgsql:host={$c["host"]};port={$c["port"]};dbname={$c["name"]}", $c["user"], $c["pass"],'
        . ' [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
        . '$p->beginTransaction(); $p->exec(' . var_export($sql, true) . ');'
        . 'fwrite(STDOUT, "gravado\n"); fflush(STDOUT);'
        . '$p->query("SELECT pg_sleep(' . $segundos . ')"); $p->commit();';
    $proc = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (trim((string) fgets($pipes[1])) !== 'gravado') {
        throw new RuntimeException('processo auxiliar falhou: ' . stream_get_contents($pipes[2]));
    }
    return [$proc, $pipes];
}

function rp_fechar_processo(array $outro): void
{
    [$proc, $pipes] = $outro;
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
}

test('resultado: salvar e limpar não reabrem um sorteio que outro usuário está encerrando', function () {
    foreach (RP_JOGOS as $banca => [$classe, $numeros, $outros]) {
        foreach (['onSave', 'onConfirmClear'] as $metodo) {
            rp_com_sorteio($banca, function (PDO $pdo, int $sorteio) use ($banca, $classe, $metodo, $numeros, $outros) {
                // O form só enxerga o encerramento depois do COMMIT do outro processo.
                $outro = rp_outro_processo("UPDATE mov_sorteio SET situacao = 'F' WHERE sorteio_id = {$sorteio}", 0.5);
                try {
                    $saida = rp_chamar($banca, $metodo, $sorteio, ['numeros_sorteados' => $outros]);
                } finally {
                    rp_fechar_processo($outro);
                }
                assertContainsText('já foi encerrado', $saida, "{$classe}::{$metodo}");
                assertSameValue(['numeros_sorteados' => $numeros, 'situacao' => 'F'], rp_sorteio($pdo, $sorteio), "{$classe}::{$metodo}");
            }, ['numeros_sorteados' => $numeros]);
        }
    }
});

test('resultado: com prêmio pago, o sorteio aberto não troca nem limpa os números', function () {
    rp_com_sorteio(1, function (PDO $pdo, int $sorteio) {
        [, $numeros, $outros] = RP_JOGOS[1];
        fx_aposta($pdo, $sorteio);
        rp_chamar(1, 'onSave', $sorteio, ['numeros_sorteados' => $numeros]);
        $pdo->exec("UPDATE mov_jb_sorteio SET sorteado_pago = 'S' WHERE sorteio_id = {$sorteio}");
        $premio = rp_premio_total($pdo, $sorteio);

        assertContainsText('já tem prêmio pago', rp_chamar(1, 'onSave', $sorteio, ['numeros_sorteados' => $outros]));
        assertContainsText('já tem prêmio pago', rp_chamar(1, 'onConfirmClear', $sorteio));
        assertSameValue($numeros, rp_sorteio($pdo, $sorteio)['numeros_sorteados']);
        assertSameValue('S', rp_sorteado($pdo, $sorteio), 'a apuração do bilhete pago não muda');
        assertTrue($premio > 0 && $premio === rp_premio_total($pdo, $sorteio), 'nem o prêmio do palpite');

        // Salvar os mesmos números e encerrar continuam valendo.
        assertContainsText('salvo com sucesso', rp_chamar(1, 'onSave', $sorteio, ['numeros_sorteados' => $numeros]));
        assertContainsText('encerrado com sucesso', rp_chamar(1, 'onConfirmCloseDraw', $sorteio));
    });
});

test('resultado JB: extração sem premiação máxima não encerra sem números', function () {
    rp_com_sorteio(1, function (PDO $pdo, int $sorteio) {
        $pdo->exec("UPDATE cad_extracao SET premiacao_maxima = 0 WHERE extracao_id = (SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteio})");
        assertContainsText('Prêmio Máximo', rp_chamar(1, 'onConfirmCloseDraw', $sorteio));
        assertSameValue('A', rp_sorteio($pdo, $sorteio)['situacao']);
    });
});

test('pagamento de prêmio: espera a correção em andamento; versão antiga não paga e nova consulta paga todos', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $versao = pp_versao($pdo, $b);
        $outro = rp_outro_processo("UPDATE mov_jb_sorteio SET sorteado = 'S', sorteado_valor = 30 WHERE jb_id = {$b['jb_id']}", 1);
        try {
            assertThrows(fn () => pp_pagar_versao($pdo, $b, bi_chave(), $versao, true), 'Prêmio alterado, consulte novamente');
        } finally {
            rp_fechar_processo($outro);
        }
        assertSameValue(0, pp_pagos($pdo, $b), 'nada liquidado com a versão antiga');

        // Nova consulta depois do commit da correção: paga todos os ganhadores, R$ 60.
        assertSameValue(60.0, pp_pagar($pdo, $b, bi_chave())['total_pago']);
    });
});

// Log ----------------------------------------------------------------------------------------

test('resultado: lançar, limpar e encerrar gravam log nos quatro forms', function () {
    foreach (RP_JOGOS as $banca => [$classe, $numeros]) {
        rp_com_sorteio($banca, function (PDO $pdo, int $sorteio) use ($banca, $classe, $numeros) {
            rp_chamar($banca, 'onSave', $sorteio, ['numeros_sorteados' => $numeros]);
            rp_chamar($banca, 'onConfirmClear', $sorteio);
            rp_chamar($banca, 'onSave', $sorteio, ['numeros_sorteados' => $numeros]);
            rp_chamar($banca, 'onConfirmCloseDraw', $sorteio);
            assertSameValue(['numeros_sorteados' => $numeros, 'situacao' => 'F'], rp_sorteio($pdo, $sorteio), $classe);

            $logs = rp_logs($pdo, $sorteio);
            assertSameValue(['Lançar', 'Limpar', 'Lançar', 'Encerrar'], array_column($logs, 'columnname'), $classe);
            assertSameValue(['', $numeros, '', $numeros], array_column($logs, 'oldvalue'), $classe);
            assertSameValue([$numeros, '', $numeros, $numeros], array_column($logs, 'newvalue'), $classe);
            assertSameValue(['mov_sorteio', 'sorteio_id', $classe], [$logs[0]['tablename'], $logs[0]['primarykey'], $logs[0]['class_name']]);

            // Encerrar de novo não repete o log.
            assertContainsText('já foi encerrado', rp_chamar($banca, 'onConfirmCloseDraw', $sorteio), $classe);
            assertSameValue(4, count(rp_logs($pdo, $sorteio)), $classe);
        });
    }
});

// Correção -----------------------------------------------------------------------------------

test('correção: Master e Administrador corrigem o JB encerrado, com log, e os ganhadores mudam', function () {
    eg_com_fixture(function (array $f) {
        foreach (['master', 'admin'] as $perfil) {
            rp_com_sorteio(1, function (PDO $pdo, int $sorteio) use ($f, $perfil) {
                [, $certo, $errado] = RP_JOGOS[1];
                fx_aposta($pdo, $sorteio); // 1234 no 1º prêmio
                $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '{$certo}', situacao = 'F' WHERE sorteio_id = {$sorteio}");
                assertSameValue('S', rp_sorteado($pdo, $sorteio), 'aposta ganha antes da correção');

                eg_como($f[$perfil], function () use ($pdo, $sorteio, $certo, $errado) {
                    $saida = rp_chamar(1, 'onConfirmCorrigir', $sorteio, ['numeros_sorteados' => $errado, 'motivo' => '  Digitado errado ']);
                    assertContainsText('Resultado corrigido', $saida);
                    assertSameValue(['numeros_sorteados' => $errado, 'situacao' => 'F'], rp_sorteio($pdo, $sorteio));
                    assertSameValue('N', rp_sorteado($pdo, $sorteio), 'aposta deixa de ganhar');
                    assertSameValue(0.0, rp_premio_total($pdo, $sorteio), 'prêmio do palpite zerado');

                    $logs = rp_logs($pdo, $sorteio);
                    assertSameValue(1, count($logs));
                    assertSameValue(['Corrigir', $certo, "{$errado}; motivo: Digitado errado"],
                                    [$logs[0]['columnname'], $logs[0]['oldvalue'], $logs[0]['newvalue']]);

                    rp_chamar(1, 'onConfirmCorrigir', $sorteio, ['numeros_sorteados' => $certo, 'motivo' => 'Volta']);
                    assertSameValue('S', rp_sorteado($pdo, $sorteio), 'aposta volta a ganhar');
                });
            });
        }
    });
});

test('correção: Quininha, Seninha e Lotinha reapuram a cartela com o sorteio encerrado', function () {
    $modalidades = [2 => [25, 13], 3 => [27, null], 4 => [37, 17]];
    eg_com_fixture(function (array $f) use ($modalidades) {
        foreach ($modalidades as $banca => [$jogo, $qtd]) {
            bd_com_parametros(['ativo_quininha' => 'S', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'S'], function () use ($f, $banca, $jogo, $qtd) {
                bd_com_sorteio($banca, function (PDO $pdo, int $sorteio) use ($f, $banca, $jogo, $qtd) {
                    [$classe, $ganha] = RP_JOGOS[$banca];
                    $qtd ??= (int) $pdo->query("SELECT MIN(multiplicador)::int FROM cad_modalidade WHERE jogo_id = {$jogo} AND ativo = 'S'")->fetchColumn();
                    // Cartela: as dezenas do resultado e as seguintes livres, até a Qtd Números.
                    $sorteadas = explode(',', $ganha);
                    $livres = array_diff(array_map(fn ($n) => sprintf('%02d', $n), range(1, 25)), $sorteadas);
                    $cartela = array_slice(array_merge($sorteadas, $livres), 0, $qtd);
                    // Três dezenas da cartela trocadas por dezenas de fora: nenhuma colocação paga.
                    $fora = array_values(array_diff(array_map(fn ($n) => sprintf('%02d', $n), range(1, $banca === 4 ? 25 : 80)), $cartela));
                    $perde = implode(',', array_merge(array_slice($fora, 0, 3), array_slice($sorteadas, 3)));

                    bd_registrar($sorteio, (int) bd_modalidade($pdo, $jogo, $qtd)['modalidade_id'], $cartela, 1.00);
                    $pdo->exec("UPDATE mov_sorteio SET data_sorteio = '" . fx_hoje(-1) . "', numeros_sorteados = '{$ganha}', situacao = 'F' WHERE sorteio_id = {$sorteio}");
                    try {
                        assertSameValue('S', rp_sorteado($pdo, $sorteio), "{$classe}: cartela ganha antes");
                        $premio = rp_premio_total($pdo, $sorteio);
                        assertTrue($premio > 0, "{$classe}: prêmio da cartela");
                        eg_como($f['admin'], function () use ($pdo, $banca, $sorteio, $perde, $classe) {
                            $repetida = preg_replace('/^\d\d,(\d\d)/', '$1,$1', $perde);
                            assertContainsText('Dezena repetida', rp_chamar($banca, 'onConfirmCorrigir', $sorteio, ['numeros_sorteados' => $repetida, 'motivo' => 'x']), $classe);
                            assertContainsText('Resultado corrigido', rp_chamar($banca, 'onConfirmCorrigir', $sorteio, ['numeros_sorteados' => $perde, 'motivo' => 'x']), $classe);
                        });
                        assertSameValue('N', rp_sorteado($pdo, $sorteio), "{$classe}: cartela deixa de ganhar");
                        assertSameValue(0.0, rp_premio_total($pdo, $sorteio), "{$classe}: prêmio zerado");
                        assertSameValue(['Corrigir'], array_column(rp_logs($pdo, $sorteio), 'columnname'), $classe);
                        // Repetir a apuração: volta ao mesmo prêmio e zera de novo.
                        foreach ([$ganha => $premio, $perde => 0.0] as $numeros => $esperado) {
                            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '{$numeros}' WHERE sorteio_id = {$sorteio}");
                            assertSameValue($esperado, rp_premio_total($pdo, $sorteio), "{$classe}: reapuração com {$numeros}");
                        }
                    } finally {
                        $pdo->exec("DELETE FROM system_change_log WHERE operation = 'Resultado' AND pkvalue = '{$sorteio}'");
                    }
                });
            });
        }
    });
});

test('correção: Gerente não vê o botão e recebe erro pela URL', function () {
    eg_com_fixture(function (array $f) {
        foreach (RP_JOGOS as $banca => [$classe, $numeros, $outros]) {
            rp_com_sorteio($banca, function (PDO $pdo, int $sorteio) use ($f, $banca, $classe, $numeros, $outros) {
                eg_como($f['usuarios'][0], function () use ($pdo, $sorteio, $banca, $classe, $numeros, $outros) {
                    assertTrue(!str_contains(rp_tela($classe, $sorteio), 'onCorrigir'), "{$classe}: botão para o gerente");
                    foreach (['onCorrigir', 'onConfirmCorrigir'] as $metodo) {
                        $saida = rp_chamar($banca, $metodo, $sorteio, ['numeros_sorteados' => $outros, 'motivo' => 'x']);
                        assertContainsText('Só Master e Administrador corrigem sorteio encerrado', $saida, "{$classe}::{$metodo}");
                    }
                    assertSameValue($numeros, rp_sorteio($pdo, $sorteio)['numeros_sorteados'], $classe);
                    assertSameValue([], rp_logs($pdo, $sorteio), $classe);
                });
                eg_como($f['admin'], function () use ($pdo, $sorteio, $banca, $classe) {
                    assertContainsText('onCorrigir', rp_tela($classe, $sorteio), "{$classe}: botão para o administrador");
                    $dialogo = rp_chamar($banca, 'onCorrigir', $sorteio);
                    assertContainsText('onConfirmCorrigir', $dialogo, $classe);
                    assertContainsText('motivo', $dialogo, $classe);
                    $pdo->exec("UPDATE mov_sorteio SET situacao = 'A' WHERE sorteio_id = {$sorteio}");
                    assertTrue(!str_contains(rp_tela($classe, $sorteio), 'onCorrigir'), "{$classe}: botão em sorteio aberto");
                });
            }, ['situacao' => 'F', 'numeros_sorteados' => $numeros]);
        }
    });
});

/** HTML do form aberto pela lista (onEdit). */
function rp_tela(string $classe, int $sorteio): string
{
    return eg_saida(function () use ($classe, $sorteio) {
        $page = new $classe();
        $page->onEdit(['key' => $sorteio]);
        (new ReflectionProperty($classe, 'form'))->getValue($page)->show();
    });
}

/** Botões do rodapé do form que a tela mostra, na ordem. */
function rp_botoes(int $sorteio): array
{
    preg_match_all('/<button[^>]*>/', rp_tela('ResultadoForm', $sorteio), $m);
    $visiveis = array_filter($m[0], fn ($b) => !str_contains($b, 'display:none'));
    preg_match_all('/ name="(btn_[^"]+)"/', implode('', $visiveis), $nomes);
    return $nomes[1];
}

test('resultado JB: Salvar, Limpar e Encerrar somem no sorteio encerrado e ficam no aberto', function () {
    eg_com_fixture(function (array $f) {
        rp_com_sorteio(1, function (PDO $pdo, int $sorteio) use ($f) {
            eg_como($f['usuarios'][0], function () use ($pdo, $sorteio) {
                assertSameValue(['btn_salvar', 'btn_limpar', 'btn_fechar'], rp_botoes($sorteio), 'aberto sem números: não há o que encerrar');
                $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '" . RP_JOGOS[1][1] . "' WHERE sorteio_id = {$sorteio}");
                assertSameValue(['btn_salvar', 'btn_limpar', 'btn_encerrar', 'btn_fechar'], rp_botoes($sorteio), 'aberto com números');
                $pdo->exec("UPDATE mov_sorteio SET situacao = 'F' WHERE sorteio_id = {$sorteio}");
                assertSameValue(['btn_fechar'], rp_botoes($sorteio), 'encerrado');
            });
            eg_como($f['admin'], fn () => assertSameValue(['btn_fechar', 'btn_corrigir_resultado'], rp_botoes($sorteio), 'encerrado, Administrador'));
        });
    });
});

test('correção: recusa prêmio pago, sem motivo, números iguais, resultado inválido e sorteio aberto', function () {
    eg_com_fixture(function (array $f) {
        rp_com_sorteio(1, function (PDO $pdo, int $sorteio) use ($f) {
            [, $numeros, $outros] = RP_JOGOS[1];
            fx_aposta($pdo, $sorteio);
            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '{$numeros}', situacao = 'F' WHERE sorteio_id = {$sorteio}");
            eg_como($f['master'], function () use ($pdo, $sorteio, $numeros, $outros) {
                $corrigir = fn (string $n, string $m = 'x') => rp_chamar(1, 'onConfirmCorrigir', $sorteio, ['numeros_sorteados' => $n, 'motivo' => $m]);
                assertContainsText('Informe o motivo', $corrigir($outros, '  '));
                assertContainsText('iguais', $corrigir($numeros));
                assertContainsText('Informe os 5 prêmios', $corrigir('1111,2222'));

                // Com data (app/painel) e pagamento antigo, sem pago_em.
                foreach (['now()', 'NULL'] as $pago_em) {
                    $pdo->exec("UPDATE mov_jb_sorteio SET sorteado_pago = 'S', pago_em = {$pago_em} WHERE sorteio_id = {$sorteio}");
                    assertContainsText('já tem prêmio pago', $corrigir($outros));
                }
                $pdo->exec("UPDATE mov_jb_sorteio SET sorteado_pago = 'N' WHERE sorteio_id = {$sorteio}");
                $pdo->exec("UPDATE mov_sorteio SET situacao = 'A' WHERE sorteio_id = {$sorteio}");
                assertContainsText('Só sorteio encerrado é corrigido', $corrigir($outros));

                assertSameValue($numeros, rp_sorteio($pdo, $sorteio)['numeros_sorteados']);
                assertSameValue([], rp_logs($pdo, $sorteio));
            });
        });
    });
});
