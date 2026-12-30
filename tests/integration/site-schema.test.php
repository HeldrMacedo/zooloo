<?php

declare(strict_types=1);

/**
 * Schema `site`: mesma estrutura e mesma apuração de `public`, e papel sem escrita na banca.
 * Falhou depois de mudar `public`? Gere uma migration nova com scripts/gerar-schema-site.php.
 */

require_once __DIR__ . '/../../scripts/gerar-schema-site.php';

/** Roda $fn com o papel do site; o que ele gravar é desfeito. */
function ss_como_site(callable $fn): void
{
    $pdo = fx_pdo();
    $pdo->beginTransaction();
    try {
        $pdo->exec('SET LOCAL ROLE zooloo_site');
        $pdo->exec('SET LOCAL search_path TO site, public');
        $fn($pdo);
    } finally {
        $pdo->rollBack();
    }
}

function ss_negado(string $sql): void
{
    ss_como_site(function (PDO $pdo) use ($sql) {
        assertThrows(fn () => $pdo->exec($sql), 'permission denied');
    });
}

test('site: colunas iguais às de public, com sequência própria', function () {
    $colunas = function (string $schema, string $tabela): array {
        $stmt = fx_pdo()->prepare(
            "SELECT a.attname, concat_ws(' ', format_type(a.atttypid, a.atttypmod), a.attnotnull,
                    CASE WHEN pg_get_expr(d.adbin, d.adrelid) NOT LIKE 'nextval%' THEN pg_get_expr(d.adbin, d.adrelid) END)
               FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
              WHERE a.attrelid = to_regclass(?) AND a.attnum > 0 AND NOT a.attisdropped"
        );
        $stmt->execute(["{$schema}.{$tabela}"]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    };
    foreach (array_keys(SITE_TABELAS) as $tabela) {
        $publico = $colunas('public', $tabela);
        assertTrue(count($publico) > 5, "public.{$tabela} existe");
        $site = $colunas('site', $tabela);
        ksort($publico);
        ksort($site);
        assertSameValue($publico, $site, $tabela);
    }
    $defaults = fx_pdo()->query(
        "SELECT pg_get_expr(adbin, adrelid) FROM pg_attrdef d JOIN pg_class c ON c.oid = d.adrelid
          WHERE c.relnamespace = 'site'::regnamespace AND pg_get_expr(adbin, adrelid) LIKE 'nextval%'"
    )->fetchAll(PDO::FETCH_COLUMN);
    assertSameValue(3, count($defaults), 'uma sequência por tabela de aposta');
    foreach ($defaults as $default) {
        assertContainsText("nextval('site.", $default);
    }
});

test('site: funções de apuração com o mesmo corpo e a mesma configuração de public', function () {
    $stmt = fx_pdo()->prepare(
        "SELECT p.proname, replace(p.prosrc, E'\\r\\n', E'\\n') AS corpo,
                (SELECT string_agg(c, ',' ORDER BY c) FROM unnest(p.proconfig) c WHERE c NOT LIKE 'search_path=%') AS config,
                array_to_string(p.proconfig, ';') LIKE '%search_path=site, public%' AS no_site
           FROM pg_proc p WHERE p.pronamespace = to_regnamespace(?) AND p.proname = ANY (?) ORDER BY 1"
    );
    $funcoes = function (string $schema) use ($stmt): array {
        $stmt->execute([$schema, '{' . implode(',', SITE_FUNCOES) . '}']);
        return $stmt->fetchAll();
    };
    $publico = $funcoes('public');
    $site = $funcoes('site');
    assertSameValue(count(SITE_FUNCOES), count($site));
    foreach ($site as $i => $funcao) {
        assertSameValue($publico[$i]['corpo'], $funcao['corpo'], $funcao['proname']);
        assertSameValue($publico[$i]['config'], $funcao['config'], $funcao['proname']);
        assertTrue($funcao['no_site'], "{$funcao['proname']} procura primeiro em site");
    }
});

test('site: a última migration gerada corresponde ao schema.sql', function () {
    $raiz = dirname(__DIR__, 2);
    $migrations = glob("{$raiz}/app/migrations/*_site_schema.sql") ?: [];
    assertTrue($migrations !== [], 'migration do schema site');
    $gerado = site_gerar_schema((string) file_get_contents("{$raiz}/docs/generated/schema.sql"));
    assertTrue($gerado === file_get_contents(end($migrations)), 'rode scripts/gerar-schema-site.php numa migration nova');
});

test('site: gerador recusa dump sem função de apuração', function () {
    assertThrows(fn () => site_gerar_schema('CREATE TABLE public.x ();'), 'schema.sql sem a função');
});

test('site: o papel não escreve em public nem lê pessoas da banca', function () {
    foreach (['mov_jb', 'mov_jb_sorteio', 'mov_jb_sort_palpite', 'mov_sorteio', 'cad_modalidade'] as $tabela) {
        ss_negado("INSERT INTO public.{$tabela} DEFAULT VALUES");
        ss_negado("DELETE FROM public.{$tabela}");
    }
    ss_negado("UPDATE public.mov_sorteio SET situacao = 'F'");
    ss_negado('CREATE TABLE public.tst_site (id int)');
    ss_negado('SELECT 1 FROM public.cad_vendedor');
    ss_negado('SELECT 1 FROM public.system_users');
    ss_negado("UPDATE site.parametro SET valor = 'S'");

    // Nenhuma tabela ou sequência de public com escrita, inclusive as que surgirem depois.
    $escrita = fx_pdo()->query(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND CASE WHEN relkind = 'S'
                THEN has_sequence_privilege('zooloo_site', oid, 'USAGE, UPDATE')
                ELSE relkind IN ('r', 'p', 'v', 'm') AND (has_table_privilege('zooloo_site', oid, 'DELETE, TRUNCATE')
                     OR has_any_column_privilege('zooloo_site', oid, 'INSERT, UPDATE')) END"
    )->fetchAll(PDO::FETCH_COLUMN);
    assertSameValue([], $escrita);
});

test('site: aposta e apuração rodam com o papel do site, sem tocar em public', function () {
    $pdo = fx_pdo();
    $modalidade = (int) $pdo->query(
        "SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
          WHERE trim(j.abreviacao) IN ('MB', 'MBP') ORDER BY 1 LIMIT 1"
    )->fetchColumn();
    $extracao = (int) $pdo->query('SELECT extracao_id FROM cad_extracao WHERE filtro_banca = 1 ORDER BY 1 LIMIT 1')->fetchColumn();
    assertTrue($modalidade > 0 && $extracao > 0, 'banco teste com Milhar Brinde e extração');
    $contar = fn () => $pdo->query(
        'SELECT (SELECT count(*) FROM public.mov_jb), (SELECT count(*) FROM public.mov_jb_sorteio), (SELECT count(*) FROM public.mov_jb_sort_palpite)'
    )->fetch(PDO::FETCH_NUM);
    $antes = $contar();

    ss_como_site(function (PDO $pdo) use ($modalidade, $extracao) {
        $pdo->exec("INSERT INTO mov_sorteio (sorteio_id, extracao_id, sorteio_numero, data_sorteio) VALUES (1, {$extracao}, 1, current_date)");
        $jb = (int) $pdo->query(
            "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, vendedor_id, bilhete_numero, total_bilhete)
             VALUES (1, 0, 0, '1', 0, 1, 1) RETURNING jb_id"
        )->fetchColumn();
        $pdo->exec(
            "INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, valor_palpites, total_sorteio, comissao_sorteio, sorteado_valor)
             VALUES ({$jb}, 1, {$modalidade}, '4827', 1, 1, 0, 0)"
        );
        assertSameValue(1, (int) $pdo->query('SELECT count(*) FROM site.mov_jb_sort_palpite')->fetchColumn(), 'palpite criado pelo trigger');
        $pdo->exec("UPDATE mov_sorteio SET situacao = 'F', numeros_sorteados = '4827,1364,9050,7788,0241'");
        assertSameValue('S', $pdo->query('SELECT sorteado FROM site.mov_jb_sorteio')->fetchColumn(), 'aposta premiada');
    });
    assertSameValue($antes, $contar());
});
