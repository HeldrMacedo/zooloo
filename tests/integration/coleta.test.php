<?php

declare(strict_types=1);

/** Usuário do coletor dono do vendedor das fixtures; o "outro" é qualquer coletor ativo diferente. */
function ct_usuario_coletor(bool $dono = true): int
{
    $v = fx_vendedor(fx_pdo());
    $stmt = fx_pdo()->prepare(
        "SELECT usuario_id FROM cad_coletor WHERE ativo = 'S' AND usuario_id IS NOT NULL AND coletor_id " . ($dono ? '=' : '<>') . ' ? ORDER BY coletor_id LIMIT 1'
    );
    $stmt->execute([$v['coletor_id']]);
    $id = $stmt->fetchColumn();
    if ($id === false) throw new RuntimeException('banco teste sem coletor com usuário');
    return (int) $id;
}

function ct_auth(?int $usuario = null): array
{
    return ['id' => $usuario ?? ct_usuario_coletor()];
}

function ct_vendedor_id(): int
{
    return fx_vendedor(fx_pdo())['vendedor_id'];
}

function ct_limpar(): void
{
    $pdo = fx_pdo();
    // O DELETE dispara trg_mov_caixa_lancamentos, que estorna mov_caixa.
    $pdo->exec("DELETE FROM mov_caixa_lancamentos WHERE chave_idempotencia LIKE 'TC-%' OR historico LIKE 'TC-%'");
    $pdo->exec("DELETE FROM mov_coleta_chave_excluida WHERE chave_idempotencia LIKE 'TC-%'");
    // Só os caixas que os testes criam (hoje e ontem) e que ficaram zerados após o estorno.
    $pdo->prepare('DELETE FROM mov_caixa WHERE entrada = 0 AND saida = 0 AND vendedor_id = ? AND data IN (?, ?)')
        ->execute([ct_vendedor_id(), fx_hoje(), fx_hoje(-1)]);
}

/** Roda `$fn` com `cfg_parametros.coleta_data_inicio = $inicio`, restaurando o estado depois. */
function ct_com_inicio(?string $inicio, callable $fn): void
{
    $pdo = fx_pdo();
    $row = $pdo->query('SELECT parametros_id, coleta_data_inicio FROM cfg_parametros ORDER BY parametros_id LIMIT 1')->fetch();
    if ($row) {
        $pdo->prepare('UPDATE cfg_parametros SET coleta_data_inicio = ? WHERE parametros_id = ?')->execute([$inicio, $row['parametros_id']]);
    } else {
        $pdo->prepare("INSERT INTO cfg_parametros (nome_banca, coleta_data_inicio) VALUES ('TC-banca', ?)")->execute([$inicio]);
    }
    try {
        $fn();
    } finally {
        if ($row) {
            $pdo->prepare('UPDATE cfg_parametros SET coleta_data_inicio = ? WHERE parametros_id = ?')->execute([$row['coleta_data_inicio'], $row['parametros_id']]);
        } else {
            $pdo->exec("DELETE FROM cfg_parametros WHERE nome_banca = 'TC-banca'");
        }
    }
}

/** Ponto das fixtures na resposta de `saldos` (opcionalmente em outra data). */
function ct_ponto(?string $data = null): array
{
    $param = ['_auth' => ct_auth()] + ($data !== null ? ['data' => $data] : []);
    foreach (ColetaRestService::saldos($param)['pontos'] as $p) {
        if ($p['vendedor_id'] === ct_vendedor_id()) return $p;
    }
    throw new RuntimeException('ponto ausente');
}

function ct_com_limpeza(callable $fn): void
{
    ct_limpar();
    try {
        $fn();
    } finally {
        ct_limpar();
    }
}

function ct_chave(): string
{
    return 'TC-' . uniqid();
}

function ct_item(string $tipo, float $valor, ?string $chave = null, ?int $vendedor = null): array
{
    return [
        'chave'       => $chave ?? ct_chave(),
        'vendedor_id' => $vendedor ?? ct_vendedor_id(),
        'tipo'        => $tipo,
        'valor'       => $valor,
        'observacao'  => 'TC-obs',
    ];
}

function ct_saldo_atual(): float
{
    foreach (ColetaRestService::saldos(['_auth' => ct_auth()])['pontos'] as $p) {
        if ($p['vendedor_id'] === ct_vendedor_id()) {
            return $p['saldo_atual'];
        }
    }
    throw new RuntimeException('vendedor fora da lista de saldos');
}

function ct_caixa(): array
{
    $stmt = fx_pdo()->prepare('SELECT COALESCE(SUM(entrada),0) e, COALESCE(SUM(saida),0) s FROM mov_caixa WHERE vendedor_id = ? AND data = ?');
    $stmt->execute([ct_vendedor_id(), fx_hoje()]);
    $r = $stmt->fetch();
    return ['entrada' => (float) $r['e'], 'saida' => (float) $r['s']];
}

test('rest coleta: saldos lista só os pontos do coletor autenticado', function () {
    $meu = ColetaRestService::saldos(['_auth' => ct_auth()]);
    assertSameValue(fx_hoje(), $meu['data']);
    $ids = array_column($meu['pontos'], 'vendedor_id');
    assertTrue(in_array(ct_vendedor_id(), $ids, true), 'vendedor pertence ao coletor dono');
    assertSameValue(count($meu['pontos']), $meu['totais']['qtd_pontos']);

    $outro = ColetaRestService::saldos(['_auth' => ct_auth(ct_usuario_coletor(false))]);
    assertTrue(!in_array(ct_vendedor_id(), array_column($outro['pontos'], 'vendedor_id'), true), 'outro coletor não vê o ponto');
});

test('rest coleta: usuário que não é coletor recebe erro de negócio', function () {
    $vendedorUsuario = fx_vendedor(fx_pdo())['usuario_id'];
    foreach (['saldos', 'lancamentos'] as $metodo) {
        try {
            ColetaRestService::$metodo(['_auth' => ['id' => $vendedorUsuario]]);
            throw new RuntimeException("{$metodo} deveria falhar");
        } catch (BusinessException $e) {
            assertContainsText('coletor', $e->getMessage());
        }
    }
});

test('rest coleta: lançar coleta debita o caixa e reduz o saldo do ponto', function () {
    ct_com_limpeza(function () {
        $antes = ct_saldo_atual();
        $caixa = ct_caixa();
        $r = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [ct_item('coleta', 10.50)]]);

        assertSameValue(1, count($r['lancamentos']));
        $l = $r['lancamentos'][0];
        assertSameValue('coleta', $l['tipo']);
        assertSameValue(10.5, $l['valor']);
        assertSameValue(false, $l['repetido']);
        assertSameValue(ct_vendedor_id(), $l['vendedor_id']);
        assertTrue($l['lancamento_id'] > 0 && $l['data_hora'] !== '' && $l['coletor_nome'] !== '', 'recibo completo');
        assertSameValue(round($antes - 10.5, 2), $l['saldo_atual']);
        assertSameValue(round($antes - 10.5, 2), ct_saldo_atual());
        assertSameValue(round($caixa['saida'] + 10.5, 2), ct_caixa()['saida']);
    });
});

test('rest coleta: duas coletas no dia somam a saída do caixa', function () {
    ct_com_limpeza(function () {
        $caixa = ct_caixa();
        ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [ct_item('coleta', 2.00), ct_item('coleta', 3.25)]]);
        assertSameValue(round($caixa['saida'] + 5.25, 2), ct_caixa()['saida']);
    });
});

test('rest coleta: pagamento credita o caixa e aumenta o saldo do ponto', function () {
    ct_com_limpeza(function () {
        $antes = ct_saldo_atual();
        $caixa = ct_caixa();
        ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [ct_item('pagamento', 4.00)]]);

        assertSameValue(round($antes + 4.0, 2), ct_saldo_atual());
        assertSameValue(round($caixa['entrada'] + 4.0, 2), ct_caixa()['entrada']);
    });
});

test('rest coleta: mesma chave não duplica o lançamento', function () {
    ct_com_limpeza(function () {
        $item = ct_item('coleta', 3.00);
        $a = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$item]]);
        $b = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$item]]);

        assertSameValue($a['lancamentos'][0]['lancamento_id'], $b['lancamentos'][0]['lancamento_id']);
        assertSameValue(false, $a['lancamentos'][0]['repetido']);
        assertSameValue(true, $b['lancamentos'][0]['repetido']);
        $stmt = fx_pdo()->prepare('SELECT COUNT(*) FROM mov_caixa_lancamentos WHERE chave_idempotencia = ?');
        $stmt->execute([$item['chave']]);
        assertSameValue(1, (int) $stmt->fetchColumn());
    });
});

test('rest coleta: chave reaproveitada com outros dados é recusada', function () {
    ct_com_limpeza(function () {
        $item = ct_item('coleta', 3.00);
        ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$item]]);
        assertThrows(
            fn() => ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [array_merge($item, ['valor' => 4.00])]]),
            'Chave de lançamento já usada'
        );
        $stmt = fx_pdo()->prepare('SELECT COUNT(*) FROM mov_caixa_lancamentos WHERE chave_idempotencia = ? AND valor = 3');
        $stmt->execute([$item['chave']]);
        assertSameValue(1, (int) $stmt->fetchColumn());
    });
});

test('rest coleta: lote é atômico — um item inválido não grava nenhum', function () {
    ct_com_limpeza(function () {
        $caixa = ct_caixa();
        $fora = ct_item('coleta', 5.00, null, 999999);
        assertThrows(
            fn() => ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [ct_item('coleta', 2.00), $fora]]),
            'Ponto'
        );
        assertSameValue($caixa, ct_caixa());
    });
});

test('rest coleta: ponto de outro coletor é recusado', function () {
    ct_com_limpeza(function () {
        assertThrows(
            fn() => ColetaRestService::lancar(['_auth' => ct_auth(ct_usuario_coletor(false)), 'lancamentos' => [ct_item('coleta', 1.00)]]),
            'Ponto'
        );
    });
});

test('rest coleta: valida tipo, valor e lote vazio', function () {
    $casos = [
        [[], 'Informe ao menos um lançamento'],
        [[ct_item('doacao', 1.00)], 'Tipo'],
        [[ct_item('coleta', 0.0)], 'Valor'],
        [[ct_item('coleta', -2.0)], 'Valor'],
        [[ct_item('coleta', 1.005)], 'Valor'],
        [[array_merge(ct_item('coleta', 1.0), ['chave' => ''])], 'Chave'],
    ];
    foreach ($casos as [$itens, $msg]) {
        try {
            ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => $itens]);
            throw new RuntimeException("deveria recusar: {$msg}");
        } catch (BusinessException $e) {
            assertContainsText($msg, $e->getMessage());
        }
    }
});

test('rest coleta: lancamentos do dia traz recibo e permissão de exclusão só do autor', function () {
    ct_com_limpeza(function () {
        $r = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [ct_item('coleta', 7.00)]]);
        $id = $r['lancamentos'][0]['lancamento_id'];

        $meus = ColetaRestService::lancamentos(['_auth' => ct_auth()]);
        $achado = array_values(array_filter($meus['lancamentos'], fn($l) => $l['lancamento_id'] === $id));
        assertSameValue(1, count($achado));
        assertSameValue(true, $achado[0]['permite_exclusao']);
        assertSameValue('TC-obs', $achado[0]['observacao']);
        assertTrue($meus['totais']['coleta'] >= 7.0, 'total de coletas do dia');
    });
});

test('rest coleta: excluir estorna o caixa; outro coletor não exclui', function () {
    ct_com_limpeza(function () {
        $antes = ct_saldo_atual();
        $caixa = ct_caixa();
        $id = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [ct_item('coleta', 9.00)]])['lancamentos'][0]['lancamento_id'];

        assertThrows(
            fn() => ColetaRestService::excluir(['_auth' => ct_auth(ct_usuario_coletor(false)), 'lancamento_id' => $id]),
            'Lançamento não encontrado'
        );

        $r = ColetaRestService::excluir(['_auth' => ct_auth(), 'lancamento_id' => $id]);
        assertSameValue(true, $r['excluido']);
        assertSameValue($antes, ct_saldo_atual());
        assertSameValue($caixa, ct_caixa());
        assertThrows(fn() => ColetaRestService::excluir(['_auth' => ct_auth(), 'lancamento_id' => $id]), 'Lançamento não encontrado');
    });
});

test('rest coleta: não exclui lançamento de dia anterior', function () {
    ct_com_limpeza(function () {
        $pdo = fx_pdo();
        $ontem = fx_hoje(-1);
        $op = (int) $pdo->query("SELECT operacao_id FROM mov_caixa_operacao WHERE descricao = 'COLETA'")->fetchColumn();
        $stmt = $pdo->prepare(
            "INSERT INTO mov_caixa_lancamentos (data, data_hora, vendedor_id, operacao_id, historico, valor, tipo_dc, coletor_id, chave_idempotencia)
             VALUES (?, ?::timestamp, ?, ?, 'TC-ontem', 1.00, 'D', ?, ?) RETURNING lancamento_id"
        );
        $stmt->execute([$ontem, $ontem . ' 10:00:00', ct_vendedor_id(), $op, fx_vendedor($pdo)['coletor_id'], ct_chave()]);
        $id = (int) $stmt->fetchColumn();
        try {
            assertThrows(fn() => ColetaRestService::excluir(['_auth' => ct_auth(), 'lancamento_id' => $id]), 'só pode ser excluído no dia');
        } finally {
            $pdo->prepare('DELETE FROM mov_caixa_lancamentos WHERE lancamento_id = ?')->execute([$id]);
            ct_limpar();
        }
    });
});

test('rest coleta: reenvio idempotente devolve o recibo original (data, hora e observação)', function () {
    ct_com_limpeza(function () {
        $item = ct_item('coleta', 3.00);
        $a = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$item]])['lancamentos'][0];
        fx_pdo()->prepare("UPDATE mov_caixa_lancamentos SET data_hora = data_hora - interval '2 hours' WHERE lancamento_id = ?")->execute([$a['lancamento_id']]);
        $original = fx_pdo()->query("SELECT to_char(data_hora, 'YYYY-MM-DD HH24:MI:SS') FROM mov_caixa_lancamentos WHERE lancamento_id = {$a['lancamento_id']}")->fetchColumn();

        $b = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [array_merge($item, ['observacao' => 'TC-outra'])]])['lancamentos'][0];
        assertSameValue(true, $b['repetido']);
        assertSameValue($original, $b['data_hora']);
        assertSameValue('TC-obs', $b['observacao']);
    });
});

test('rest coleta: lote trava os pontos (advisory lock) contra criação concorrente do caixa do dia', function () {
    $a = fd_outra_conexao();
    $a->beginTransaction();
    try {
        Coleta::travarPontos($a, [ct_vendedor_id()]);
        $stmt = fd_outra_conexao()->prepare('SELECT pg_try_advisory_xact_lock(?, ?)');
        $stmt->execute([Coleta::LOCK_NAMESPACE, ct_vendedor_id()]);
        assertSameValue(false, (bool) $stmt->fetchColumn());
    } finally {
        $a->rollBack();
    }
});

test('rest coleta: a mesma chave pode existir em coletores diferentes (índice único por coletor)', function () {
    ct_com_limpeza(function () {
        $pdo = fx_pdo();
        $op = (int) $pdo->query("SELECT operacao_id FROM mov_caixa_operacao WHERE descricao = 'COLETA'")->fetchColumn();
        $coletores = $pdo->query('SELECT coletor_id FROM cad_coletor ORDER BY coletor_id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        $chave = ct_chave();
        $stmt = $pdo->prepare(
            "INSERT INTO mov_caixa_lancamentos (data, vendedor_id, operacao_id, historico, valor, tipo_dc, coletor_id, chave_idempotencia)
             VALUES (?, ?, ?, 'TC-chave', 1.00, 'D', ?, ?)"
        );
        foreach ($coletores as $c) {
            $stmt->execute([fx_hoje(), ct_vendedor_id(), $op, $c, $chave]);
        }
        assertSameValue(2, count($coletores));
        assertThrows(fn() => $stmt->execute([fx_hoje(), ct_vendedor_id(), $op, $coletores[0], $chave]), 'uq_caixa_lancamentos_chave');
    });
});

test('rest coleta: entradas não escalares viram erro de negócio, não warning', function () {
    foreach (['chave', 'tipo', 'observacao', 'valor', 'vendedor_id'] as $campo) {
        try {
            ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [array_merge(ct_item('coleta', 1.0), [$campo => ['x']])]]);
            throw new RuntimeException("deveria recusar {$campo} em array");
        } catch (BusinessException $e) {
            assertTrue($e->getMessage() !== '', 'mensagem de negócio');
        }
    }
});

test('rest coleta: falha depois do primeiro INSERT desfaz o lote inteiro', function () {
    ct_com_limpeza(function () {
        $usada = ct_item('coleta', 3.00);
        ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$usada]]);
        $caixa = ct_caixa();
        $novo = ct_item('coleta', 2.00);

        assertThrows(
            fn() => ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$novo, array_merge($usada, ['valor' => 4.00])]]),
            'Chave de lançamento já usada'
        );
        assertSameValue($caixa, ct_caixa());
        $stmt = fx_pdo()->prepare('SELECT COUNT(*) FROM mov_caixa_lancamentos WHERE chave_idempotencia = ?');
        $stmt->execute([$novo['chave']]);
        assertSameValue(0, (int) $stmt->fetchColumn());
    });
});

test('rest coleta: excluir um pagamento estorna a entrada do caixa', function () {
    ct_com_limpeza(function () {
        $caixa = ct_caixa();
        $id = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [ct_item('pagamento', 6.00)]])['lancamentos'][0]['lancamento_id'];
        assertSameValue(round($caixa['entrada'] + 6.0, 2), ct_caixa()['entrada']);
        ColetaRestService::excluir(['_auth' => ct_auth(), 'lancamento_id' => $id]);
        assertSameValue($caixa, ct_caixa());
    });
});

test('rest coleta: saldo = bilhetes ativos − comissão (cancelado e comissão não entram como receita)', function () {
    sd_com_extracao([], function (PDO $pdo, int $extracaoId) {
        ct_com_limpeza(function () use ($pdo, $extracaoId) {
            $ponto = function (): array {
                foreach (ColetaRestService::saldos(['_auth' => ct_auth()])['pontos'] as $p) {
                    if ($p['vendedor_id'] === ct_vendedor_id()) return $p;
                }
                throw new RuntimeException('ponto ausente');
            };
            $antes = $ponto();
            $sid = sd_sorteio_na_data($pdo, $extracaoId, fx_hoje());
            cx_bilhete($pdo, $sid, 'N', 0.30);   // R$ 1,00 ativo, comissão 0,30 -> +0,70
            cx_bilhete($pdo, $sid, 'S', 0.50);   // cancelado -> 0
            $depois = $ponto();

            assertSameValue(round($antes['saldo_dia'] + 0.70, 2), $depois['saldo_dia']);
            assertSameValue(round($antes['saldo_atual'] + 0.70, 2), $depois['saldo_atual']);
            $esperado = $depois['saldo_atual'] > 0 ? 'coleta' : ($depois['saldo_atual'] < 0 ? 'pagamento' : null);
            assertSameValue($esperado, $depois['tipo_sugerido']);
        });
    });
});

test('rest coleta: prêmio pago reduz o saldo do ponto', function () {
    sd_com_extracao([], function (PDO $pdo, int $extracaoId) {
        ct_com_limpeza(function () use ($pdo, $extracaoId) {
            $sid = sd_sorteio_na_data($pdo, $extracaoId, fx_hoje());
            $jb = cx_bilhete($pdo, $sid, 'N', 0.0);  // +1,00
            $antes = ct_ponto();
            cx_pagar_premio($pdo, $jb, 12.40);       // -12,40
            $depois = ct_ponto();

            assertSameValue(round($antes['saldo_atual'] - 12.40, 2), $depois['saldo_atual']);
            assertSameValue(round($antes['saldo_dia'] - 12.40, 2), $depois['saldo_dia']);
        });
    });
});

test('rest coleta: saldo só soma a partir do início da coleta (cfg_parametros.coleta_data_inicio)', function () {
    sd_com_extracao([], function (PDO $pdo, int $extracaoId) {
        ct_com_limpeza(function () use ($pdo, $extracaoId) {
            $sid = sd_sorteio_na_data($pdo, $extracaoId, fx_hoje());
            ct_com_inicio(fx_hoje(), function () use ($pdo, $sid) {
                $r = ColetaRestService::saldos(['_auth' => ct_auth()]);
                assertSameValue(fx_hoje(), $r['saldo_desde']);

                $antes = ct_ponto();
                cx_bilhete($pdo, $sid, 'N', 0.0, fx_hoje(-1) . ' 10:00:00');  // antes do corte: não entra
                assertSameValue($antes['saldo_atual'], ct_ponto()['saldo_atual']);
                cx_bilhete($pdo, $sid, 'N', 0.0);                              // depois do corte: entra
                assertSameValue(round($antes['saldo_atual'] + 1.0, 2), ct_ponto()['saldo_atual']);
            });
            ct_com_inicio(null, function () {
                assertSameValue(null, ColetaRestService::saldos(['_auth' => ct_auth()])['saldo_desde']);
            });
        });
    });
});

test('rest coleta: saldo de um dia passado não inclui o que foi lançado depois', function () {
    ct_com_limpeza(function () {
        $ontem = ct_ponto(fx_hoje(-1));
        ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [ct_item('coleta', 5.00)]]);
        assertSameValue($ontem['saldo_atual'], ct_ponto(fx_hoje(-1))['saldo_atual']);
        assertSameValue($ontem['tipo_sugerido'], ct_ponto(fx_hoje(-1))['tipo_sugerido']);
    });
});

test('rest coleta: reenvio da chave de um lançamento excluído é recusado e não recria', function () {
    ct_com_limpeza(function () {
        $caixa = ct_caixa();
        $item = ct_item('coleta', 8.00);
        $id = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$item]])['lancamentos'][0]['lancamento_id'];
        ColetaRestService::excluir(['_auth' => ct_auth(), 'lancamento_id' => $id]);

        assertThrows(fn() => ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$item]]), 'excluído');
        $stmt = fx_pdo()->prepare('SELECT COUNT(*) FROM mov_caixa_lancamentos WHERE chave_idempotencia = ?');
        $stmt->execute([$item['chave']]);
        assertSameValue(0, (int) $stmt->fetchColumn());
        assertSameValue($caixa, ct_caixa());
    });
});

test('rest coleta: reenvio depois que o ponto saiu da carteira devolve o recibo original sem saldo', function () {
    ct_com_limpeza(function () {
        $pdo = fx_pdo();
        $item = ct_item('coleta', 2.50);
        $a = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$item]])['lancamentos'][0];

        // Sai da carteira ao perder a área (inativo com lançamento no dia continua nela: B64).
        $vid  = ct_vendedor_id();
        $auth = ct_auth();
        $area = fx_vendedor($pdo)['area_id'];
        $pdo->prepare('UPDATE cfg_coletor_area SET ativo = false WHERE area_id = ? AND coletor_id = ?')->execute([$area, fx_vendedor($pdo)['coletor_id']]);
        try {
            $b = ColetaRestService::lancar(['_auth' => $auth, 'lancamentos' => [$item]])['lancamentos'][0];
            assertSameValue($a['lancamento_id'], $b['lancamento_id']);
            assertSameValue(true, $b['repetido']);
            assertSameValue($a['vendedor_nome'], $b['vendedor_nome']);
            assertSameValue(null, $b['saldo_atual']);
            // Lançamento novo nesse ponto continua recusado.
            assertThrows(fn() => ColetaRestService::lancar(['_auth' => $auth, 'lancamentos' => [ct_item('coleta', 1.00, null, $vid)]]), 'carteira');
        } finally {
            $pdo->prepare('UPDATE cfg_coletor_area SET ativo = true WHERE area_id = ? AND coletor_id = ?')->execute([$area, fx_vendedor($pdo)['coletor_id']]);
        }
    });
});

test('rest coleta: a carteira são os vendedores das áreas ativas do coletor (cfg_coletor_area)', function () {
    $pdo = fx_pdo();
    $v = fx_vendedor($pdo);
    $outro = (int) $pdo->query("SELECT coletor_id FROM cad_coletor WHERE ativo = 'S' AND usuario_id IS NOT NULL AND coletor_id <> {$v['coletor_id']} ORDER BY coletor_id LIMIT 1")->fetchColumn();
    $enxerga = fn(?int $usuario): bool => in_array($v['vendedor_id'], array_column(ColetaRestService::saldos(['_auth' => ct_auth($usuario)])['pontos'], 'vendedor_id'), true);

    $dono = $pdo->prepare('SELECT coletor_area_id FROM cfg_coletor_area WHERE coletor_id = ? AND area_id = ? AND ativo');
    $dono->execute([$v['coletor_id'], $v['area_id']]);
    $donoCaId = (int) $dono->fetchColumn();
    assertTrue($donoCaId > 0, 'o coletor do vendedor das fixtures tem a área dele em cfg_coletor_area');

    assertSameValue(true, $enxerga(null), 'dono da área enxerga o ponto');
    assertSameValue(false, $enxerga(ct_usuario_coletor(false)), 'outro coletor não enxerga');

    // A área passa para o outro coletor (uma área tem no máximo um gerente ativo).
    $antes = $pdo->prepare('SELECT ativo FROM cfg_coletor_area WHERE coletor_id = ? AND area_id = ?');
    $antes->execute([$outro, $v['area_id']]);
    $antes = $antes->fetchColumn();
    $stmt = $pdo->prepare(
        "INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome) VALUES (?, ?, true, 'TC-area')
         ON CONFLICT (coletor_id, area_id) DO UPDATE SET ativo = true RETURNING coletor_area_id"
    );
    $pdo->prepare('UPDATE cfg_coletor_area SET ativo = false WHERE coletor_area_id = ?')->execute([$donoCaId]);
    $caId = null;
    try {
        $stmt->execute([$outro, $v['area_id']]);
        $caId = (int) $stmt->fetchColumn();
        assertSameValue(true, $enxerga(ct_usuario_coletor(false)), 'novo dono da área enxerga o ponto');
        assertSameValue(false, $enxerga(null), 'antigo dono deixa de enxergar');

        $pdo->prepare('UPDATE cfg_coletor_area SET ativo = false WHERE coletor_area_id = ?')->execute([$caId]);
        assertSameValue(false, $enxerga(ct_usuario_coletor(false)), 'área inativa não entra');
    } finally {
        if ($caId === null) {
            // INSERT falhou: nada a desfazer no vínculo do outro coletor.
        } elseif ($antes === false) {
            $pdo->prepare('DELETE FROM cfg_coletor_area WHERE coletor_area_id = ?')->execute([$caId]);
        } else {
            $pdo->prepare('UPDATE cfg_coletor_area SET ativo = ? WHERE coletor_area_id = ?')->execute([$antes ? 'true' : 'false', $caId]);
        }
        $pdo->prepare('UPDATE cfg_coletor_area SET ativo = true WHERE coletor_area_id = ?')->execute([$donoCaId]);
    }
});

test('rest coleta: lote concorrente no mesmo ponto espera o primeiro e o reenvio vira repetido', function () {
    ct_com_limpeza(function () {
        $item = ct_item('coleta', 1.75);
        $a = fd_outra_conexao();
        $b = fd_outra_conexao();
        $b->exec("SET lock_timeout = '300ms'");
        $coletorA = Coleta::resolverColetor($a, ct_usuario_coletor());

        $a->beginTransaction();
        try {
            Coleta::lancar($a, $coletorA, Coleta::pontos($a, $coletorA), Coleta::validarLote([$item]), date('Y-m-d H:i:s'));
            $b->beginTransaction();
            try {
                assertThrows(
                    fn() => Coleta::lancar($b, $coletorA, Coleta::pontos($b, $coletorA), Coleta::validarLote([$item]), date('Y-m-d H:i:s')),
                    'lock timeout'
                );
            } finally {
                $b->rollBack();
            }
            $a->commit();
        } catch (Throwable $e) {
            if ($a->inTransaction()) $a->rollBack();
            throw $e;
        }

        $r = ColetaRestService::lancar(['_auth' => ct_auth(), 'lancamentos' => [$item]])['lancamentos'][0];
        assertSameValue(true, $r['repetido']);
        $stmt = fx_pdo()->prepare('SELECT COUNT(*) FROM mov_caixa_lancamentos WHERE chave_idempotencia = ?');
        $stmt->execute([$item['chave']]);
        assertSameValue(1, (int) $stmt->fetchColumn());
    });
});
