<?php

declare(strict_types=1);

/**
 * `docs/generated/schema.sql` restaura num banco vazio e fica igual ao banco `teste`. Falhou depois
 * de uma migration? Aplique-a em `applications` e `teste` e rode `scripts/exportar-schema.sh`.
 */

function sv_conectar(string $banco): PDO
{
    $cfg = require dirname(__DIR__, 2) . '/app/config/teste.php';
    return new PDO(
        "pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$banco}",
        $cfg['user'],
        $cfg['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

/** Banco descartável restaurado de `schema.sql`; apagado no fim. */
function sv_com_banco_restaurado(callable $fn): void
{
    $arquivo = dirname(__DIR__, 2) . '/docs/generated/schema.sql';
    assertTrue(is_file($arquivo), 'docs/generated/schema.sql não existe: rode scripts/exportar-schema.sh');
    $dump = (string) file_get_contents($arquivo);
    assertTrue(!str_contains($dump, '; Type: TABLE DATA;'), 'schema.sql não pode conter dados');
    // \restrict e \unrestrict são comandos do psql, não SQL.
    $sql = preg_replace('/^\\\\(un)?restrict .*$/m', '', $dump);

    $banco = 'teste_schema_' . bin2hex(random_bytes(6));
    $admin = fx_pdo();
    $admin->exec("CREATE DATABASE {$banco} TEMPLATE template0");
    try {
        sv_conectar($banco)->exec($sql);
        $fn(sv_conectar($banco)); // conexão nova: o dump zera o search_path da sessão
    } finally {
        $admin->exec("DROP DATABASE {$banco} WITH (FORCE)");
    }
}

/** @return array<string, string> objeto => definição, com CRLF virando LF (o corpo da função guarda o fim de linha de quem aplicou) */
function sv_catalogo(PDO $pdo): array
{
    $sql = <<<'SQL'
        SELECT 'funcao ' || p.oid::regprocedure AS objeto, pg_get_functiondef(p.oid) AS definicao
          FROM pg_proc p WHERE p.pronamespace = 'public'::regnamespace AND p.prokind IN ('f', 'p')
        UNION ALL
        SELECT 'trigger ' || t.tgrelid::regclass || '.' || t.tgname, t.tgenabled::text || ' ' || pg_get_triggerdef(t.oid)
          FROM pg_trigger t WHERE NOT t.tgisinternal
        UNION ALL
        SELECT 'coluna ' || c.oid::regclass || '.' || a.attname,
               concat_ws(' ', row_number() OVER (PARTITION BY c.oid ORDER BY a.attnum), format_type(a.atttypid, a.atttypmod), a.attnotnull, a.attidentity, a.attgenerated,
                         pg_get_expr(d.adbin, d.adrelid))
          FROM pg_class c
          JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
          LEFT JOIN pg_attrdef d ON d.adrelid = c.oid AND d.adnum = a.attnum
         WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'v', 'm')
        UNION ALL
        SELECT 'constraint ' || conrelid::regclass || '.' || conname, pg_get_constraintdef(oid)
          FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conrelid <> 0
        UNION ALL
        SELECT 'indice ' || indexrelid::regclass, pg_get_indexdef(indexrelid)
          FROM pg_index JOIN pg_class c ON c.oid = indexrelid WHERE c.relnamespace = 'public'::regnamespace
        UNION ALL
        SELECT 'view ' || oid::regclass, pg_get_viewdef(oid)
          FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('v', 'm')
        UNION ALL
        SELECT 'sequencia ' || seqrelid::regclass,
               concat_ws(' ', format_type(seqtypid, NULL), seqstart, seqincrement, seqmin, seqmax, seqcache, seqcycle,
                         (SELECT 'OWNED BY ' || a.attrelid::regclass || '.' || a.attname
                            FROM pg_depend d JOIN pg_attribute a ON a.attrelid = d.refobjid AND a.attnum = d.refobjsubid
                           WHERE d.classid = 'pg_class'::regclass AND d.objid = seqrelid AND d.deptype IN ('a', 'i')))
          FROM pg_sequence
        UNION ALL
        SELECT 'politica ' || polrelid::regclass || '.' || polname,
               concat_ws(' ', c.relrowsecurity, polcmd, polroles::regrole[]::text, pg_get_expr(polqual, polrelid), pg_get_expr(polwithcheck, polrelid))
          FROM pg_policy JOIN pg_class c ON c.oid = polrelid
        SQL;
    return array_map(
        fn (string $definicao) => str_replace("\r\n", "\n", $definicao),
        $pdo->query($sql)->fetchAll(PDO::FETCH_KEY_PAIR)
    );
}

test('schema versionado: restaurado em banco vazio, é igual ao banco teste', function () {
    sv_com_banco_restaurado(function (PDO $restaurado) {
        $versionado = sv_catalogo($restaurado);
        $vivo = sv_catalogo(fx_pdo());

        assertTrue(isset($vivo['trigger mov_sorteio.trg_mv_sorteio_verifica_ganhadores']), 'catálogo sem as triggers de negócio');
        $diferentes = array_keys(array_diff_assoc($versionado, $vivo) + array_diff_assoc($vivo, $versionado));
        sort($diferentes);
        assertSameValue([], $diferentes, 'schema.sql desatualizado: rode scripts/exportar-schema.sh');
    });
});

test('schema versionado: as triggers funcionam no banco restaurado', function () {
    sv_com_banco_restaurado(function (PDO $restaurado) {
        $restaurado->exec("INSERT INTO int_calculo_sorteio (calculo_id, descricao) VALUES (1, 'TESTE')"); // FK da extração
        $dias = array_fill_keys(['segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'], 'S');
        $extracaoId = fx_criar_extracao($restaurado, $dias);
        assertSameValue(7, count(fx_abertos($restaurado, $extracaoId)), 'a extração nova gera 7 sorteios abertos');
    });
});
