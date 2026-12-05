<?php

declare(strict_types=1);

/** Insere sorteio já encerrado (situacao = 'F') com os números. Devolve sorteio_id. */
function rr_encerrado(PDO $pdo, int $extracaoId, string $data, int $numero, string $numeros): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO mov_sorteio (extracao_id, data_sorteio, hora_sorteio, sorteio_numero, situacao, numeros_sorteados)
         VALUES (?, ?, '10:40:00', ?, 'F', ?) RETURNING sorteio_id"
    );
    $stmt->execute([$extracaoId, $data, $numero, $numeros]);
    return (int) $stmt->fetchColumn();
}

function rr_recentes(array $data = []): array
{
    return ResultadoRestService::recentes(['_auth' => ['id' => fx_vendedor(fx_pdo())['usuario_id']]] + $data);
}

function rr_do_sorteio(array $resposta, int $sorteioId): ?array
{
    return array_values(array_filter($resposta['resultados'], fn ($r) => $r['sorteio_id'] === $sorteioId))[0] ?? null;
}

test('rest resultado: sem data devolve os encerrados de hoje em São Paulo com milhar e grupo', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = rr_encerrado($pdo, $id, fx_hoje(), 9001, '5724,4300,9016');
        $resposta = rr_recentes();

        assertSameValue(fx_hoje(), $resposta['data']);
        assertSameValue(fx_hoje(), $resposta['hoje']);
        assertSameValue(fx_hoje(-30), $resposta['data_minima']);

        $linha = rr_do_sorteio($resposta, $sid);
        assertTrue($linha !== null, 'sorteio encerrado de hoje deveria aparecer');
        assertSameValue($id, $linha['extracao_id']);
        assertSameValue(fx_hoje(), $linha['data_sorteio']);
        assertSameValue('10:40:00', $linha['hora_sorteio']);
        assertSameValue(
            ['posicao' => 2, 'numero' => '4300', 'grupo' => 25, 'grupo_descricao' => 'Vaca'],
            $linha['numeros'][1]
        );
        assertSameValue(3, count($linha['numeros']));
        assertSameValue(false, $linha['instantanea']);
    });
});

test('rest resultado: data passada devolve só os encerrados daquele dia, nunca os abertos', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $ontem = rr_encerrado($pdo, $id, fx_hoje(-1), 9001, '1111');
        $hoje = rr_encerrado($pdo, $id, fx_hoje(), 9002, '2222');
        $resposta = rr_recentes(['data' => fx_hoje(-1)]);

        assertSameValue(fx_hoje(-1), $resposta['data']);
        assertTrue(rr_do_sorteio($resposta, $ontem) !== null, 'encerrado de ontem');
        assertTrue(rr_do_sorteio($resposta, $hoje) === null, 'encerrado de hoje não entra na consulta de ontem');

        $ids = array_column(rr_recentes()['resultados'], 'sorteio_id');
        foreach (array_column(fx_abertos($pdo, $id), 'sorteio_id') as $aberto) {
            assertTrue(!in_array((int) $aberto, $ids, true), 'sorteio aberto não é resultado');
        }
    });
});

test('rest resultado: filtra pelo jogo (padrão Jogo do Bicho) e dezenas vêm sem grupo', function () {
    sd_com_extracao(['filtro_banca' => 2], function (PDO $pdo, int $id) {
        $sid = rr_encerrado($pdo, $id, fx_hoje(), 9001, '5,12,33,47,80');
        assertTrue(rr_do_sorteio(rr_recentes(), $sid) === null, 'sem filtro_banca não devolve a Quininha');

        $linha = rr_do_sorteio(rr_recentes(['filtro_banca' => 2]), $sid);
        assertTrue($linha !== null, 'filtro_banca 2 devolve a Quininha');
        assertSameValue(['05', '12', '33', '47', '80'], array_column($linha['numeros'], 'numero'));
        assertSameValue([null], array_values(array_unique(array_column($linha['numeros'], 'grupo'), SORT_REGULAR)));
    });
});

test('rest resultado: ignora extração sem vínculo ativo com a área do vendedor', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = rr_encerrado($pdo, $id, fx_hoje(), 9001, '1234');
        assertTrue(rr_do_sorteio(rr_recentes(), $sid) === null, 'sem vínculo');
    }, false);
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = rr_encerrado($pdo, $id, fx_hoje(), 9001, '1234');
        assertTrue(rr_do_sorteio(rr_recentes(), $sid) === null, 'vínculo inativo');
    }, true, false);
});

test('rest resultado: extracao_id limita a uma extração', function () {
    sd_com_extracao([], function (PDO $pdo, int $a) {
        sd_com_extracao([], function (PDO $pdo, int $b) use ($a) {
            $sa = rr_encerrado($pdo, $a, fx_hoje(), 9001, '1234');
            $sb = rr_encerrado($pdo, $b, fx_hoje(), 9001, '4321');
            $resposta = rr_recentes(['extracao_id' => $a]);
            assertTrue(rr_do_sorteio($resposta, $sa) !== null, 'extração pedida');
            assertTrue(rr_do_sorteio($resposta, $sb) === null, 'outra extração fica fora');
            assertSameValue([$a], array_values(array_unique(array_column($resposta['resultados'], 'extracao_id'))));
        });
    });
});

test('rest resultado: vendedor inexistente é recusado', function () {
    assertThrows(fn () => ResultadoRestService::recentes(['_auth' => ['id' => 987654321]]), 'Vendedor não encontrado');
});
