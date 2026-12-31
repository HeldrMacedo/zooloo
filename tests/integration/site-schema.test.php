<?php

declare(strict_types=1);

/** Papel `zooloo_site`: na banca, só lê cadastro e só alcança bilhete do vendedor SITE; e o cadastro SITE da migration. */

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

test('site: o papel só grava bilhete na banca, e não lê pessoas', function () {
    foreach (['mov_sorteio', 'cad_modalidade', 'cfg_vendedor_mod_comissao'] as $tabela) {
        ss_negado("INSERT INTO public.{$tabela} DEFAULT VALUES");
        ss_negado("DELETE FROM public.{$tabela}");
    }
    foreach (['mov_jb', 'mov_jb_sorteio', 'mov_jb_sort_palpite'] as $tabela) {
        ss_negado("DELETE FROM public.{$tabela}");
    }
    ss_negado('UPDATE public.mov_jb SET vendedor_id = 1');
    ss_negado('UPDATE public.mov_jb SET total_bilhete = 1');
    ss_negado('UPDATE public.mov_jb_sorteio SET sorteado_valor = 1');
    ss_negado("UPDATE public.mov_sorteio SET situacao = 'F'");
    ss_negado('CREATE TABLE public.tst_site (id int)');
    ss_negado('SELECT 1 FROM public.cad_vendedor');
    ss_negado('SELECT 1 FROM public.system_users');
    ss_negado("UPDATE site.parametro SET valor = 'S'");

    // Só as três tabelas do bilhete e as sequências delas, inclusive entre as que surgirem depois.
    $escrita = fx_pdo()->query(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND CASE WHEN relkind = 'S'
                THEN has_sequence_privilege('zooloo_site', oid, 'USAGE, UPDATE')
                ELSE relkind IN ('r', 'p', 'v', 'm') AND (has_table_privilege('zooloo_site', oid, 'DELETE, TRUNCATE')
                     OR has_any_column_privilege('zooloo_site', oid, 'INSERT, UPDATE')) END ORDER BY 1"
    )->fetchAll(PDO::FETCH_COLUMN);
    assertSameValue(['mov_jb', 'mov_jb_jb_id_seq', 'mov_jb_sort_palpite', 'mov_jb_sort_palpite_jb_palpites_id_seq', 'mov_jb_sorteio', 'mov_jb_sorteio_jb_sorteio_id_seq'], $escrita);
});

test('site: bilhete de outro vendedor não é lido, alterado nem criado pelo papel do site', function () {
    $pdo = fx_pdo();
    $extracao = fx_criar_extracao($pdo, ['segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S', 'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S']);
    try {
        $sorteio = (int) fx_abertos($pdo, $extracao)[0]['sorteio_id'];
        $jb = fx_aposta($pdo, $sorteio);
        $v = fx_vendedor($pdo);
        $item = (int) $pdo->query("SELECT jb_sorteio_id FROM mov_jb_sorteio WHERE jb_id = {$jb}")->fetchColumn();
        ss_como_site(function (PDO $c) use ($jb, $v, $sorteio, $item) {
            foreach (['mov_jb', 'mov_jb_sorteio', 'mov_jb_sort_palpite'] as $tabela) {
                assertSameValue(0, (int) $c->query("SELECT count(*) FROM public.{$tabela} WHERE jb_id = {$jb}")->fetchColumn(), $tabela);
            }
            assertSameValue(0, $c->exec("UPDATE public.mov_jb SET cancelado = 'S' WHERE jb_id = {$jb}"));
            assertSameValue(0, $c->exec("UPDATE public.mov_jb_sorteio SET sorteado_pago = 'S' WHERE jb_id = {$jb}"));
            assertSameValue(0, $c->exec("UPDATE public.mov_jb_sort_palpite SET premio_colocacao_01 = 1 WHERE jb_id = {$jb}"));
            $tentar = function (string $sql, string $erro = 'SQLSTATE[42501]') use ($c): void {
                $c->exec('SAVEPOINT s');
                assertThrows(fn () => $c->exec($sql), $erro);
                $c->exec('ROLLBACK TO SAVEPOINT s');
            };
            $inserir = fn (int $vendedor, string $meio) => "INSERT INTO public.mov_jb (area_id, coletor_id, terminal_id, vendedor_id, bilhete_numero, sorteios_ids, total_bilhete, meio_pagamento)
                SELECT {$v['area_id']}, {$v['coletor_id']}, terminal_id, {$vendedor}, 1, '1', 1, '{$meio}' FROM site.vendedor()";
            // Palpite preso a um bilhete do site e ao item de outro vendedor: a apuração soma pelo item.
            $c->exec('SAVEPOINT bilhete');
            $meu = (int) $c->query("INSERT INTO public.mov_jb (area_id, coletor_id, terminal_id, vendedor_id, bilhete_numero, sorteios_ids, total_bilhete, meio_pagamento)
                SELECT area_id, coletor_id, terminal_id, vendedor_id, 1, '1', 1, 'SALDO' FROM site.vendedor() RETURNING jb_id")->fetchColumn();
            $tentar("INSERT INTO public.mov_jb_sort_palpite (jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite)
                     SELECT {$item}, {$meu}, {$sorteio}, min(modalidade_id), '1234', 1 FROM public.cad_modalidade", 'row-level security');
            // Prêmio nascido como pago por um vendedor sairia do caixa dele.
            $tentar("INSERT INTO public.mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, valor_palpites, total_sorteio, comissao_sorteio, sorteado_valor, pago_usuario_id)
                     SELECT {$meu}, {$sorteio}, min(modalidade_id), '1234', 1, 1, 0, 0, 1 FROM public.cad_modalidade", 'permission denied for table mov_jb_sorteio');
            $c->exec('ROLLBACK TO SAVEPOINT bilhete');
            // Dono e prêmio só em bilhete do site; venda só com a área, o gerente e o terminal SITE.
            $tentar("INSERT INTO site.aposta_usuario (jb_id, usuario_id, chave, pedido, lancamento_id) VALUES ({$jb}, 1, 'x', 'x', 1)", 'row-level security');
            $tentar("INSERT INTO site.aposta_premio (jb_sorteio_id, usuario_id, lancamento_id, premio_centavos) VALUES ({$item}, 1, 1, 1)", 'row-level security');
            $tentar(str_replace("SELECT {$v['area_id']}, {$v['coletor_id']}, terminal_id", "SELECT {$v['area_id']}, coletor_id, terminal_id", $inserir((int) $c->query('SELECT vendedor_id FROM site.vendedor()')->fetchColumn(), 'SALDO')), 'site_cadastro');
            $tentar($inserir($v['vendedor_id'], 'SALDO'), 'row-level security');
            $tentar($inserir((int) $c->query('SELECT vendedor_id FROM site.vendedor()')->fetchColumn(), 'DINHEIRO'));
            $tentar("INSERT INTO public.mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, valor_palpites, total_sorteio, comissao_sorteio, sorteado_valor)
                     SELECT {$jb}, {$sorteio}, min(modalidade_id), '1234', 1, 1, 0, 0 FROM public.cad_modalidade");
        });
    } finally {
        fx_limpar_extracao($pdo, $extracao);
    }
});

test('site: a migration deixa área, gerente, vendedor e terminal SITE, sem usuário e com comissão zero, e pode rodar de novo', function () {
    $ler = fn () => fx_pdo()->query(
        "SELECT v.vendedor_id, v.nome, v.comissao, v.usuario_id, v.pode_pagar, v.pode_cancelar, g.usuario_id AS usuario_gerente, a.ativo AS area_ativa, ca.ativo AS gerente_da_area,
                (SELECT array_agg(comissao)::text FROM cfg_vendedor_mod_comissao c WHERE c.area_id = v.area_id AND c.modalidade_id IS NULL AND c.vendedor_id IS NULL) AS comissao_area
           FROM site.vendedor() s JOIN cad_vendedor v USING (vendedor_id) JOIN cad_coletor g ON g.coletor_id = v.coletor_id JOIN cad_area a ON a.area_id = v.area_id
           JOIN cfg_coletor_area ca ON ca.coletor_id = g.coletor_id AND ca.area_id = a.area_id"
    )->fetchAll();
    $antes = $ler();
    assertSameValue(1, count($antes));
    assertSameValue(['SITE', '0.00', null, 'N', 'N', null, 'S', true, '{0.00}'], array_slice(array_values($antes[0]), 1));
    $contar = fn () => fx_pdo()->query('SELECT (SELECT count(*) FROM cad_area), (SELECT count(*) FROM cad_coletor), (SELECT count(*) FROM cad_vendedor), (SELECT count(*) FROM cad_terminal), (SELECT count(*) FROM cfg_vendedor_mod_comissao)')->fetch();
    $total = $contar();
    fx_pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/app/migrations/2026-12-31_site_tabelas_da_banca.sql'));
    assertSameValue([$antes, $total], [$ler(), $contar()]);
});

test('site: a migration não toma a área de quem já vende', function () {
    $pdo = fx_pdo();
    $sql = str_replace(['BEGIN;', 'COMMIT;'], '', (string) file_get_contents(dirname(__DIR__, 2) . '/app/migrations/2026-12-31_site_tabelas_da_banca.sql'));
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE site.parametro SET chave = 'aposta_area', valor = '" . fx_vendedor($pdo)['area_id'] . "' WHERE chave = 'aposta_vendedor'");
        assertThrows(fn () => $pdo->exec($sql), 'o site precisa de uma área só dele');
    } finally {
        $pdo->rollBack();
    }
});
