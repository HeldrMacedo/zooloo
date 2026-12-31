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
    }
    return $pdo;
}

/**
 * O banco `teste` foi populado com IDs explícitos e algumas sequências ficaram atrás do MAX(id);
 * sem isso o INSERT das fixtures colide com a PK. Só com a trava da suíte: o setval não pode concorrer com um nextval.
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
        'premiacao_maxima'      => 5,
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
    foreach (['aposta_premio', 'aposta_usuario'] as $tabela) { // aposta do site de um teste interrompido
        $pdo->prepare("DELETE FROM site.{$tabela} x USING mov_jb_sorteio js JOIN mov_sorteio ms USING (sorteio_id)
                        WHERE ms.extracao_id = ? AND js." . ($tabela === 'aposta_premio' ? 'jb_sorteio_id = x.jb_sorteio_id' : 'jb_id = x.jb_id'))->execute([$extracaoId]);
    }
    $pdo->prepare(
        'DELETE FROM mov_jb WHERE jb_id IN (
            SELECT js.jb_id FROM mov_jb_sorteio js
            JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
            WHERE ms.extracao_id = ?)'
    )->execute([$extracaoId]);
    $pdo->prepare(
        'DELETE FROM mov_bilhetinho_sorteio WHERE sorteio_id IN (SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = ?)'
    )->execute([$extracaoId]);
    foreach (['mov_sorteio', 'cfg_area_extracao', 'cfg_area_cotacao', 'cfg_extracao_descarga', 'cfg_extracao_modalidade'] as $tabela) {
        $pdo->prepare("DELETE FROM {$tabela} WHERE extracao_id = ?")->execute([$extracaoId]);
    }
    // func_trg_cad_extracao_validacao ignora em silêncio o DELETE de extração que não é JB (B39):
    // a de teste vira JB antes. As triggers seguem ligadas.
    $pdo->prepare('UPDATE cad_extracao SET filtro_banca = 1 WHERE extracao_id = ? AND filtro_banca <> 1')->execute([$extracaoId]);
    $pdo->prepare('DELETE FROM cad_extracao WHERE extracao_id = ?')->execute([$extracaoId]);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM cad_extracao WHERE extracao_id = ?');
    $stmt->execute([$extracaoId]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new RuntimeException("extração de teste {$extracaoId} não foi apagada");
    }
}

/**
 * Só uma suíte por vez no banco: a faxina de uma apagaria as fixtures da outra. A trava é da
 * conexão de fx_pdo() e cai com o processo.
 */
function fx_travar_suite(PDO $pdo): bool
{
    return (bool) $pdo->query("SELECT pg_try_advisory_lock(hashtext('zooloo-suite-integracao'))")->fetchColumn();
}

/** Tabelas com linha do próprio banco que algum teste altera e devolve no `finally`. Tabela => chave. */
const FX_ORIGINAIS = [
    'cad_coletor' => 'coletor_id', 'cad_vendedor' => 'vendedor_id', 'cad_modalidade' => 'modalidade_id',
    'cfg_coletor_area' => 'coletor_area_id', 'cfg_parametros' => 'parametros_id', 'cfg_meio_pagamento_bloqueio' => 'bloqueio_id',
];

/** Tabelas em que a linha criada pelos testes não tem nome que a identifique: sai o que não estava na cópia. */
const FX_SEM_NOME = [
    'mov_circular_leitura' => 'circular_id, usuario_id', 'cad_circular' => 'circular_id',
    'cfg_coletor_area' => 'coletor_area_id', 'cfg_parametros' => 'parametros_id', 'mov_jb' => 'jb_id', 'mov_jb_descarte' => 'vendedor_id, chave_idempotencia',
    'mov_caixa_lancamentos' => 'lancamento_id', 'mov_caixa' => 'caixa_id', 'mov_fechamento_dia' => 'fechamento_id',
    'mov_coleta_chave_excluida' => 'coletor_id, chave_idempotencia', 'mov_pix_cobranca' => 'cobranca_id', 'cfg_meio_pagamento_bloqueio' => 'bloqueio_id',
];

/** Copia essas tabelas no início da suíte. A cópia some no fim; se ficou, a execução foi interrompida. */
function fx_guardar_originais(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec('DROP SCHEMA IF EXISTS suite_originais CASCADE');
    $pdo->exec('CREATE SCHEMA suite_originais');
    foreach (array_keys(FX_ORIGINAIS + FX_SEM_NOME) as $tabela) {
        $pdo->exec("CREATE TABLE suite_originais.{$tabela} AS TABLE public.{$tabela}");
    }
    $pdo->commit();
}

/** Desfaz, pela cópia, o que a execução interrompida criou, alterou ou apagou nessas tabelas. Sem cópia, não faz nada. */
function fx_restaurar_originais(PDO $pdo): void
{
    if ($pdo->query("SELECT to_regclass('suite_originais.cfg_parametros')")->fetchColumn() === null) {
        return;
    }
    foreach (FX_SEM_NOME as $tabela => $chave) {
        $pdo->exec("DELETE FROM {$tabela} WHERE ({$chave}) NOT IN (SELECT {$chave} FROM suite_originais.{$tabela})");
    }
    $pdo->exec('UPDATE cfg_coletor_area SET ativo = false'); // uq_coletor_area_area_ativa: um vínculo ativo por área, também durante a volta
    foreach (FX_ORIGINAIS as $tabela => $pk) {
        $colunas = $pdo->query(
            "SELECT string_agg(quote_ident(attname), ', ' ORDER BY attnum) FROM pg_attribute
             WHERE attrelid = 'public.{$tabela}'::regclass AND attnum > 0 AND NOT attisdropped"
        )->fetchColumn();
        $pdo->exec(
            "INSERT INTO {$tabela} ({$colunas}) SELECT {$colunas} FROM suite_originais.{$tabela}
             ON CONFLICT ({$pk}) DO UPDATE SET ({$colunas}) = (SELECT {$colunas} FROM suite_originais.{$tabela} o WHERE o.{$pk} = EXCLUDED.{$pk})"
        );
    }
}

/**
 * Apaga o que uma execução interrompida deixou (o `finally` dos testes não rodou), pelo nome de fixture, e
 * restaura as linhas do próprio banco que ela tinha alterado.
 */
function fx_apagar_sobras(PDO $pdo): void
{
    $ids = fn (string $sql) => array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    $in = fn (array $lista) => '(' . implode(',', $lista ?: ['NULL']) . ')';

    $pdo->beginTransaction();
    try {
        $pdo->exec('DROP SCHEMA IF EXISTS relogio_teste CASCADE');
        foreach ($pdo->query("SELECT oid::regprocedure FROM pg_proc WHERE pronamespace = 'public'::regnamespace AND proname LIKE 'tst\_%'")->fetchAll(PDO::FETCH_COLUMN) as $funcao) {
            $pdo->exec("DROP FUNCTION {$funcao} CASCADE"); // com as triggers que os testes de concorrência penduram
        }
        fx_restaurar_originais($pdo); // antes: linha do banco presa a um usuário de fixture não pode sair junto
        foreach ($ids("SELECT extracao_id FROM cad_extracao WHERE descricao LIKE 'TESTE-%' OR descricao = 'INSTANTANEO-TESTE'") as $id) {
            fx_limpar_extracao($pdo, $id);
        }

        $modalidades = $in($ids("SELECT modalidade_id FROM cad_modalidade WHERE apresentacao LIKE 'TESTE %' OR apresentacao ILIKE '% INST TESTE'"));
        $pdo->exec("DELETE FROM mov_jb WHERE jb_id IN (SELECT jb_id FROM mov_jb_sorteio WHERE modalidade_id IN {$modalidades})");
        foreach (['cfg_area_cotacao', 'cfg_area_limite', 'cfg_extracao_descarga', 'cfg_extracao_modalidade', 'cfg_palpite_cotado',
                  'cfg_vendedor_mod_comissao', 'cad_modalidade'] as $tabela) {
            $pdo->exec("DELETE FROM {$tabela} WHERE modalidade_id IN {$modalidades}");
        }

        $areas = $in($ids("SELECT area_id FROM cad_area WHERE descricao ~ '^(EG|CAD-AREA|CR18-AREA)-'"));
        $usuarios = $in($ids("SELECT id FROM system_users WHERE login ~* '^(eg|cad|ds|int|ua|pa_admin|novo|hack|teste_anonimo)_'"));
        $coletores = $in($ids("SELECT coletor_id FROM cad_coletor WHERE nome LIKE 'EG %' OR nome IN ('EG-SITE', 'CAD GERENTE LIVRE') OR usuario_id IN {$usuarios}"));
        $vendedores = $in($ids(
            "SELECT vendedor_id FROM cad_vendedor
             WHERE nome LIKE 'EG %' OR nome LIKE 'TESTE-%' OR area_id IN {$areas} OR coletor_id IN {$coletores} OR usuario_id IN {$usuarios}"
        ));
        foreach (['mov_jb', 'mov_caixa_lancamentos', 'mov_caixa', 'mov_fechamento_dia', 'cfg_vendedor_mod_comissao', 'cad_terminal', 'cad_vendedor'] as $tabela) {
            $pdo->exec("DELETE FROM {$tabela} WHERE vendedor_id IN {$vendedores}");
        }
        $pdo->exec("DELETE FROM cfg_coletor_area WHERE coletor_id IN {$coletores} OR area_id IN {$areas}");
        $pdo->exec("DELETE FROM mov_coleta_chave_excluida WHERE coletor_id IN {$coletores}");
        $pdo->exec("DELETE FROM cad_coletor WHERE coletor_id IN {$coletores}");
        foreach (['cfg_area_cotacao', 'cfg_area_extracao', 'cfg_area_limite', 'cfg_vendedor_mod_comissao', 'cad_area'] as $tabela) {
            $pdo->exec("DELETE FROM {$tabela} WHERE area_id IN {$areas}");
        }
        $pdo->exec("DELETE FROM system_user_old_password WHERE system_user_id IN {$usuarios}");
        $pdo->exec("DELETE FROM system_user_group WHERE system_user_id IN {$usuarios}");
        $pdo->exec("DELETE FROM system_users WHERE id IN {$usuarios}");
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Roda $fn($acertar) com o now() e o statement_timestamp() do banco parados;
 * $acertar('2030-01-10 14:00:00') muda o instante (horário de São Paulo). Vale para o SQL e as triggers
 * das conexões abertas dentro de $fn: funções em outro schema passam na frente do pg_catalog pelo
 * search_path. O date() do PHP não muda.
 */
function fx_com_relogio(PDO $pdo, callable $fn): void
{
    $antes = getenv('PGOPTIONS');
    $acertar = function (string $instante) use ($pdo): void {
        foreach (['now', 'statement_timestamp'] as $funcao) {
            $pdo->exec(
                "CREATE OR REPLACE FUNCTION relogio_teste.{$funcao}() RETURNS timestamptz LANGUAGE sql STABLE
                 AS \$f\$ SELECT timestamp " . $pdo->quote($instante) . " AT TIME ZONE 'America/Sao_Paulo' \$f\$"
            );
        }
    };
    $pdo->exec('CREATE SCHEMA relogio_teste');
    try {
        putenv('PGOPTIONS=-c search_path=relogio_teste,pg_catalog,public');
        $fn($acertar);
    } finally {
        putenv($antes === false ? 'PGOPTIONS' : "PGOPTIONS={$antes}");
        $pdo->exec('DROP SCHEMA relogio_teste CASCADE');
    }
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

    // Junto: interrompida no meio, não deixa bilhete sem item, que fx_apagar_sobras não acharia.
    $propria = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                                 bilhete_numero, data_hora, total_bilhete, comissao_valor)
             VALUES (?, ?, ?, ?, 1, ?, 999999, now() AT TIME ZONE 'America/Sao_Paulo', 1, 0) RETURNING jb_id"
        );
        $stmt->execute([$v['area_id'], $v['coletor_id'], $terminal, (string) $sorteioId, $v['vendedor_id']]);
        $jbId = (int) $stmt->fetchColumn();

        $pdo->prepare(
            "INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade,
                                         colocao_inicial, colocao_final, valor_palpites, total_sorteio,
                                         comissao_sorteio, sorteado_valor, previsao_premio)
             VALUES (?, ?, ?, '1234', 1, 1, 1, 1, 1, 0, 0, 0)"
        )->execute([$jbId, $sorteioId, $modalidade]);
        if ($propria) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($propria) {
            $pdo->rollBack();
        }
        throw $e;
    }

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
