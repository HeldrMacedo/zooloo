<?php

declare(strict_types=1);

/**
 * Helpers dos testes de integração. Sempre no banco `teste` (app/config/teste.php),
 * em autocommit: cada teste cria os próprios dados e limpa no `finally`.
 */

function fx_pdo(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $cfg = require dirname(__DIR__, 2) . '/app/config/teste.php';
        if (($cfg['name'] ?? '') !== 'teste') {
            throw new RuntimeException('fx_pdo só conecta no banco teste');
        }
        $pdo = new PDO(
            "pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']}",
            $cfg['user'],
            $cfg['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        fx_sincronizar_sequencias($pdo);
    }
    return $pdo;
}

/**
 * O banco `teste` foi populado com IDs explícitos e algumas sequências ficaram atrás do MAX(id);
 * sem isso o INSERT das fixtures colide com a PK.
 */
function fx_sincronizar_sequencias(PDO $pdo): void
{
    $tabelas = [
        'cad_extracao' => 'extracao_id',
        'cfg_area_extracao' => 'area_extracao_id',
        'mov_sorteio' => 'sorteio_id',
        'mov_jb' => 'jb_id',
        'mov_jb_sorteio' => 'jb_sorteio_id',
        'mov_jb_sort_palpite' => 'jb_palpites_id',
    ];
    foreach ($tabelas as $tabela => $pk) {
        $pdo->query(
            "SELECT setval(pg_get_serial_sequence('{$tabela}', '{$pk}'),
                           GREATEST((SELECT COALESCE(MAX({$pk}), 0) FROM {$tabela}),
                                    (SELECT last_value FROM " . "{$tabela}_{$pk}_seq), 1))"
        );
    }
}

/** Hoje em America/Sao_Paulo, `Y-m-d`. */
function fx_hoje(int $deslocamentoDias = 0): string
{
    $d = new DateTime('now', new DateTimeZone('America/Sao_Paulo'));
    if ($deslocamentoDias !== 0) {
        $d->modify(sprintf('%+d day', $deslocamentoDias));
    }
    return $d->format('Y-m-d');
}

/** @return array{usuario_id:int, area_id:int, vendedor_id:int, coletor_id:int} */
function fx_vendedor(PDO $pdo): array
{
    $row = $pdo->query(
        "SELECT usuario_id, area_id, vendedor_id, coletor_id
         FROM cad_vendedor WHERE ativo = 'S' ORDER BY vendedor_id LIMIT 1"
    )->fetch();
    if (!$row) {
        throw new RuntimeException('banco teste sem cad_vendedor ativo');
    }
    return array_map('intval', $row);
}

/** Cria extração de teste (sem dias marcados por padrão). Devolve extracao_id. */
function fx_criar_extracao(PDO $pdo, array $campos = []): int
{
    $dados = array_merge([
        'filtro_banca'          => 1,
        'descricao'             => 'TESTE-INT-' . uniqid(),
        'hora_limite'           => '23:59:59',
        'segunda'               => 'N',
        'terca'                 => 'N',
        'quarta'                => 'N',
        'quinta'                => 'N',
        'sexta'                 => 'N',
        'sabado'                => 'N',
        'domingo'               => 'N',
        'premiacao_maxima'      => 1,
        'ultimo_sorteio_numero' => 0,
        'ativo'                 => 'S',
        'extracao_instantanea'  => 'N',
        'dia_sorteio_inicial'   => fx_hoje(),
    ], $campos);

    $colunas = array_keys($dados);
    $sql = sprintf(
        'INSERT INTO cad_extracao (%s) VALUES (%s) RETURNING extracao_id',
        implode(', ', $colunas),
        implode(', ', array_map(fn ($c) => ':' . $c, $colunas))
    );
    $stmt = $pdo->prepare($sql);
    $stmt->execute($dados);
    return (int) $stmt->fetchColumn();
}

function fx_vincular_area(PDO $pdo, int $extracaoId, int $areaId, bool $ativo = true): void
{
    $stmt = $pdo->prepare('INSERT INTO cfg_area_extracao (area_id, extracao_id, ativo) VALUES (?, ?, ?)');
    $stmt->execute([$areaId, $extracaoId, $ativo ? 'true' : 'false']);
}

/** Remove a extração de teste e tudo que depende dela. */
function fx_limpar_extracao(PDO $pdo, int $extracaoId): void
{
    $pdo->prepare(
        'DELETE FROM mov_jb WHERE jb_id IN (
            SELECT js.jb_id FROM mov_jb_sorteio js
            JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
            WHERE ms.extracao_id = ?)'
    )->execute([$extracaoId]);
    $pdo->prepare(
        'DELETE FROM mov_bilhetinho_sorteio WHERE sorteio_id IN (SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = ?)'
    )->execute([$extracaoId]);
    $pdo->prepare('DELETE FROM mov_sorteio WHERE extracao_id = ?')->execute([$extracaoId]);
    $pdo->prepare('DELETE FROM cfg_area_extracao WHERE extracao_id = ?')->execute([$extracaoId]);
    $pdo->prepare('DELETE FROM cad_extracao WHERE extracao_id = ?')->execute([$extracaoId]);
}

/** Sorteios abertos da extração, por data. */
function fx_abertos(PDO $pdo, int $extracaoId): array
{
    $stmt = $pdo->prepare(
        "SELECT sorteio_id, data_sorteio::text AS data_sorteio, sorteio_numero, hora_sorteio::text AS hora_sorteio
         FROM mov_sorteio WHERE extracao_id = ? AND situacao = 'A'
         ORDER BY data_sorteio, sorteio_numero"
    );
    $stmt->execute([$extracaoId]);
    return $stmt->fetchAll();
}

/** Registra uma aposta mínima (Milhar Brinde/MBP) no sorteio. Devolve jb_id. */
function fx_aposta(PDO $pdo, int $sorteioId): int
{
    $v = fx_vendedor($pdo);
    $terminal = (int) $pdo->query('SELECT terminal_id FROM cad_terminal ORDER BY terminal_id LIMIT 1')->fetchColumn();
    $modalidade = (int) $pdo->query(
        "SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
         WHERE trim(j.abreviacao) IN ('MB', 'MBP') ORDER BY m.modalidade_id LIMIT 1"
    )->fetchColumn();
    if (!$terminal || !$modalidade) {
        throw new RuntimeException('banco teste sem cad_terminal ou modalidade Milhar Brinde');
    }

    $stmt = $pdo->prepare(
        "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                             bilhete_numero, data_hora, total_bilhete, comissao_valor)
         VALUES (?, ?, ?, ?, 1, ?, 999999, now(), 1, 0) RETURNING jb_id"
    );
    $stmt->execute([$v['area_id'], $v['coletor_id'], $terminal, (string) $sorteioId, $v['vendedor_id']]);
    $jbId = (int) $stmt->fetchColumn();

    $pdo->prepare(
        "INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade,
                                     colocao_inicial, colocao_final, valor_palpites, total_sorteio,
                                     comissao_sorteio, sorteado_valor, previsao_premio)
         VALUES (?, ?, ?, '1234', 1, 1, 1, 1, 1, 0, 0, 0)"
    )->execute([$jbId, $sorteioId, $modalidade]);

    return $jbId;
}

/** Encerra o sorteio como o lançamento de resultado faz (situacao A -> F). */
function fx_encerrar(PDO $pdo, int $sorteioId): void
{
    $pdo->prepare(
        "UPDATE mov_sorteio SET situacao = 'F', numeros_sorteados = '1111,2222,3333,4444,5555' WHERE sorteio_id = ?"
    )->execute([$sorteioId]);
}

/** Dia da semana (0 = domingo ... 6 = sábado) de uma data Y-m-d. */
function fx_dow(string $data): int
{
    return (int) (new DateTime($data))->format('w');
}
