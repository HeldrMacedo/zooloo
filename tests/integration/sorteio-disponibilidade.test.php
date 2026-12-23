<?php

declare(strict_types=1);

/** Extração todos os dias vinculada à área do vendedor de teste; roda $fn($pdo, $extracaoId, $areaId). */
function sd_com_extracao(array $campos, callable $fn, bool $vincular = true, bool $vinculoAtivo = true): void
{
    $pdo = fx_pdo();
    $areaId = fx_vendedor($pdo)['area_id'];
    $id = fx_criar_extracao($pdo, array_merge([
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S',
        'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
    ], $campos));
    try {
        if ($vincular) {
            fx_vincular_area($pdo, $id, $areaId, $vinculoAtivo);
        }
        $fn($pdo, $id, $areaId);
    } finally {
        fx_limpar_extracao($pdo, $id);
    }
}

function sd_sorteio_na_data(PDO $pdo, int $extracaoId, string $data): ?int
{
    $stmt = $pdo->prepare('SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = ? AND data_sorteio = ? ORDER BY sorteio_id LIMIT 1');
    $stmt->execute([$extracaoId, $data]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int) $id;
}

/** Insere sorteio aberto à mão (fora da geração automática). */
function sd_inserir_sorteio(PDO $pdo, int $extracaoId, string $data, int $numero, string $situacao = 'A'): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO mov_sorteio (extracao_id, data_sorteio, hora_sorteio, sorteio_numero, situacao, numeros_sorteados)
         VALUES (?, ?, '00:00:01', ?, ?, '') RETURNING sorteio_id"
    );
    $stmt->execute([$extracaoId, $data, $numero, $situacao]);
    return (int) $stmt->fetchColumn();
}

function sd_ids_da_extracao(array $linhas, int $extracaoId): array
{
    return array_values(array_map(
        fn ($r) => (int) $r['sorteio_id'],
        array_filter($linhas, fn ($r) => (int) $r['extracao_id'] === $extracaoId)
    ));
}

test('disponibilidade: listarAbertos devolve sorteio de amanhã', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        $linhas = SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje(1));
        assertSameValue([sd_sorteio_na_data($pdo, $id, fx_hoje(1))], sd_ids_da_extracao($linhas, $id));
        $linha = array_values(array_filter($linhas, fn ($r) => (int) $r['extracao_id'] === $id))[0];
        foreach (['sorteio_id', 'sorteio_numero', 'data_sorteio', 'hora_sorteio', 'situacao', 'extracao_id',
                  'extracao_descricao', 'extracao_descricao_completa', 'hora_limite', 'extracao_instantanea'] as $col) {
            assertTrue(array_key_exists($col, $linha), "coluna {$col} ausente");
        }
    });
});

test('disponibilidade: listarAbertos não devolve sorteio de outra data', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        $linhas = SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje(1));
        assertTrue(!in_array(sd_sorteio_na_data($pdo, $id, fx_hoje(2)), sd_ids_da_extracao($linhas, $id), true));
    });
});

test('disponibilidade: listarAbertos não devolve sorteio de hoje após hora limite', function () {
    sd_com_extracao(['hora_limite' => '00:00:01'], function (PDO $pdo, int $id, int $areaId) {
        sd_inserir_sorteio($pdo, $id, fx_hoje(), 9000);
        assertSameValue([], sd_ids_da_extracao(SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje()), $id));
    });
});

test('disponibilidade: listarAbertos ignora extração sem vínculo com a área', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        assertSameValue([], sd_ids_da_extracao(SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje(1)), $id));
    }, false);
});

test('disponibilidade: listarAbertos ignora extração com vínculo inativo', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        assertSameValue([], sd_ids_da_extracao(SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje(1)), $id));
    }, true, false);
});

test('disponibilidade: listarDatas devolve as 7 datas da extração em ordem, sem repetir', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        $datas = SorteioDisponibilidade::listarDatas($pdo, $areaId);
        $esperadas = array_column(fx_abertos($pdo, $id), 'data_sorteio');
        foreach ($esperadas as $data) {
            assertTrue(in_array($data, $datas, true), "{$data} deveria estar em listarDatas");
        }
        $ordenadas = $datas;
        sort($ordenadas);
        assertSameValue($ordenadas, $datas, 'ordem crescente');
        assertSameValue(count(array_unique($datas)), count($datas), 'sem repetir');
    });
});

test('disponibilidade: estaVendavel verdadeiro para sorteio futuro aberto', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        assertTrue(SorteioDisponibilidade::estaVendavel($pdo, sd_sorteio_na_data($pdo, $id, fx_hoje(1)), $areaId));
    });
});

test('disponibilidade: estaVendavel falso para hoje após hora limite', function () {
    sd_com_extracao(['hora_limite' => '00:00:01'], function (PDO $pdo, int $id, int $areaId) {
        $sid = sd_inserir_sorteio($pdo, $id, fx_hoje(), 9000);
        assertTrue(!SorteioDisponibilidade::estaVendavel($pdo, $sid, $areaId));
    });
});

test('disponibilidade: estaVendavel falso para sorteio encerrado', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        fx_encerrar($pdo, $sid);
        assertTrue(!SorteioDisponibilidade::estaVendavel($pdo, $sid, $areaId));
    });
});

test('disponibilidade: sorteio aberto com resultado lançado não vende nem é listado; limpar libera', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        $listado = fn () => in_array($sid, sd_ids_da_extracao(SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje(1)), $id), true);
        foreach (['1111,2222,3333,4444,5555' => false, '' => true] as $numeros => $vendavel) {
            $pdo->prepare('UPDATE mov_sorteio SET numeros_sorteados = ? WHERE sorteio_id = ?')->execute([$numeros, $sid]);
            assertSameValue($vendavel, SorteioDisponibilidade::estaVendavel($pdo, $sid, $areaId));
            assertSameValue($vendavel, $listado());
        }
    });
});

test('disponibilidade: estaVendavel falso para data passada com situacao A', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        $sid = sd_inserir_sorteio($pdo, $id, fx_hoje(-1), 9001);
        assertTrue(!SorteioDisponibilidade::estaVendavel($pdo, $sid, $areaId));
    });
});

test('disponibilidade: estaVendavel falso para outra área', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        assertTrue(!SorteioDisponibilidade::estaVendavel($pdo, sd_sorteio_na_data($pdo, $id, fx_hoje(1)), $areaId + 100000));
    });
});

test('disponibilidade: dataAnteriorAHoje', function () {
    $pdo = fx_pdo();
    assertTrue(SorteioDisponibilidade::dataAnteriorAHoje($pdo, fx_hoje(-1)), 'ontem');
    assertTrue(!SorteioDisponibilidade::dataAnteriorAHoje($pdo, fx_hoje()), 'hoje');
    assertTrue(!SorteioDisponibilidade::dataAnteriorAHoje($pdo, fx_hoje(1)), 'amanhã');
});

test('disponibilidade: existeOutroAbertoNaData', function () {
    sd_com_extracao([], function (PDO $pdo, int $id, int $areaId) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        assertTrue(SorteioDisponibilidade::existeOutroAbertoNaData($pdo, $sid, fx_hoje(2)), 'data de outro aberto');
        assertTrue(!SorteioDisponibilidade::existeOutroAbertoNaData($pdo, $sid, fx_hoje(30)), 'data livre');
        assertTrue(!SorteioDisponibilidade::existeOutroAbertoNaData($pdo, $sid, fx_hoje(1)), 'própria data');
    });
});

test('disponibilidade: listarAbertos e listarDatas separam as extrações por jogo', function () {
    sd_com_extracao(['filtro_banca' => 2], function (PDO $pdo, int $id, int $areaId) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        assertSameValue([], sd_ids_da_extracao(SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje(1)), $id));
        assertSameValue([$sid], sd_ids_da_extracao(SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje(1), 2), $id));
        assertSameValue([], sd_ids_da_extracao(SorteioDisponibilidade::listarAbertos($pdo, $areaId, fx_hoje(1), 3), $id));

        // Só a extração de Quininha tem sorteio em todas as 7 datas: ao menos elas vêm com filtro 2.
        $datasQuininha = SorteioDisponibilidade::listarDatas($pdo, $areaId, 2);
        foreach (array_column(fx_abertos($pdo, $id), 'data_sorteio') as $data) {
            assertTrue(in_array($data, $datasQuininha, true), "{$data} deveria estar nas datas da Quininha");
        }
    });
});
