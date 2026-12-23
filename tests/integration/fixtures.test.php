<?php

declare(strict_types=1);

/** A limpeza das fixtures: nada sobra no banco `teste`, nem depois de uma execução interrompida. */

function fxt_extracoes_de_teste(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM cad_extracao WHERE descricao LIKE 'TESTE-%'")->fetchColumn();
}

test('fixtures: fx_limpar_extracao apaga a extração de qualquer jogo, com sorteio e aposta', function () {
    $pdo = fx_pdo();
    $antes = fxt_extracoes_de_teste($pdo);
    $dias = array_fill_keys(['segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'], 'S');
    foreach ([1, 2, 3, 4] as $filtroBanca) {
        $id = fx_criar_extracao($pdo, $dias + ['filtro_banca' => $filtroBanca]);
        fx_aposta($pdo, (int) fx_abertos($pdo, $id)[0]['sorteio_id']);
        fx_limpar_extracao($pdo, $id);
        assertSameValue($antes, fxt_extracoes_de_teste($pdo), "filtro_banca {$filtroBanca}");
        assertSameValue(0, count(fx_abertos($pdo, $id)), "sorteio órfão, filtro_banca {$filtroBanca}");
    }
});

test('fixtures: fx_apagar_sobras limpa o que uma execução interrompida deixou e só isso', function () {
    $pdo = fx_pdo();
    $contar = function () use ($pdo): array {
        $n = [];
        foreach (['cad_extracao', 'mov_sorteio', 'cad_area', 'cad_coletor', 'cfg_coletor_area', 'cad_vendedor', 'cad_terminal', 'cad_modalidade',
                  'system_users', 'system_user_group', 'mov_jb', 'mov_jb_sorteio', 'mov_jb_sort_palpite'] as $tabela) {
            $n[$tabela] = (int) $pdo->query("SELECT COUNT(*) FROM {$tabela}")->fetchColumn();
        }
        return $n;
    };
    $antes = $contar();

    $f = eg_criar();
    cad_gerente_livre($f['admin']); // gerente auxiliar com outro nome, preso ao usuário da fixture
    $id = fx_criar_extracao($pdo, ['filtro_banca' => 2, 'segunda' => 'S', 'terca' => 'S']);
    fx_vincular_area($pdo, $id, $f['areas'][0]);
    fx_aposta($pdo, (int) fx_abertos($pdo, $id)[0]['sorteio_id']);
    $pdo->exec("INSERT INTO cad_modalidade (jogo_id, ordem, apresentacao, multiplicador, ativo) VALUES (22, 99, 'TESTE INSTANTANEO', 1, 'S')");
    $pdo->exec("CREATE FUNCTION tst_sobra() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RETURN NULL; END'; CREATE TRIGGER tst_sobra BEFORE INSERT ON mov_jb FOR EACH ROW EXECUTE FUNCTION tst_sobra()");
    assertTrue($contar() !== $antes, 'as sobras existem');

    fx_apagar_sobras($pdo);
    assertSameValue($antes, $contar());
    assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM pg_trigger WHERE tgname LIKE 'tst\_%'")->fetchColumn(), 'trigger de teste');
});

test('fixtures: fx_apagar_sobras devolve o vendedor e os parâmetros que a execução interrompida alterou', function () {
    $pdo = fx_pdo();
    $estado = fn () => array_map(fn ($t) => $pdo->query("SELECT * FROM {$t} ORDER BY 1")->fetchAll(), ['cad_vendedor', 'cfg_parametros', 'cad_modalidade', 'cfg_coletor_area']);
    $antes = $estado();

    try {
        $pdo->exec("UPDATE cad_vendedor SET ativo = 'N', pode_cancelar = 'N', limite_venda = 3");
        $pdo->exec("UPDATE cad_modalidade SET ativo = 'N', ordem = 900");
        $pdo->exec('DELETE FROM cfg_parametros');
        $pdo->exec("INSERT INTO cfg_parametros (nome_banca) VALUES ('Qualquer nome')");
        // Área passada a outro gerente no meio de uma troca: só um vínculo ativo por área.
        $v = $pdo->query('SELECT coletor_area_id, coletor_id, area_id FROM cfg_coletor_area WHERE ativo ORDER BY 1 LIMIT 1')->fetch();
        $pdo->exec("UPDATE cfg_coletor_area SET ativo = false WHERE coletor_area_id = {$v['coletor_area_id']}");
        $pdo->exec("INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome)
                    SELECT coletor_id, {$v['area_id']}, true, 'X' FROM cad_coletor WHERE coletor_id <> {$v['coletor_id']} ORDER BY 1 LIMIT 1
                    ON CONFLICT (coletor_id, area_id) DO UPDATE SET ativo = true");
        assertThrows(fn () => fx_vendedor($pdo), 'banco teste sem cad_vendedor ativo');
    } finally {
        fx_apagar_sobras($pdo);
    }
    assertSameValue($antes, $estado());
});

test('fixtures: a trava impede uma segunda suíte no mesmo banco', function () {
    $pdo = fx_pdo();
    assertTrue(fx_travar_suite($pdo), 'a conexão da suíte já tem ou obtém a trava');
    assertSameValue(false, fx_travar_suite(fd_outra_conexao()));
});
