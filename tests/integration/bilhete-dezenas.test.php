<?php

declare(strict_types=1);

use Adianti\Database\TTransaction;

/**
 * Venda de Quininha/Seninha/Lotinha pelo BilheteRestService::registrar contra o banco `teste`
 * e suas triggers: cartela validada, cobrada uma vez, colocações apuradas e extração do mesmo jogo.
 */

const BD_CARTELA_13 = ['80', '01', '05', '09', '13', '22', '31', '40', '44', '51', '60', '66', '71'];

/** Modalidade ativa do jogo com a quantidade de dezenas pedida. */
function bd_modalidade(PDO $pdo, int $jogoId, int $qtdDezenas): array
{
    $stmt = $pdo->prepare(
        "SELECT modalidade_id, multiplicador_colocacao_01, multiplicador_colocacao_02, qtd_dezenas_grade
         FROM cad_modalidade WHERE jogo_id = ? AND multiplicador = ? AND ativo = 'S'
         ORDER BY modalidade_id LIMIT 1"
    );
    $stmt->execute([$jogoId, $qtdDezenas]);
    $mod = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mod) {
        throw new RuntimeException("banco teste sem modalidade do jogo {$jogoId} com {$qtdDezenas} dezenas");
    }
    return $mod;
}

/** Extração do jogo (filtro_banca) todos os dias, ligada à área do vendedor; roda $fn($pdo, $sorteioId). */
function bd_com_sorteio(int $filtroBanca, callable $fn): void
{
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $extracaoId = fx_criar_extracao($pdo, [
        'filtro_banca' => $filtroBanca,
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S',
        'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
    ]);
    try {
        fx_vincular_area($pdo, $extracaoId, $vendedor['area_id']);
        $sorteioId = (int) $pdo->query(
            "SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = {$extracaoId} AND situacao = 'A' ORDER BY data_sorteio LIMIT 1"
        )->fetchColumn();
        $fn($pdo, $sorteioId);
    } finally {
        fx_limpar_extracao($pdo, $extracaoId);
    }
}

function bd_registrar(int $sorteioId, int $modalidadeId, array $palpites, float $valor = 2.00): array
{
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    return BilheteRestService::registrar([
        '_auth' => ['id' => $vendedor['usuario_id']],
        'data'  => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => [[
            'sorteio_id'        => $sorteioId,
            'modalidade_id'     => $modalidadeId,
            'palpites'          => $palpites,
            // O app manda 1 a 1; o backend fixa as colocações que a trigger apura.
            'colocacao_inicial' => 1,
            'colocacao_final'   => 1,
            'valor_palpite'     => $valor,
            'rateado'           => true,
        ]]],
    ]);
}

function bd_linha_palpite(PDO $pdo, int $jbSorteioId): array
{
    $rows = $pdo->query(
        "SELECT palpite, valor_palpite, premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, jogou_colocacao_01, jogou_colocacao_02,
                jogou_colocacao_03, jogou_colocacao_04
         FROM mov_jb_sort_palpite WHERE jb_sorteio_id = {$jbSorteioId}"
    )->fetchAll(PDO::FETCH_ASSOC);
    assertSameValue(1, count($rows), 'a cartela é um único mov_jb_sort_palpite');
    return $rows[0];
}

test('dezenas: Quininha 13 grava a cartela em ordem, cobrada uma vez, 1º ao 3º prêmio', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        $detalhe = bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13, 2.00);

        $item = $detalhe['sorteios'][0];
        $ordenada = BD_CARTELA_13;
        sort($ordenada, SORT_STRING);
        assertSameValue($ordenada, $item['palpites']);
        assertSameValue(2.00, round((float) $item['total_sorteio'], 2));
        assertSameValue(2.00, round((float) $detalhe['total_bilhete'], 2));
        assertSameValue(1, (int) $item['colocao_inicial']);
        assertSameValue(3, (int) $item['colocao_final']);

        $linha = bd_linha_palpite($pdo, (int) $item['jb_sorteio_id']);
        assertSameValue(implode(',', $ordenada), $linha['palpite']);
        assertSameValue(round(2 * (float) $mod['multiplicador_colocacao_01'], 2), round((float) $linha['premio_colocacao_01'], 2));
        assertSameValue(['S', 'S', 'S', 'N'], [$linha['jogou_colocacao_01'], $linha['jogou_colocacao_02'],
                                              $linha['jogou_colocacao_03'], $linha['jogou_colocacao_04']]);

        $qtd = (int) $pdo->query("SELECT palpites_quantidade FROM mov_jb_sorteio WHERE jb_sorteio_id = {$item['jb_sorteio_id']}")->fetchColumn();
        assertSameValue(1, $qtd);
    });
});

test('dezenas: Lotinha joga só o 1º prêmio', function () {
    bd_com_sorteio(4, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 37, 17);
        $cartela = array_map(fn ($n) => sprintf('%02d', $n), range(1, 17));
        $item = bd_registrar($sorteioId, (int) $mod['modalidade_id'], $cartela, 1.00)['sorteios'][0];
        assertSameValue(1, (int) $item['colocao_final']);
        $linha = bd_linha_palpite($pdo, (int) $item['jb_sorteio_id']);
        assertSameValue(['S', 'N'], [$linha['jogou_colocacao_01'], $linha['jogou_colocacao_02']]);
    });
});

test('dezenas: recusa cartela com quantidade diferente da modalidade', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        assertThrows(
            fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], array_slice(BD_CARTELA_13, 0, 12)),
            'Marque exatamente 13 dezenas'
        );
    });
});

test('dezenas: recusa dezena fora da cartela da modalidade', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        $original = (int) $mod['qtd_dezenas_grade'];
        $pdo->exec("UPDATE cad_modalidade SET qtd_dezenas_grade = 70 WHERE modalidade_id = {$mod['modalidade_id']}");
        try {
            assertThrows(
                fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13),
                'Dezena 80 fora da cartela (01 a 70)'
            );
        } finally {
            $pdo->exec("UPDATE cad_modalidade SET qtd_dezenas_grade = {$original} WHERE modalidade_id = {$mod['modalidade_id']}");
        }
    });
});

test('dezenas: recusa Quininha em extração de outro jogo', function () {
    bd_com_sorteio(1, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        assertThrows(
            fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13),
            'A extração escolhida não é deste jogo'
        );
    });
});

test('dezenas: recusa Milhar em extração de Quininha', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $milhar = (int) $pdo->query('SELECT MIN(modalidade_id) FROM cad_modalidade WHERE jogo_id = 2')->fetchColumn();
        assertThrows(fn () => bd_registrar($sorteioId, $milhar, ['1234']), 'A extração escolhida não é deste jogo');
    });
});

test('dezenas: apuração da Quininha paga a quina e a quadra pela cartela vendida', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        $item = bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13, 1.00)['sorteios'][0];
        $resultado = $pdo->prepare('SELECT sorteado, sorteado_colocacao, sorteado_valor FROM mov_jb_sorteio WHERE jb_sorteio_id = ?');
        $sortear = $pdo->prepare('UPDATE mov_sorteio SET numeros_sorteados = ? WHERE sorteio_id = ?');

        $sortear->execute(['01,05,09,13,22', $sorteioId]);
        $resultado->execute([$item['jb_sorteio_id']]);
        $r = $resultado->fetch(PDO::FETCH_ASSOC);
        assertSameValue('S', $r['sorteado']);
        assertSameValue('01', $r['sorteado_colocacao']);
        assertSameValue(round((float) $mod['multiplicador_colocacao_01'], 2), round((float) $r['sorteado_valor'], 2));

        // Quatro dezenas da cartela + uma fora: quadra (2º prêmio).
        $sortear->execute(['01,05,09,13,02', $sorteioId]);
        $resultado->execute([$item['jb_sorteio_id']]);
        $r = $resultado->fetch(PDO::FETCH_ASSOC);
        assertSameValue('S', $r['sorteado']);
        assertSameValue('02', $r['sorteado_colocacao']);
        assertSameValue(round((float) $mod['multiplicador_colocacao_02'], 2), round((float) $r['sorteado_valor'], 2));
    });
});

test('dezenas: listar devolve a quantidade de dezenas e o tamanho da cartela', function () {
    $pdo = fx_pdo();
    $mod = bd_modalidade($pdo, 25, 13);
    $lista = ModalidadeRestService::listar(['data' => ['filtro_banca' => 2]]);
    $item = array_values(array_filter($lista, fn ($m) => $m['modalidade_id'] === (int) $mod['modalidade_id']))[0] ?? null;
    assertTrue($item !== null, 'Quininha 13 ausente do listar');
    assertSameValue(13, $item['qtd_dezenas']);
    assertSameValue((int) $mod['qtd_dezenas_grade'], $item['qtd_dezenas_grade']);
    assertSameValue((float) $mod['multiplicador_colocacao_01'], $item['multiplicador_colocacao_01']);
});

/** Roda $fn com cfg_parametros trocado e devolve a tabela ao estado anterior. */
function bd_com_parametros(array $campos, callable $fn): void
{
    $pdo = fx_pdo();
    $existente = $pdo->query('SELECT parametros_id FROM cfg_parametros ORDER BY parametros_id LIMIT 1')->fetchColumn();
    $colunas = array_keys($campos);
    if ($existente === false) {
        $campos += ['nome_banca' => 'TESTE']; // NOT NULL
        $colunas = array_keys($campos);
        $sql = sprintf(
            'INSERT INTO cfg_parametros (%s) VALUES (%s) RETURNING parametros_id',
            implode(', ', $colunas),
            implode(', ', array_map(fn ($c) => ':' . $c, $colunas))
        );
        $stmt = $pdo->prepare($sql);
        $stmt->execute($campos);
        $id = (int) $stmt->fetchColumn();
        try {
            $fn();
        } finally {
            $pdo->exec("DELETE FROM cfg_parametros WHERE parametros_id = {$id}");
        }
        return;
    }
    $antes = $pdo->query('SELECT ' . implode(', ', $colunas) . " FROM cfg_parametros WHERE parametros_id = {$existente}")->fetch(PDO::FETCH_ASSOC);
    $set = implode(', ', array_map(fn ($c) => "{$c} = :{$c}", $colunas));
    $upd = $pdo->prepare("UPDATE cfg_parametros SET {$set} WHERE parametros_id = {$existente}");
    $upd->execute($campos);
    try {
        $fn();
    } finally {
        $upd->execute($antes);
    }
}

function bd_siglas_jogos(): array
{
    return array_column(ModalidadeRestService::jogos([]), 'sigla');
}

test('dezenas: jogos lista JB, Quininha, Seninha e Lotinha na ordem', function () {
    bd_com_parametros(['ativo_quininha' => 'S', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'S'], function () {
        $jogos = ModalidadeRestService::jogos([]);
        assertSameValue(['JB', 'QUI', 'SEN', 'LOT'], array_column($jogos, 'sigla'));
        assertSameValue([1, 2, 3, 4], array_column($jogos, 'filtro_banca'));
        assertSameValue('Quininha', $jogos[1]['nome']);
    });
});

test('dezenas: jogos esconde o jogo desligado nos parâmetros', function () {
    bd_com_parametros(['ativo_quininha' => 'N', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'N'], function () {
        assertSameValue(['JB', 'SEN'], bd_siglas_jogos());
    });
});

test('dezenas: jogos esconde o jogo sem modalidade ativa', function () {
    $pdo = fx_pdo();
    $ativas = $pdo->query("SELECT modalidade_id FROM cad_modalidade WHERE jogo_id = 27 AND ativo = 'S'")->fetchAll(PDO::FETCH_COLUMN);
    $in = implode(',', array_map('intval', $ativas)) ?: '0';
    $pdo->exec("UPDATE cad_modalidade SET ativo = 'N' WHERE modalidade_id IN ({$in})");
    try {
        bd_com_parametros(['ativo_quininha' => 'S', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'S'], function () {
            assertTrue(!in_array('SEN', bd_siglas_jogos(), true), 'Seninha sem modalidade ativa');
        });
    } finally {
        $pdo->exec("UPDATE cad_modalidade SET ativo = 'S' WHERE modalidade_id IN ({$in})");
    }
});

test('dezenas: registrar recusa jogo desligado nos parâmetros', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        bd_com_parametros(['ativo_quininha' => 'N', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'S'], function () use ($sorteioId, $mod) {
            assertThrows(
                fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13),
                'Quininha não está liberada para venda.'
            );
        });
    });
});

test('dezenas: registrar recusa modalidade inativa', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        $pdo->exec("UPDATE cad_modalidade SET ativo = 'N' WHERE modalidade_id = {$mod['modalidade_id']}");
        try {
            assertThrows(
                fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13),
                'Modalidade inativa.'
            );
        } finally {
            $pdo->exec("UPDATE cad_modalidade SET ativo = 'S' WHERE modalidade_id = {$mod['modalidade_id']}");
        }
    });
});

test('dezenas: Lotinha tem cartela de 25 e modalidades de 17 a 23', function () {
    $rows = fx_pdo()->query(
        "SELECT multiplicador::int AS qtd, qtd_dezenas_grade FROM cad_modalidade
         WHERE jogo_id = 37 AND ativo = 'S' ORDER BY multiplicador"
    )->fetchAll(PDO::FETCH_ASSOC);
    assertSameValue(range(17, 23), array_map('intval', array_column($rows, 'qtd')));
    assertSameValue([25], array_values(array_unique(array_map('intval', array_column($rows, 'qtd_dezenas_grade')))));
});

test('dezenas: recusa dezena 26 na Lotinha', function () {
    bd_com_sorteio(4, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 37, 17);
        $cartela = array_merge(array_map(fn ($n) => sprintf('%02d', $n), range(1, 16)), ['26']);
        assertThrows(
            fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], $cartela, 1.00),
            'Dezena 26 fora da cartela (01 a 25)'
        );
    });
});

test('dezenas: recusa valor que arredonda para R$ 0,00', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        assertThrows(
            fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13, 0.004),
            'Valor da aposta abaixo de R$ 0,01.'
        );
    });
});

/** Roda $fn com as faixas da modalidade trocadas e devolve os valores originais. */
function bd_com_faixas(PDO $pdo, int $modalidadeId, array $faixas, callable $fn): void
{
    $antes = $pdo->query(
        "SELECT multiplicador_colocacao_01 AS a, multiplicador_colocacao_02 AS b, multiplicador_colocacao_03 AS c
         FROM cad_modalidade WHERE modalidade_id = {$modalidadeId}"
    )->fetch(PDO::FETCH_NUM);
    $upd = $pdo->prepare(
        'UPDATE cad_modalidade SET multiplicador_colocacao_01 = ?, multiplicador_colocacao_02 = ?, multiplicador_colocacao_03 = ?
         WHERE modalidade_id = ?'
    );
    $upd->execute([...$faixas, $modalidadeId]);
    try {
        $fn();
    } finally {
        $upd->execute([...$antes, $modalidadeId]);
    }
}

test('dezenas: registrar e validar recusam modalidade histórica sem faixa paga (Qtd 13 com tudo zerado)', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        bd_com_faixas($pdo, (int) $mod['modalidade_id'], [0, 0, 0], function () use ($pdo, $sorteioId, $mod) {
            assertThrows(fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13), 'Qtd Números (13) nunca ganha');

            $vendedor = fx_vendedor($pdo);
            $r = BilheteRestService::validar([
                '_auth' => ['id' => $vendedor['usuario_id']],
                'data'  => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => [[
                    'sorteio_id' => $sorteioId, 'modalidade_id' => (int) $mod['modalidade_id'], 'palpites' => BD_CARTELA_13,
                    'colocacao_inicial' => 1, 'colocacao_final' => 1, 'valor_palpite' => 2.00, 'rateado' => true,
                ]]],
            ]);
            assertSameValue(false, $r['valido']);
            assertContainsText('Qtd Números (13) nunca ganha', $r['erros'][0]['mensagem']);
        });
    });
});

test('dezenas: bilhete vendido antes continua intacto quando a modalidade passa a ser incompatível', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        $item = bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13, 1.00)['sorteios'][0];
        $antes = bd_linha_palpite($pdo, (int) $item['jb_sorteio_id']);

        bd_com_faixas($pdo, (int) $mod['modalidade_id'], [0, 0, 0], function () use ($pdo, $sorteioId, $mod, $item, $antes) {
            assertThrows(fn () => bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13), 'nunca ganha');
            // Nenhuma correção retroativa: o prêmio congelado na venda não muda.
            assertSameValue($antes, bd_linha_palpite($pdo, (int) $item['jb_sorteio_id']));
        });
    });
});

test('dezenas: quadra zerada paga os 4 acertos pelo terno (precedência real da trigger)', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        bd_com_faixas($pdo, (int) $mod['modalidade_id'], [4000, 0, 15], function () use ($pdo, $sorteioId, $mod) {
            $item = bd_registrar($sorteioId, (int) $mod['modalidade_id'], BD_CARTELA_13, 1.00)['sorteios'][0];
            // Quatro da cartela + uma fora: a 2ª faixa está zerada, então a trigger paga a 3ª.
            $pdo->prepare('UPDATE mov_sorteio SET numeros_sorteados = ? WHERE sorteio_id = ?')->execute(['01,05,09,13,02', $sorteioId]);
            $r = $pdo->query("SELECT sorteado, sorteado_colocacao, sorteado_valor FROM mov_jb_sorteio WHERE jb_sorteio_id = {$item['jb_sorteio_id']}")->fetch(PDO::FETCH_ASSOC);
            assertSameValue('S', $r['sorteado']);
            assertSameValue('03', $r['sorteado_colocacao']);
            assertSameValue(15.0, round((float) $r['sorteado_valor'], 2));
            assertTrue(CartelaDezenas::pagaComAcertos('QUI', 4, [4000, 0, 15]), 'o modelo concorda com a trigger');
        });
    });
});

test('dezenas: reduzir a maior cartela é recusado se uma aposta em aberto usa dezena fora do novo universo', function () {
    bd_com_sorteio(2, function (PDO $pdo, int $sorteioId) {
        $mod = bd_modalidade($pdo, 25, 13);
        $id = (int) $mod['modalidade_id'];
        $outras = $pdo->query("SELECT modalidade_id, qtd_dezenas_grade FROM cad_modalidade WHERE jogo_id = 25 AND modalidade_id <> {$id}")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        $chamar = function () use ($id): void {
            TTransaction::open('permission');
            try {
                // Só esta modalidade tem 80; as outras caem para 70: o universo passa de 80 a 70.
                Modalidade::validarFaixasDaBanca('QUI', 2, $id, 3, 10, [4000, 120, 15]);
            } finally {
                TTransaction::rollback();
            }
        };
        $pdo->exec("UPDATE cad_modalidade SET qtd_dezenas_grade = 70 WHERE jogo_id = 25 AND modalidade_id <> {$id}");
        try {
            $chamar(); // sem aposta em aberto: pode reduzir

            bd_registrar($sorteioId, $id, BD_CARTELA_13, 1.00); // inclui a dezena 80
            assertThrows($chamar, 'apostas em aberto');
        } finally {
            foreach ($outras as $mid => $grade) {
                $pdo->exec("UPDATE cad_modalidade SET qtd_dezenas_grade = {$grade} WHERE modalidade_id = {$mid}");
            }
        }
    });
});
