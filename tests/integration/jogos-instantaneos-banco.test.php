<?php

declare(strict_types=1);

/**
 * Triggers dos jogos instantâneos (MINST, CINST, DINST, GINST) contra o banco `teste`: sorteio
 * fechado criado no ato da venda (um por item), data local, apuração por tipo, trava da banca e
 * extração instantânea única. Migration app/migrations/2026-12-05_jogos_instantaneos.sql.
 * Ver docs/exec-plans/completed/2026-12-03-milhar-instantanea.md.
 */

/** Multiplicador padrão do teste por jogo: o prêmio esperado de um palpite certo (valor 1,00). */
const JI_MULTIPLICADOR = [22 => 4000, 38 => 600, 39 => 60, 40 => 18];

/** Extração instantânea do banco `teste`; cria uma (igual ao legado) se não houver. [id, criou] */
function ji_extracao(PDO $pdo): array
{
    $id = (int) $pdo->query("SELECT MIN(extracao_id) FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchColumn();
    if ($id > 0) {
        return [$id, false];
    }
    $id = fx_criar_extracao($pdo, [
        'descricao' => 'INSTANTANEO-TESTE', 'hora_limite' => '23:59:00', 'premiacao_maxima' => 10,
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S', 'sexta' => 'S',
        'sabado' => 'S', 'domingo' => 'S', 'extracao_instantanea' => 'S',
    ]);
    return [$id, true];
}

/**
 * A venda instantânea exige a extração ligada à área do vendedor (B20). Devolve a função que
 * repõe o vínculo como estava.
 */
function ji_ligar_area(PDO $pdo, int $extracaoId): Closure
{
    $area = (int) fx_vendedor($pdo)['area_id'];
    $onde = "area_id = {$area} AND extracao_id = {$extracaoId}";
    // ::int porque o PDO devolve false tanto para ativo = false quanto para linha nenhuma
    $antes = $pdo->query("SELECT ativo::int FROM cfg_area_extracao WHERE {$onde}")->fetchColumn();
    if ($antes === false) {
        $pdo->exec("INSERT INTO cfg_area_extracao (area_id, extracao_id, ativo) VALUES ({$area}, {$extracaoId}, true)");
        return fn () => $pdo->exec("DELETE FROM cfg_area_extracao WHERE {$onde}");
    }
    $pdo->exec("UPDATE cfg_area_extracao SET ativo = true WHERE {$onde}");
    return fn () => $antes ? null : $pdo->exec("UPDATE cfg_area_extracao SET ativo = false WHERE {$onde}");
}

/** Modalidade instantânea com limites folgados; $fn($pdo, $modalidadeId, $extracaoId). */
function ji_com_modalidade(int $jogoId, callable $fn, array $campos = []): void
{
    $pdo = fx_pdo();
    [$extracaoId, $criou] = ji_extracao($pdo);
    $modalidadeId = 0;
    $reporVinculo = ji_ligar_area($pdo, $extracaoId);
    try {
        $c = array_merge([
            'multiplicador' => JI_MULTIPLICADOR[$jogoId], 'limite_min_sorteio_diario' => 1000000,
            'limite_min_sorteio_colocacao_diario' => 1000000, 'qtd_premios' => 5,
            'qtd_max_palpites' => null,
        ], $campos);
        $stmt = $pdo->prepare(
            "INSERT INTO cad_modalidade (jogo_id, ordem, apresentacao, multiplicador, ativo,
                    limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_premios, qtd_max_palpites)
             VALUES (:jogo, 99, 'TESTE INSTANTANEO', :mult, 'S', :dia, :col, :qtd, :max) RETURNING modalidade_id"
        );
        $stmt->execute([':jogo' => $jogoId, ':mult' => $c['multiplicador'],
                        ':dia' => $c['limite_min_sorteio_diario'],
                        ':col' => $c['limite_min_sorteio_colocacao_diario'],
                        ':qtd' => $c['qtd_premios'], ':max' => $c['qtd_max_palpites']]);
        $modalidadeId = (int) $stmt->fetchColumn();
        $fn($pdo, $modalidadeId, $extracaoId);
    } finally {
        // Todos os sorteios instantâneos dos bilhetes: o DELETE de mov_jb leva os itens das outras
        // modalidades do bilhete, e o ji_com_modalidade de fora não acharia mais o sorteio deles.
        $sorteios = "SELECT DISTINCT js.sorteio_id FROM mov_jb_sorteio js JOIN mov_sorteio s USING (sorteio_id)
                      WHERE s.extracao_id = {$extracaoId}
                        AND js.jb_id IN (SELECT jb_id FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId})";
        $jbs = $pdo->query("SELECT DISTINCT jb_id FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId}")
            ->fetchAll(PDO::FETCH_COLUMN);
        $ids = $pdo->query($sorteios)->fetchAll(PDO::FETCH_COLUMN);
        if ($jbs) {
            $pdo->exec('DELETE FROM mov_jb WHERE jb_id IN (' . implode(',', array_map('intval', $jbs)) . ')');
        }
        if ($ids) {
            $pdo->exec('DELETE FROM mov_sorteio WHERE sorteio_id IN (' . implode(',', array_map('intval', $ids)) . ')');
        }
        $pdo->exec("DELETE FROM cad_modalidade WHERE modalidade_id = {$modalidadeId}");
        $reporVinculo();
        if ($criou) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
    }
}

/** Bilhete vazio direto no banco, como o POS do legado. Devolve jb_id. */
function ji_bilhete(PDO $pdo): int
{
    $v = fx_vendedor($pdo);
    $terminal = (int) $pdo->query('SELECT terminal_id FROM cad_terminal ORDER BY terminal_id LIMIT 1')->fetchColumn();
    $stmt = $pdo->prepare(
        "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                             bilhete_numero, data_hora, total_bilhete, comissao_valor)
         VALUES (?, ?, ?, '0', 1, ?, 999998, now() AT TIME ZONE 'America/Sao_Paulo', 1, 0) RETURNING jb_id"
    );
    $stmt->execute([$v['area_id'], $v['coletor_id'], $terminal, $v['vendedor_id']]);
    return (int) $stmt->fetchColumn();
}

/** Item instantâneo no bilhete (sorteio_id 0: a trigger troca). Devolve jb_sorteio_id. */
function ji_item(PDO $pdo, int $jbId, int $modalidadeId, array $palpites, int $colocacaoFinal = 1): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade,
                colocao_inicial, colocao_final, valor_palpites, total_sorteio, comissao_sorteio,
                sorteado_valor, previsao_premio)
         VALUES (:jb, 0, :mod, :pal, :qtd, 1, :fim, 1, :total, 0, 0, 0)
         RETURNING jb_sorteio_id"
    );
    $stmt->execute([':jb' => $jbId, ':mod' => $modalidadeId, ':pal' => implode(',', $palpites),
                    ':qtd' => count($palpites), ':fim' => $colocacaoFinal, ':total' => count($palpites)]);
    return (int) $stmt->fetchColumn();
}

/** Venda de um item só. Devolve jb_sorteio_id. */
function ji_venda_sql(PDO $pdo, int $modalidadeId, array $palpites): int
{
    return ji_item($pdo, ji_bilhete($pdo), $modalidadeId, $palpites);
}

function ji_sorteio_da_venda(PDO $pdo, int $jbSorteioId): array
{
    return $pdo->query(
        "SELECT ms.sorteio_id, ms.extracao_id, ms.situacao, ms.sorteio_numero, ms.data_sorteio::text AS data_sorteio,
                ms.numeros_sorteados, js.sorteado, js.sorteado_valor, js.previsao_premio, e.premiacao_maxima
           FROM mov_jb_sorteio js
           JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
           JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
          WHERE js.jb_sorteio_id = {$jbSorteioId}"
    )->fetch(PDO::FETCH_ASSOC);
}

/** $n primeiros números com $digitos dígitos (0000..0399, 000..399, 00..99). */
function ji_numeros(int $digitos, int $n): array
{
    return array_map(fn ($i) => str_pad((string) $i, $digitos, '0', STR_PAD_LEFT), range(0, $n - 1));
}

/** Palpites que dão chance real de ganhar em poucas vendas: Dezena e Grupo sempre ganham. */
function ji_muitos_palpites(int $jogoId): array
{
    return match ($jogoId) {
        22 => ji_numeros(4, 400),
        38 => ji_numeros(3, 400),
        39 => ji_numeros(2, 100),
        40 => array_map(fn ($g) => str_pad((string) $g, 2, '0', STR_PAD_LEFT), range(1, 25)),
    };
}

/** O palpite que a 1ª milhar premia, conforme o tipo do jogo. */
function ji_parte_premiada(int $jogoId, string $milhar): string
{
    return match ($jogoId) {
        22 => $milhar,
        38 => substr($milhar, 1),
        39 => substr($milhar, 2),
        40 => str_pad((string) ResultadoSorteio::grupo($milhar), 2, '0', STR_PAD_LEFT),
    };
}

test('instantâneo banco: venda cria sorteio fechado com qtd_premios milhares, data de hoje em São Paulo', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        $jbSorteioId = ji_venda_sql($pdo, $modalidadeId, ['1234']);
        $s = ji_sorteio_da_venda($pdo, $jbSorteioId);
        assertSameValue($extracaoId, (int) $s['extracao_id']);
        assertSameValue('F', trim($s['situacao']));
        assertSameValue($jbSorteioId, (int) $s['sorteio_numero']);
        $hojeSp = $pdo->query("SELECT (now() AT TIME ZONE 'America/Sao_Paulo')::date::text")->fetchColumn();
        assertSameValue($hojeSp, $s['data_sorteio']);
        $numeros = explode(',', $s['numeros_sorteados']);
        assertSameValue(5, count($numeros));
        foreach ($numeros as $n) {
            assertTrue((bool) preg_match('/^\d{4}$/', $n), "milhar inválida: {$n}");
        }
    });
});

test('instantâneo banco: dois itens no mesmo bilhete ganham um sorteio cada', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $milhar) {
        ji_com_modalidade(40, function (PDO $pdo, int $grupo) use ($milhar) {
            $jbId = ji_bilhete($pdo);
            $a = ji_sorteio_da_venda($pdo, ji_item($pdo, $jbId, $milhar, ['1234']));
            $b = ji_sorteio_da_venda($pdo, ji_item($pdo, $jbId, $grupo, ['15']));
            assertTrue($a['sorteio_id'] !== $b['sorteio_id'], 'cada item tem o próprio sorteio');
        });
    });
});

test('instantâneo banco: quantidade de prêmios vem da modalidade', function () {
    ji_com_modalidade(40, function (PDO $pdo, int $modalidadeId) {
        $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, ['15']));
        assertSameValue(3, count(explode(',', $s['numeros_sorteados'])));
    }, ['qtd_premios' => 3]);
});

test('instantâneo banco: os quatro jogos são do tipo 5 e a extração continua no JB', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        assertSameValue([5], array_map('intval', $pdo->query(
            'SELECT DISTINCT filtro_banca FROM int_jogo WHERE jogo_id IN (22, 38, 39, 40)'
        )->fetchAll(PDO::FETCH_COLUMN)));
        assertSameValue(1, (int) $pdo->query("SELECT filtro_banca FROM cad_extracao WHERE extracao_id = {$extracaoId}")->fetchColumn());
    });
});

foreach ([22 => 'Milhar', 38 => 'Centena', 39 => 'Dezena', 40 => 'Grupo'] as $jogoId => $nome) {
    test("instantâneo banco: {$nome} do 1º ao 5º com limites folgados ganha e o prêmio bate com as milhares", function () use ($jogoId) {
        ji_com_modalidade($jogoId, function (PDO $pdo, int $modalidadeId) use ($jogoId) {
            $palpites = ji_muitos_palpites($jogoId);
            $ganhou = null;
            for ($i = 0; $i < 100 && $ganhou === null; $i++) {
                $id = ji_item($pdo, ji_bilhete($pdo), $modalidadeId, $palpites, 5);
                $s = ji_sorteio_da_venda($pdo, $id);
                if ($s['sorteado'] === 'S') {
                    $ganhou = $s;
                }
            }
            assertTrue($ganhou !== null, '100 vendas sem nenhum prêmio');
            // Cada colocação cuja parte da milhar está nos palpites paga multiplicador x valor (1,00).
            $acertos = 0;
            foreach (explode(',', $ganhou['numeros_sorteados']) as $milhar) {
                $acertos += in_array(ji_parte_premiada($jogoId, $milhar), $palpites, true) ? 1 : 0;
            }
            assertTrue($acertos > 0, 'sorteado = S sem milhar que premie');
            assertSameValue((float) (JI_MULTIPLICADOR[$jogoId] * $acertos), (float) $ganhou['sorteado_valor']);
        });
    });
}

test('instantâneo banco: Dezena e Grupo com todos os palpites ganham na primeira venda', function () {
    foreach ([39, 40] as $jogoId) {
        ji_com_modalidade($jogoId, function (PDO $pdo, int $modalidadeId) use ($jogoId) {
            $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, ji_muitos_palpites($jogoId)));
            assertSameValue('S', $s['sorteado'], "jogo {$jogoId}");
        });
    }
});

test('instantâneo banco: prêmio por poule acima do limite nunca ganha', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $modalidadeId) {
        // Metade das dezenas: cada sorteio tem ~50% de chance de premiar e a trava refaz.
        // (Com as 100 dezenas todo sorteio premia: a trava esgota as tentativas e a venda falha.)
        for ($i = 0; $i < 5; $i++) {
            $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, ji_numeros(2, 50)));
            assertSameValue('N', $s['sorteado'], 'previsão 60 > limite 10: não pode ganhar');
            assertSameValue(0.0, (float) $s['sorteado_valor']);
            assertTrue($s['numeros_sorteados'] !== '', 'a venda recusada como prêmio ainda tem números');
        }
    }, ['limite_min_sorteio_colocacao_diario' => 10]);
});

test('instantâneo banco: sem limites cadastrados nunca ganha (igual ao legado)', function () {
    ji_com_modalidade(40, function (PDO $pdo, int $modalidadeId) {
        $metade = array_slice(ji_muitos_palpites(40), 0, 12);
        for ($i = 0; $i < 5; $i++) {
            $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, $metade));
            assertSameValue('N', $s['sorteado']);
        }
    }, ['limite_min_sorteio_diario' => null, 'limite_min_sorteio_colocacao_diario' => null]);
});

test('instantâneo banco: soma diária é por jogo (Dezena premiada não trava o Grupo)', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $dezena) {
        ji_com_modalidade(40, function (PDO $pdo, int $grupo) use ($dezena) {
            $somaHoje = (float) $pdo->query(
                "SELECT coalesce(sum(js.sorteado_valor), 0) FROM mov_jb_sorteio js
                   JOIN cad_modalidade m ON m.modalidade_id = js.modalidade_id AND m.jogo_id = 39
                   JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
                  WHERE ms.data_sorteio = (now() AT TIME ZONE 'America/Sao_Paulo')::date"
            )->fetchColumn();
            assertSameValue(0.0, $somaHoje, 'banco teste com prêmio de Dezena Instantânea de hoje sobrando');
            // Dezena com limite diário 60: o primeiro prêmio de 60 esgota o dia da Dezena.
            $pdo->exec("UPDATE cad_modalidade SET limite_min_sorteio_diario = 60 WHERE modalidade_id = {$dezena}");
            assertSameValue('S', ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $dezena, ji_muitos_palpites(39)))['sorteado']);
            // Metade das dezenas: a trava refaz até sair um sorteio sem prêmio.
            assertSameValue('N', ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $dezena, ji_numeros(2, 50)))['sorteado']);
            assertSameValue('S', ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $grupo, ji_muitos_palpites(40)))['sorteado']);
        });
    });
});

test('instantâneo banco: aposta que sempre premia acima da trava esgota as tentativas e não grava', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $modalidadeId) {
        $jbId = ji_bilhete($pdo);
        $msg = '';
        try {
            ji_item($pdo, $jbId, $modalidadeId, ji_muitos_palpites(39));
        } catch (PDOException $e) {
            $msg = $e->getMessage();
        }
        assertTrue(str_contains($msg, 'dentro do limite da banca'), "mensagem: {$msg}");
        assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM mov_jb_sorteio WHERE jb_id = {$jbId}")->fetchColumn());
        $pdo->exec("DELETE FROM mov_jb WHERE jb_id = {$jbId}");
    }, ['limite_min_sorteio_colocacao_diario' => 10]);
});

test('instantâneo banco: modalidade instantânea não cria extração', function () {
    $pdo = fx_pdo();
    $antes = (int) $pdo->query('SELECT COUNT(*) FROM cad_extracao')->fetchColumn();
    ji_com_modalidade(38, function (PDO $pdo) use ($antes) {
        $esperado = $antes + ((int) $pdo->query("SELECT COUNT(*) FROM cad_extracao WHERE descricao = 'INSTANTANEO-TESTE'")->fetchColumn());
        assertSameValue($esperado, (int) $pdo->query('SELECT COUNT(*) FROM cad_extracao')->fetchColumn());
    });
});

test('instantâneo banco: só pode existir uma extração instantânea', function () {
    ji_com_modalidade(22, function (PDO $pdo) {
        $falhou = false;
        try {
            fx_criar_extracao($pdo, ['extracao_instantanea' => 'S']);
        } catch (PDOException $e) {
            $falhou = str_contains($e->getMessage(), 'uq_cad_extracao_instantanea');
        }
        assertTrue($falhou, 'segunda extração instantânea deveria violar o índice único');
    });
});

test('instantâneo banco: sem extração instantânea a venda falha com mensagem clara', function () {
    $pdo = fx_pdo();
    if ((int) $pdo->query("SELECT COUNT(*) FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchColumn() > 0) {
        return; // banco com extração real: o caso não se aplica
    }
    $modalidadeId = (int) $pdo->query(
        "INSERT INTO cad_modalidade (jogo_id, ordem, apresentacao, multiplicador, ativo)
         VALUES (22, 99, 'TESTE INSTANTANEO', 4000, 'S') RETURNING modalidade_id"
    )->fetchColumn();
    $jbId = ji_bilhete($pdo);
    try {
        $msg = '';
        try {
            ji_item($pdo, $jbId, $modalidadeId, ['1234']);
        } catch (PDOException $e) {
            $msg = $e->getMessage();
        }
        assertTrue(str_contains($msg, 'cadastre a extração instantânea'), "mensagem: {$msg}");
    } finally {
        $pdo->exec("DELETE FROM mov_jb WHERE jb_id = {$jbId}");
        $pdo->exec("DELETE FROM cad_modalidade WHERE modalidade_id = {$modalidadeId}");
    }
});

test('instantâneo banco: sorteio vai de 0000 a 9999 (a milhar 0000 pode sair)', function () {
    $def = fx_pdo()->query("SELECT pg_get_functiondef('public.func_sorteio_milhar_instanaea'::regproc)")->fetchColumn();
    assertContainsText('floor(random() * 10000)', $def);
});

test('instantâneo banco: milhar terminada em 00 é grupo 25 e não desloca as colocações seguintes', function () {
    // Números fixos regravados no sorteio do item: a trigger de apuração roda de novo.
    $casos = [
        39 => [['00'], 2],   // Dezena 00 = 2ª milhar (5600)
        40 => [['25'], 2],   // Grupo 25 = 2ª milhar (5600)
        38 => [['890'], 3],  // Centena 890 = 3ª milhar (7890), não sobe para a 2ª
    ];
    foreach ($casos as $jogoId => [$palpites, $colocacao]) {
        ji_com_modalidade($jogoId, function (PDO $pdo, int $modalidadeId) use ($jogoId, $palpites, $colocacao) {
            $id = ji_item($pdo, ji_bilhete($pdo), $modalidadeId, $palpites, $colocacao);
            $sorteioId = (int) ji_sorteio_da_venda($pdo, $id)['sorteio_id'];
            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '' WHERE sorteio_id = {$sorteioId}");
            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '1234,5600,7890' WHERE sorteio_id = {$sorteioId}");
            $s = ji_sorteio_da_venda($pdo, $id);
            assertSameValue('S', $s['sorteado'], "jogo {$jogoId}");
            assertSameValue((float) JI_MULTIPLICADOR[$jogoId], (float) $s['sorteado_valor'], "jogo {$jogoId}");
        });
    }
    // Só o 1º prêmio: a 2ª milhar (7890 antes da correção) não paga quem jogou no 1º.
    ji_com_modalidade(38, function (PDO $pdo, int $modalidadeId) {
        $id = ji_item($pdo, ji_bilhete($pdo), $modalidadeId, ['890'], 1);
        $sorteioId = (int) ji_sorteio_da_venda($pdo, $id)['sorteio_id'];
        $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '' WHERE sorteio_id = {$sorteioId}");
        $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '1234,5600,7890' WHERE sorteio_id = {$sorteioId}");
        assertSameValue('N', ji_sorteio_da_venda($pdo, $id)['sorteado']);
    });
});
