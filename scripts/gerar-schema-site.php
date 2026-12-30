<?php

declare(strict_types=1);

/**
 * Gera o schema `site` (aposta e apuração do site público) a partir de `public`, lido de docs/generated/schema.sql.
 * O SQL gerado é idempotente e não se edita à mão: mudou função de apuração em `public`, exporte o schema.sql,
 * gere uma migration nova e aplique as duas juntas. Coluna nova em `mov_jb*` ou `mov_sorteio` precisa também de
 * ALTER TABLE à parte: `site-schema.test.php` acusa a diferença.
 *
 * Uso: php scripts/gerar-schema-site.php > app/migrations/AAAA-MM-DD_site_schema.sql
 */

/** Tabela => chave com sequência própria. `mov_sorteio` não tem: o id é o mesmo de `public`. */
const SITE_TABELAS = [
    'mov_sorteio' => null,
    'mov_jb' => 'jb_id',
    'mov_jb_sorteio' => 'jb_sorteio_id',
    'mov_jb_sort_palpite' => 'jb_palpites_id',
];

const SITE_FUNCOES = [
    'func_trg_mv_sorteio_regular',
    'func_trg_mv_sorteio_lotinha',
    'func_trg_mv_sorteio_qui_sen',
    'func_trg_mv_jb_sorteio_atualiza_palpites',
    'func_trg_mov_jb_sorteio_previsao',
    'func_trg_mv_jb_sorteio_pagamento',
    'func_trg_mv_sorteio_numeros_sem_nulo',
];

/** Só entre tabelas do `site`: referência a `public` impediria a banca de apagar um cadastro. [tabela, coluna, alvo] */
const SITE_REFERENCIAS = [
    ['mov_jb_sorteio', 'jb_id', 'mov_jb', 'ON DELETE CASCADE'],
    ['mov_jb_sorteio', 'sorteio_id', 'mov_sorteio', ''],
    ['mov_jb_sort_palpite', 'jb_id', 'mov_jb', 'ON DELETE CASCADE'],
    ['mov_jb_sort_palpite', 'jb_sorteio_id', 'mov_jb_sorteio', 'ON DELETE CASCADE'],
    ['mov_jb_sort_palpite', 'sorteio_id', 'mov_sorteio', ''],
];

function site_gerar_schema(string $dump): string
{
    $sql = [
        '-- Gerado por scripts/gerar-schema-site.php a partir de docs/generated/schema.sql. Não editar à mão.',
        'BEGIN;',
        'CREATE SCHEMA IF NOT EXISTS site;',
    ];
    foreach (SITE_TABELAS as $tabela => $chave) {
        $sql[] = "CREATE TABLE IF NOT EXISTS site.{$tabela} (LIKE public.{$tabela} INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING INDEXES);";
        if ($chave === null) {
            $sql[] = "ALTER TABLE site.{$tabela} ALTER COLUMN sorteio_id DROP DEFAULT;";
            continue;
        }
        $sequencia = "site.{$tabela}_{$chave}_seq";
        $sql[] = "CREATE SEQUENCE IF NOT EXISTS {$sequencia} AS integer OWNED BY site.{$tabela}.{$chave};";
        $sql[] = "ALTER TABLE site.{$tabela} ALTER COLUMN {$chave} SET DEFAULT nextval('{$sequencia}'::regclass);";
    }
    foreach (SITE_REFERENCIAS as [$tabela, $coluna, $alvo, $aoApagar]) {
        $nome = "fk_site_{$tabela}_{$coluna}";
        $sql[] = "ALTER TABLE site.{$tabela} DROP CONSTRAINT IF EXISTS {$nome};";
        $sql[] = rtrim("ALTER TABLE site.{$tabela} ADD CONSTRAINT {$nome} FOREIGN KEY ({$coluna}) REFERENCES site.{$alvo} ({$coluna}) ON UPDATE CASCADE {$aoApagar}") . ';';
    }
    foreach (SITE_FUNCOES as $funcao) {
        $sql[] = site_funcao($dump, $funcao);
    }
    foreach (site_triggers($dump) as [$nome, $tabela, $definicao]) {
        $sql[] = "DROP TRIGGER IF EXISTS {$nome} ON site.{$tabela};";
        $sql[] = $definicao;
    }
    $sql[] = 'COMMIT;';
    return implode("\n\n", $sql) . "\n";
}

/** O corpo sai igual; mudam o nome e o search_path, que faz `mov_*` cair em `site` e o cadastro em `public`. */
function site_funcao(string $dump, string $funcao): string
{
    if (!preg_match('/^CREATE FUNCTION public\.' . $funcao . '\(\) RETURNS trigger\n(.*?)(AS \$\$.*?\$\$;)$/ms', $dump, $m)) {
        throw new RuntimeException("schema.sql sem a função {$funcao}");
    }
    return "CREATE OR REPLACE FUNCTION site.{$funcao}() RETURNS trigger\n"
        . rtrim($m[1]) . "\n    SET search_path TO 'site', 'public'\n    {$m[2]}";
}

/**
 * Triggers de `public` que chamam as funções copiadas. As de comissão, sorteio instantâneo, hora do bilhete e
 * reposição de sorteios abertos chamam outras funções e ficam de fora.
 *
 * @return list<array{string, string, string}> [nome, tabela, definição]
 */
function site_triggers(string $dump): array
{
    preg_match_all('/^CREATE TRIGGER (\w+) [^;]* ON public\.(\w+) [^;]*FUNCTION public\.(\w+)\(\);$/m', $dump, $todas, PREG_SET_ORDER);
    $triggers = [];
    foreach ($todas as [$definicao, $nome, $tabela, $funcao]) {
        if (in_array($funcao, SITE_FUNCOES, true) && array_key_exists($tabela, SITE_TABELAS)) {
            $triggers[] = [$nome, $tabela, str_replace([' ON public.', 'FUNCTION public.'], [' ON site.', 'FUNCTION site.'], $definicao)];
        }
    }
    if (count($triggers) !== count(SITE_FUNCOES)) {
        throw new RuntimeException('Esperado um trigger por função de apuração; achados ' . count($triggers));
    }
    return $triggers;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    echo site_gerar_schema((string) file_get_contents(dirname(__DIR__) . '/docs/generated/schema.sql'));
}
