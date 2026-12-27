<?php

declare(strict_types=1);

/** Estruturas sem uso retiradas do banco (B08 a B11 e B52) e as recusas da migration. */

const LB_TABELAS = ['system_user_area', 'cfg_grade_comissao_itens', 'cfg_grade_comissao', 'cfg_area_comissao_modalidade'];
const LB_COLUNAS = [['cad_coletor', 'outras_areas'], ['cad_extracao', 'limite_palpite'], ['vw_sorteio', 'limite_palpite'], ['cfg_parametros', 'limite_extracao']];

/** Roda a migration dentro da transação do teste, que sempre é desfeita. */
function lb_migration(PDO $pdo): void
{
    $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/app/migrations/2026-12-26_retira_estruturas_sem_uso.sql');
    $pdo->exec(preg_replace('/^(BEGIN|COMMIT);\s*$/m', '', $sql));
}

/** @return string[] tabelas e colunas retiradas que ainda existem */
function lb_restantes(PDO $pdo): array
{
    $existe = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = ? AND (?::text IS NULL OR column_name = ?)');
    $restantes = [];
    foreach (array_merge(array_map(fn ($t) => [$t, null], LB_TABELAS), LB_COLUNAS) as [$tabela, $coluna]) {
        $existe->execute([$tabela, $coluna, $coluna]);
        if ($existe->fetchColumn()) {
            $restantes[] = $coluna ? "{$tabela}.{$coluna}" : $tabela;
        }
    }
    return $restantes;
}

/** Aplica $preparo, roda a migration e devolve a mensagem de recusa (null = passou). */
function lb_tentar(string $preparo): ?string
{
    $pdo = fx_pdo();
    $pdo->beginTransaction();
    try {
        $pdo->exec($preparo);
        lb_migration($pdo);
        assertSameValue([], lb_restantes($pdo));
        if (str_contains($preparo, 'COMMENT ON VIEW')) {
            assertSameValue('LB', $pdo->query("SELECT obj_description('vw_sorteio'::regclass)")->fetchColumn(), 'view recriada sem precisar: perderia os GRANTs');
        }
        return null;
    } catch (PDOException $e) {
        return $e->getMessage();
    } finally {
        $pdo->rollBack();
    }
}

test('limpeza do banco: tabelas e colunas sem uso não existem mais', function () {
    assertSameValue([], lb_restantes(fx_pdo()));
});

test('limpeza do banco: a migration roda de novo sem erro e apaga as tabelas vazias', function () {
    assertSameValue(null, lb_tentar("COMMENT ON VIEW vw_sorteio IS 'LB'"));
    assertSameValue(null, lb_tentar(
        'CREATE TABLE cfg_grade_comissao (grade_comissao_id int PRIMARY KEY);
         CREATE TABLE cfg_grade_comissao_itens (grade_comissao_id int REFERENCES cfg_grade_comissao);'
    ));
});

test('limpeza do banco: a migration para se houver dado sem destino', function () {
    foreach (LB_TABELAS as $tabela) {
        $erro = lb_tentar("CREATE TABLE {$tabela} (id int); INSERT INTO {$tabela} VALUES (1);");
        assertContainsText("{$tabela} tem dados", (string) $erro);
    }
    $erro = lb_tentar('ALTER TABLE cad_extracao ADD COLUMN limite_palpite numeric(15,2) DEFAULT 5;');
    assertContainsText('cad_extracao.limite_palpite tem dados', (string) $erro);

    $semArea = "ALTER TABLE cad_coletor ADD COLUMN outras_areas character(1);
                INSERT INTO cad_coletor (coletor_id, nome, outras_areas, ativo) VALUES (990001, 'LB', 'S', 'S');";
    assertContainsText('sem vínculo em cfg_coletor_area', (string) lb_tentar($semArea));
    $areaNula = $semArea . "INSERT INTO cfg_coletor_area (coletor_area_id, coletor_id, area_id, ativo) VALUES (990001, 990001, NULL, true);";
    assertContainsText('sem vínculo em cfg_coletor_area', (string) lb_tentar($areaNula));
});
