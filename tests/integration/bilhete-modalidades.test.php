<?php

declare(strict_types=1);

/**
 * Teste ponta a ponta das modalidades de Jogo do Bicho (simples, duque/terno,
 * invertidas, combinadas, palpites cotados e jogos sem apuração) contra o banco `teste`
 * e suas triggers.
 */

function bm_sync_seq(PDO $pdo, string $tabela, string $pk): void
{
    $pdo->query(
        "SELECT setval(pg_get_serial_sequence('{$tabela}', '{$pk}'),
                       GREATEST((SELECT COALESCE(MAX({$pk}), 0) FROM {$tabela}), 1))"
    );
}

/**
 * Garante cad_modalidade para cada sigla em $siglas no banco `teste`.
 * Devolve [sigla => modalidade_id, criadas => int[]].
 */
function bm_garantir_modalidades(PDO $pdo, array $siglas): array
{
    bm_sync_seq($pdo, 'cad_modalidade', 'modalidade_id');

    $mapa = [];
    $criadas = [];
    $ordem = 100;

    $stmtBusca = $pdo->prepare(
        "SELECT m.modalidade_id
         FROM cad_modalidade m
         JOIN int_jogo j ON j.jogo_id = m.jogo_id
         WHERE TRIM(j.abreviacao) = ? AND j.filtro_banca = 1
         ORDER BY m.modalidade_id LIMIT 1"
    );
    $stmtJogo = $pdo->prepare(
        "SELECT jogo_id, descricao FROM int_jogo
         WHERE TRIM(abreviacao) = ? AND filtro_banca = 1
         ORDER BY jogo_id LIMIT 1"
    );
    $stmtInsere = $pdo->prepare(
        "INSERT INTO cad_modalidade (jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo)
         VALUES (?, ?, ?, 100.00, 0, 0, 0, 'S')
         RETURNING modalidade_id"
    );

    foreach ($siglas as $sigla) {
        $stmtBusca->execute([$sigla]);
        $id = $stmtBusca->fetchColumn();
        if ($id !== false) {
            $mapa[$sigla] = (int) $id;
            continue;
        }

        $stmtJogo->execute([$sigla]);
        $jogo = $stmtJogo->fetch(PDO::FETCH_ASSOC);
        if (!$jogo) {
            throw new RuntimeException("int_jogo sem sigla {$sigla}");
        }

        $stmtInsere->execute([(int) $jogo['jogo_id'], $ordem++, 'TESTE ' . $jogo['descricao']]);
        $novoId = (int) $stmtInsere->fetchColumn();
        $mapa[$sigla] = $novoId;
        $criadas[] = $novoId;
    }

    return ['mapa' => $mapa, 'criadas' => $criadas];
}

function bm_terminal(PDO $pdo, array $vendedor): int
{
    $terminalId = (int) $pdo->query(
        "SELECT terminal_id FROM cad_terminal
         WHERE ativo = 'S' AND (vendedor_id = {$vendedor['vendedor_id']} OR multi_usuario = 'S')
         ORDER BY terminal_id LIMIT 1"
    )->fetchColumn();
    assertTrue($terminalId > 0, 'banco teste sem cad_terminal ativo para o vendedor de fixture');
    return $terminalId;
}

function bm_abrir_sorteio(PDO $pdo, array $vendedor, array $campos = []): array
{
    $extracaoId = fx_criar_extracao($pdo, $campos + [
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S',
        'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
        'hora_limite' => '23:59:59',
    ]);
    fx_vincular_area($pdo, $extracaoId, $vendedor['area_id']);
    $sorteioId = (int) $pdo->query(
        "SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = {$extracaoId} AND situacao = 'A' ORDER BY data_sorteio LIMIT 1"
    )->fetchColumn();
    return [$extracaoId, $sorteioId];
}

function bm_remover_modalidades(PDO $pdo, array $ids): void
{
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM cad_modalidade WHERE modalidade_id IN ({$in})");
    }
}

function bm_inserir_cotado(PDO $pdo, int $modalidadeId, string $palpite, float $cotacao, string $ativo = 'S'): int
{
    bm_sync_seq($pdo, 'cfg_palpite_cotado', 'palpite_cotado_id');
    $ins = $pdo->prepare(
        "INSERT INTO cfg_palpite_cotado (modalidade_id, palpite, cotacao, ativo)
         VALUES (?, ?, ?, ?) RETURNING palpite_cotado_id"
    );
    $ins->execute([$modalidadeId, $palpite, $cotacao, $ativo]);
    return (int) $ins->fetchColumn();
}

function bm_remover_cotados(PDO $pdo, array $ids): void
{
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM cfg_palpite_cotado WHERE palpite_cotado_id IN ({$in})");
    }
}

function bm_jogo(int $sorteioId, int $modalidadeId, array $palpites, int $ini, int $fim, float $valor, bool $rateado): array
{
    return [
        'sorteio_id'        => $sorteioId,
        'modalidade_id'     => $modalidadeId,
        'palpites'          => $palpites,
        'colocacao_inicial' => $ini,
        'colocacao_final'   => $fim,
        'valor_palpite'     => $valor,
        'rateado'           => $rateado,
    ];
}

test('modalidades: listar expõe palpites_cotados ativos e, nos compostos, os da Milhar/Centena', function () {
    $pdo = fx_pdo();
    $mods = ['mapa' => [], 'criadas' => []];
    $cotadoIds = [];

    try {
        $mods = bm_garantir_modalidades($pdo, ['M', 'C', 'MC', 'MI']);
        $m = $mods['mapa'];

        $cotadoIds[] = bm_inserir_cotado($pdo, $m['M'], '8765', 50.00);
        $cotadoIds[] = bm_inserir_cotado($pdo, $m['M'], '4320', 30.00, 'N');
        $cotadoIds[] = bm_inserir_cotado($pdo, $m['C'], '765', 40.00);
        // Cadastrado na própria composta: a trigger ignora, então listar não devolve.
        $cotadoIds[] = bm_inserir_cotado($pdo, $m['MC'], '1111', 10.00);

        $lista = ModalidadeRestService::listar(['data' => ['filtro_banca' => 1]]);
        $porId = array_column($lista, 'palpites_cotados', 'modalidade_id');

        assertSameValue([['palpite' => '8765', 'cotacao' => 50.0, 'componente' => 'M']], $porId[$m['M']]);
        assertSameValue([
            ['palpite' => '8765', 'cotacao' => 50.0, 'componente' => 'M'],
            ['palpite' => '765', 'cotacao' => 40.0, 'componente' => 'C'],
        ], $porId[$m['MC']]);
        assertSameValue([['palpite' => '8765', 'cotacao' => 50.0, 'componente' => 'M']], $porId[$m['MI']]);
    } finally {
        bm_remover_cotados($pdo, $cotadoIds);
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});

test('bilhete: cotação da Milhar reduz o prêmio na própria Milhar e nas linhas expandidas de MC e MI', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $terminalId = bm_terminal($pdo, $vendedor);
    $mods = ['mapa' => [], 'criadas' => []];
    $cotadoIds = [];
    $extracaoId = 0;

    try {
        $mods = bm_garantir_modalidades($pdo, ['M', 'C', 'MC', 'MI']);
        $m = $mods['mapa'];
        $cotadoIds[] = bm_inserir_cotado($pdo, $m['M'], '8765', 50.00);
        $cotadoIds[] = bm_inserir_cotado($pdo, $m['MC'], '1111', 10.00);
        [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, $vendedor);

        $detalhe = BilheteRestService::registrar([
            '_auth' => ['id' => $vendedor['usuario_id']],
            'data'  => ['terminal_id' => $terminalId, 'jogos' => [
                bm_jogo($sorteioId, $m['M'], ['8765', '1234'], 1, 1, 1.00, false),
                bm_jogo($sorteioId, $m['MC'], ['8765', '1111'], 1, 1, 1.00, false),
                bm_jogo($sorteioId, $m['MI'], ['5678'], 1, 1, 24.00, true),
            ]],
        ]);
        $jbSorteio = array_column($detalhe['sorteios'], 'jb_sorteio_id', 'modalidade_id');

        $premio = $pdo->prepare(
            'SELECT premio_colocacao_01 FROM mov_jb_sort_palpite
             WHERE jb_sorteio_id = ? AND modalidade_id = ? AND palpite = ?'
        );
        $valor = function (int $jbSorteioId, int $modalidadeId, string $palpite) use ($premio): float {
            $premio->execute([$jbSorteioId, $modalidadeId, $palpite]);
            return round((float) $premio->fetchColumn(), 2);
        };

        // Cada item compara o palpite cotado com um não cotado do mesmo item (mesmo valor por linha).
        $metade = function (int $modalidadeId, string $cotado, string $referencia) use ($valor, $jbSorteio, $m): void {
            $normal = $valor($jbSorteio[$modalidadeId], $m['M'], $referencia);
            assertTrue($normal > 0, "prêmio de referência {$referencia} deveria ser positivo");
            assertSameValue(round($normal / 2, 2), $valor($jbSorteio[$modalidadeId], $m['M'], $cotado));
        };

        $metade($m['M'], '8765', '1234');
        // MC grava as linhas com o modalidade_id da Milhar: a cotação da Milhar vale; a da MC (1111) não.
        $metade($m['MC'], '8765', '1111');
        // MI 5678 gera a permutação 8765; 5678 não é cotado.
        $metade($m['MI'], '8765', '5678');
    } finally {
        if ($extracaoId) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
        bm_remover_cotados($pdo, $cotadoIds);
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});

test('bilhete: compostos usam a Milhar base de menor id mesmo com duas Milhares cadastradas', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $terminalId = bm_terminal($pdo, $vendedor);
    $mods = ['mapa' => [], 'criadas' => []];
    $extraId = 0;
    $cotadoIds = [];
    $extracaoId = 0;

    try {
        // MC também expande a centena: precisa da Centena base.
        $mods = bm_garantir_modalidades($pdo, ['M', 'C', 'MC']);
        $m = $mods['mapa'];
        $baseId = (int) $pdo->query('SELECT MIN(modalidade_id) FROM cad_modalidade WHERE jogo_id = 2')->fetchColumn();

        // Segunda Milhar com multiplicador diferente e cotado próprio: não pode ser a base.
        $ins = $pdo->prepare(
            "INSERT INTO cad_modalidade (jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo)
             VALUES (2, 199, 'TESTE MILHAR EXTRA', 1.00, 0, 0, 0, 'S') RETURNING modalidade_id"
        );
        $ins->execute();
        $extraId = (int) $ins->fetchColumn();
        $cotadoIds[] = bm_inserir_cotado($pdo, $extraId, '8765', 10.00);
        [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, $vendedor);

        $lista = ModalidadeRestService::listar(['data' => ['filtro_banca' => 1]]);
        $porId = array_column($lista, 'palpites_cotados', 'modalidade_id');
        assertSameValue([], $porId[$m['MC']]);

        $detalhe = BilheteRestService::registrar([
            '_auth' => ['id' => $vendedor['usuario_id']],
            'data'  => ['terminal_id' => $terminalId, 'jogos' => [
                bm_jogo($sorteioId, $m['MC'], ['8765', '1234'], 1, 1, 1.00, false),
            ]],
        ]);
        $jbSorteioId = (int) $detalhe['sorteios'][0]['jb_sorteio_id'];

        $linhas = $pdo->prepare(
            "SELECT modalidade_id, palpite, premio_colocacao_01 FROM mov_jb_sort_palpite
             WHERE jb_sorteio_id = ? AND char_length(palpite) = 4 ORDER BY palpite"
        );
        $linhas->execute([$jbSorteioId]);
        $rows = $linhas->fetchAll(PDO::FETCH_ASSOC);

        assertSameValue([$baseId, $baseId], array_map('intval', array_column($rows, 'modalidade_id')));
        // Cotado da Milhar extra não vale: os dois palpites têm o mesmo prêmio.
        assertSameValue((float) $rows[0]['premio_colocacao_01'], (float) $rows[1]['premio_colocacao_01']);
    } finally {
        if ($extracaoId) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
        bm_remover_cotados($pdo, $cotadoIds);
        bm_remover_modalidades($pdo, array_merge($mods['criadas'], $extraId ? [$extraId] : []));
    }
});

test('bilhete: registrar recusa PS sem sufixo e DDCOMB (sem apuração no sorteio)', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $terminalId = bm_terminal($pdo, $vendedor);
    $mods = ['mapa' => [], 'criadas' => []];
    $extracaoId = 0;

    try {
        $mods = bm_garantir_modalidades($pdo, ['PS', 'DDCOMB']);
        [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, $vendedor);

        foreach (['PS' => '05x12', 'DDCOMB' => '12x34'] as $sigla => $palpite) {
            assertThrows(fn () => BilheteRestService::registrar([
                '_auth' => ['id' => $vendedor['usuario_id']],
                'data'  => ['terminal_id' => $terminalId, 'jogos' => [
                    bm_jogo($sorteioId, $mods['mapa'][$sigla], [$palpite], 1, 5, 1.00, false),
                ]],
            ]), "Modalidade {$sigla} não pode ser vendida");
        }
    } finally {
        if ($extracaoId) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});

test('bilhete: registrar e detalhe cobrem todas as modalidades JB com triggers reais', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $terminalId = bm_terminal($pdo, $vendedor);
    $mods = ['mapa' => [], 'criadas' => []];
    $extracaoId = 0;

    try {
        $siglas = ['M', 'C', 'D', 'G', 'MC', 'MI', 'CI', 'MCI', 'DG1/5', 'TG1/5', 'DD', 'TD', 'GCOMB', 'DD3Li', 'MBP'];
        $mods = bm_garantir_modalidades($pdo, $siglas);
        $mapa = $mods['mapa'];
        [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, $vendedor);
        $casos = [
            ['sigla' => 'M',     'palpites' => ['1234', '5678'],    'ini' => 1, 'fim' => 5, 'valor' => 1.00,  'rateado' => true,  'total' => 2.00,  'vp' => 0.20, 'linhas' => 2],
            ['sigla' => 'C',     'palpites' => ['345'],             'ini' => 1, 'fim' => 1, 'valor' => 2.00,  'rateado' => false, 'total' => 2.00,  'vp' => 2.00, 'linhas' => 1],
            ['sigla' => 'D',     'palpites' => ['57'],              'ini' => 1, 'fim' => 5, 'valor' => 1.00,  'rateado' => false, 'total' => 5.00,  'vp' => 1.00, 'linhas' => 1],
            ['sigla' => 'G',     'palpites' => ['09'],              'ini' => 1, 'fim' => 1, 'valor' => 3.00,  'rateado' => true,  'total' => 3.00,  'vp' => 3.00, 'linhas' => 1],
            ['sigla' => 'MC',    'palpites' => ['6688', '8866'],    'ini' => 1, 'fim' => 5, 'valor' => 1.00,  'rateado' => true,  'total' => 2.00,  'vp' => 0.10, 'linhas' => 4],
            ['sigla' => 'MI',    'palpites' => ['8604'],            'ini' => 1, 'fim' => 1, 'valor' => 10.00, 'rateado' => true,  'total' => 10.00, 'vp' => 0.42, 'linhas' => 24],
            ['sigla' => 'CI',    'palpites' => ['123'],             'ini' => 1, 'fim' => 1, 'valor' => 6.00,  'rateado' => true,  'total' => 6.00,  'vp' => 1.00, 'linhas' => 6],
            ['sigla' => 'MCI',   'palpites' => ['9378'],            'ini' => 1, 'fim' => 5, 'valor' => 24.00, 'rateado' => true,  'total' => 24.00, 'vp' => 0.10, 'linhas' => 48],
            ['sigla' => 'DG1/5', 'palpites' => ['05x12', '01x02'],  'ini' => 1, 'fim' => 5, 'valor' => 2.00,  'rateado' => false, 'total' => 4.00,  'vp' => 2.00, 'linhas' => 2],
            ['sigla' => 'TG1/5', 'palpites' => ['06x22x10'],        'ini' => 1, 'fim' => 5, 'valor' => 1.00,  'rateado' => false, 'total' => 1.00,  'vp' => 1.00, 'linhas' => 1],
            ['sigla' => 'DD',    'palpites' => ['76x81'],           'ini' => 1, 'fim' => 5, 'valor' => 2.00,  'rateado' => false, 'total' => 2.00,  'vp' => 2.00, 'linhas' => 1],
            ['sigla' => 'TD',    'palpites' => ['00x47x59'],        'ini' => 1, 'fim' => 5, 'valor' => 1.50,  'rateado' => false, 'total' => 1.50,  'vp' => 1.50, 'linhas' => 1],
            ['sigla' => 'GCOMB', 'palpites' => ['01x01'],           'ini' => 1, 'fim' => 5, 'valor' => 1.00,  'rateado' => true,  'total' => 1.00,  'vp' => 0.20, 'linhas' => 1],
            ['sigla' => 'DD3Li', 'palpites' => ['12x34'],           'ini' => 1, 'fim' => 5, 'valor' => 1.00,  'rateado' => false, 'total' => 5.00,  'vp' => 1.00, 'linhas' => 1],
            ['sigla' => 'MBP',   'palpites' => ['4321'],            'ini' => 1, 'fim' => 1, 'valor' => 1.00,  'rateado' => false, 'total' => 1.00,  'vp' => 1.00, 'linhas' => 1],
        ];

        $jogos = array_map(
            fn ($c) => bm_jogo($sorteioId, $mapa[$c['sigla']], $c['palpites'], $c['ini'], $c['fim'], $c['valor'], $c['rateado']),
            $casos
        );

        $detalhe = BilheteRestService::registrar([
            '_auth' => ['id' => $vendedor['usuario_id']],
            'data'  => ['terminal_id' => $terminalId, 'jogos' => $jogos],
        ]);

        $esperadoTotal = array_sum(array_column($casos, 'total'));
        assertSameValue(round($esperadoTotal, 2), round((float) $detalhe['total_bilhete'], 2));
        assertSameValue(count($casos), count($detalhe['sorteios']));

        $porModId = [];
        foreach ($detalhe['sorteios'] as $item) {
            $porModId[$item['modalidade_id']] = $item;
        }

        $stmtLinhas = $pdo->prepare('SELECT COUNT(*) FROM mov_jb_sort_palpite WHERE jb_sorteio_id = ?');
        foreach ($casos as $c) {
            $mid = $mapa[$c['sigla']];
            $item = $porModId[$mid] ?? null;
            assertTrue($item !== null, "item {$c['sigla']} ausente no detalhe");
            assertSameValue($c['sigla'], $item['modalidade_sigla']);
            assertSameValue($c['palpites'], $item['palpites']);
            assertSameValue($c['total'], round((float) $item['total_sorteio'], 2));
            assertSameValue($c['vp'], round((float) $item['valor_palpites'], 2));

            $stmtLinhas->execute([$item['jb_sorteio_id']]);
            assertSameValue($c['linhas'], (int) $stmtLinhas->fetchColumn());
        }
    } finally {
        if ($extracaoId) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});

test('bilhete: registrar recusa modalidade JB inativa', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $terminalId = bm_terminal($pdo, $vendedor);
    $mods = ['mapa' => [], 'criadas' => []];
    $extracaoId = 0;

    try {
        $mods = bm_garantir_modalidades($pdo, ['G']);
        $pdo->exec("UPDATE cad_modalidade SET ativo = 'N' WHERE modalidade_id = {$mods['mapa']['G']}");
        [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, $vendedor);
        assertThrows(fn () => BilheteRestService::registrar([
            '_auth' => ['id' => $vendedor['usuario_id']],
            'data'  => ['terminal_id' => $terminalId, 'jogos' => [
                bm_jogo($sorteioId, $mods['mapa']['G'], ['09'], 1, 1, 1.00, true),
            ]],
        ]), 'Modalidade inativa.');
    } finally {
        if (isset($mods['mapa']['G'])) {
            $pdo->exec("UPDATE cad_modalidade SET ativo = 'S' WHERE modalidade_id = {$mods['mapa']['G']}");
        }
        if ($extracaoId) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});
