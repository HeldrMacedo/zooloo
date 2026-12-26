<?php

declare(strict_types=1);

/**
 * Perfis de acesso (migration 2026-11-29_perfis_acesso.sql).
 * Plano: docs/exec-plans/active/2026-11-29-perfis-master-admin-gerente.md
 */

function pa_programas_do_grupo(int $grupoId): array
{
    $st = fx_pdo()->prepare(
        "SELECT p.controller FROM system_group_program gp
           JOIN system_program p ON p.id = gp.system_program_id
          WHERE gp.system_group_id = ?"
    );
    $st->execute([$grupoId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** Classes que só o Master abre, mesmo não começando com System. */
const PA_SO_MASTER = ['CommonPage', 'ParametrosSistemaForm', 'ParametrosSistemaList'];

/** Telas básicas de todo usuário do painel (tela inicial e perfil). */
const PA_BASICAS = ['WelcomeView', 'SystemProfileView', 'SystemProfileForm'];

/** Programas do Gerente (decisão D3). */
const PA_GERENTE = [
    'GerenteList', 'GerenteForm', 'VendedorList', 'VendedorForm', 'TerminalList', 'TerminalForm',
    'ExtracaoList', 'ModalidadeList', 'ResultadoList', 'InstantaneaModalidadeList',
    'LotinhaExtracaoList', 'LotinhaModalidadeList', 'LotinhaResultadoList',
    'QuininhaExtracaoList', 'QuininhaModalidadeList', 'QuininhaResultadoList',
    'SeninhaExtracaoList', 'SeninhaModalidadeList', 'SeninhaResultadoList',
    'ConsultaVendasList', 'VendasPorSorteioList', 'PremiacaoList', 'ApuracaoList',
    'MapaApostasList', 'BilheteList', 'DescarregoList',
    'MovimentoExtracaoList', 'GeralCaixaJbList', 'GeralFinanceiroList', 'ColetaList', 'GeralComissaoList',
    'MovimentoVendasModalidadeList', 'MovimentoVendasVendedorList', 'MovimentoVendasExtracaoList',
    'WelcomeView', 'SystemProfileView', 'SystemProfileForm',
];

function pa_eh_so_master(string $controller): bool
{
    if (in_array($controller, PA_BASICAS, true)) {
        return false;
    }
    return strpos($controller, 'System') === 0 || in_array($controller, PA_SO_MASTER, true);
}

test('perfis: constantes dos grupos batem com o banco', function () {
    assertSameValue(1, SystemGroup::MASTER_GROUP_ID);
    assertSameValue(6, SystemGroup::ADMIN_GROUP_ID);
    assertSameValue(4, SystemGroup::GERENTE_GROUP_ID);
    $nomes = fx_pdo()->query("SELECT id, name FROM system_group ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
    assertSameValue('Master', $nomes[1] ?? null);
    assertSameValue('Administrador', $nomes[6] ?? null);
    assertTrue(!isset($nomes[3]), 'grupo 3 (Application - Programs) foi removido');
});

test('perfis: Master tem todos os programas', function () {
    $todos  = fx_pdo()->query("SELECT controller FROM system_program")->fetchAll(PDO::FETCH_COLUMN);
    $master = pa_programas_do_grupo(SystemGroup::MASTER_GROUP_ID);
    $faltam = array_diff($todos, $master);
    assertSameValue([], array_values($faltam), 'programas fora do Master');
});

test('perfis: Administrador tem todo programa de negócio e nenhum do framework', function () {
    $admin = pa_programas_do_grupo(SystemGroup::ADMIN_GROUP_ID);
    $proibidos = array_values(array_filter($admin, 'pa_eh_so_master'));
    assertSameValue([], $proibidos, 'Administrador com programa só do Master');

    $negocio = array_filter(
        fx_pdo()->query("SELECT controller FROM system_program")->fetchAll(PDO::FETCH_COLUMN),
        fn ($c) => !pa_eh_so_master($c)
    );
    assertSameValue([], array_values(array_diff($negocio, $admin)), 'programa de negócio fora do Administrador');

    foreach (['VendedorList', 'ParametrosList', 'ParametrosForm', 'GeralCaixaJbList', 'UsuarioList', 'UsuarioForm', 'WelcomeView', 'SystemProfileForm'] as $c) {
        assertTrue(in_array($c, $admin, true), "Administrador abre {$c}");
    }
    foreach (['SystemProgramList', 'SystemUserList', 'SystemSQLPanel', 'SystemLogDashboard', 'ParametrosSistemaForm', 'ParametrosSistemaList', 'SystemMessageList', 'SystemDriveList'] as $c) {
        assertTrue(!in_array($c, $admin, true), "Administrador não abre {$c}");
    }
});

test('perfis: Parâmetros do Sistema (form e lista) cadastrados e só no Master', function () {
    foreach (['ParametrosSistemaForm', 'ParametrosSistemaList'] as $c) {
        $st = fx_pdo()->prepare(
            "SELECT gp.system_group_id FROM system_group_program gp
               JOIN system_program p ON p.id = gp.system_program_id
              WHERE p.controller = ?"
        );
        $st->execute([$c]);
        assertSameValue([SystemGroup::MASTER_GROUP_ID], array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), $c);
    }
});

test('perfis: Template - Users só tem as telas básicas', function () {
    $users = pa_programas_do_grupo(2);
    sort($users);
    $basicas = PA_BASICAS;
    sort($basicas);
    assertSameValue($basicas, $users);
});

test('perfis: Gerente tem exatamente os programas de D3', function () {
    $gerente = pa_programas_do_grupo(SystemGroup::GERENTE_GROUP_ID);
    sort($gerente);
    $esperado = PA_GERENTE;
    sort($esperado);
    assertSameValue($esperado, $gerente);
    foreach (['AreaExtracaoList', 'ParametrosList', 'ExtracaoForm', 'UsuarioList', 'SystemUserList'] as $c) {
        assertTrue(!in_array($c, $gerente, true), "Gerente não abre {$c}");
    }
});

test('perfis: toda tela do menu está cadastrada e no grupo certo', function () {
    $xml = file_get_contents(dirname(__DIR__, 2) . '/menu.xml');
    preg_match_all('/<action>([A-Za-z]+)/', $xml, $m);
    $classes = array_diff(array_unique($m[1]), ['LoginForm']);
    $master  = pa_programas_do_grupo(SystemGroup::MASTER_GROUP_ID);
    $admin   = pa_programas_do_grupo(SystemGroup::ADMIN_GROUP_ID);
    foreach ($classes as $c) {
        assertTrue(in_array($c, $master, true), "{$c} (menu) no Master");
        if (!pa_eh_so_master($c)) {
            assertTrue(in_array($c, $admin, true), "{$c} (menu) no Administrador");
        }
    }
});

test('perfis: getPrograms do usuário do Administrador não traz System*', function () {
    $pdo = fx_pdo();
    $uid = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM system_users")->fetchColumn();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO system_users (id, name, login, active) VALUES (?, 'Teste Admin', ?, 'Y')")
            ->execute([$uid, 'pa_admin_' . $uid]);
        $ugId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM system_user_group")->fetchColumn();
        $pdo->prepare("INSERT INTO system_user_group (id, system_user_id, system_group_id) VALUES (?, ?, ?)")
            ->execute([$ugId, $uid, SystemGroup::ADMIN_GROUP_ID]);
        $pdo->commit();

        TTransaction::open('permission');
        $programas = array_keys((new SystemUser($uid))->getPrograms());
        TTransaction::close();

        assertTrue(in_array('VendedorList', $programas, true), 'VendedorList');
        assertSameValue([], array_values(array_filter($programas, 'pa_eh_so_master')));
    } finally {
        if (TTransaction::get()) TTransaction::rollback();
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->prepare("DELETE FROM system_user_group WHERE system_user_id = ?")->execute([$uid]);
        $pdo->prepare("DELETE FROM system_users WHERE id = ?")->execute([$uid]);
    }
});
