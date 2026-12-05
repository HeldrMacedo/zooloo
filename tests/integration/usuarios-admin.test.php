<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

/**
 * Configurações › Usuários (UsuarioList/UsuarioForm + GestaoUsuarios): o Administrador cria
 * administradores, gerentes e vendedores, e não vê nem altera usuários Master (decisão D1).
 * Usa os helpers eg_* de escopo-gerente.test.php.
 */

function ua_post(array $campos): array
{
    return array_merge([
        'id' => '', 'name' => 'UA TESTE', 'login' => 'ua_' . uniqid(), 'email' => '', 'active' => 'Y',
        'password' => 'Ua@12345', 'repassword' => 'Ua@12345', 'grupos' => [SystemGroup::ADMIN_GROUP_ID],
    ], $campos);
}

function ua_limpar_login(string $login): void
{
    $pdo = fx_pdo();
    $id = $pdo->prepare('SELECT id FROM system_users WHERE login = ?');
    $id->execute([$login]);
    if ($id = $id->fetchColumn()) {
        $pdo->exec("DELETE FROM system_user_old_password WHERE system_user_id = {$id}");
        $pdo->exec("DELETE FROM system_user_group WHERE system_user_id = {$id}");
        $pdo->exec("DELETE FROM system_users WHERE id = {$id}");
    }
}

function ua_grupos(int $uid): array
{
    $g = fx_pdo()->query("SELECT system_group_id FROM system_user_group WHERE system_user_id = {$uid} ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    return array_map('intval', $g);
}

test('usuários: Administrador não vê usuário Master na lista; Master vê', function () {
    eg_com_fixture(function (array $f) {
        $login = fx_pdo()->query("SELECT login FROM system_users WHERE id = {$f['master']}")->fetchColumn();
        $lista = function () {
            TSession::setValue('UsuarioList_filter', null);
            return eg_saida(function () {
                $page = new UsuarioList();
                $page->onReload(['limit' => 1000]);
                $page->show();
            });
        };
        eg_como($f['admin'], function () use ($lista, $login) {
            assertTrue(!str_contains($lista(), (string) $login), 'admin não vê o Master');
        });
        eg_como($f['master'], function () use ($lista, $login) {
            assertContainsText((string) $login, $lista(), 'Master vê o Master');
        });
    });
});

test('usuários: Administrador não abre, não edita e não desativa Master forjando id', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        eg_como($f['admin'], function () use ($f, $pdo) {
            assertContainsText('Usuário não encontrado', eg_saida(fn () => (new UsuarioForm())->onEdit(['key' => $f['master']])));
            $antes = $pdo->query("SELECT login FROM system_users WHERE id = {$f['master']}")->fetchColumn();
            $saida = eg_post('UsuarioForm', ua_post(['id' => $f['master'], 'login' => 'ua_hack_' . uniqid()]));
            assertContainsText('Usuário não encontrado', $saida);
            assertSameValue($antes, $pdo->query("SELECT login FROM system_users WHERE id = {$f['master']}")->fetchColumn());
            assertContainsText('Usuário não encontrado', eg_saida(fn () => (new UsuarioList())->onTurnOnOff(['id' => $f['master']])));
            assertSameValue('Y', $pdo->query("SELECT active FROM system_users WHERE id = {$f['master']}")->fetchColumn());
            assertSameValue(false, SystemPermission::checkPermission('UsuarioList', 'onInlineEdit'));
        });
    });
});

test('usuários: Administrador cria administrador; perfil Master ou fora da lista é recusado', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        eg_como($f['admin'], function () use ($pdo) {
            $post = ua_post([]);
            try {
                eg_post('UsuarioForm', $post);
                $uid = (int) $pdo->query("SELECT id FROM system_users WHERE login = '{$post['login']}'")->fetchColumn();
                assertTrue($uid > 0, 'usuário criado');
                assertSameValue([SystemGroup::ADMIN_GROUP_ID], ua_grupos($uid));
                assertTrue(password_verify('Ua@12345', (string) $pdo->query("SELECT password FROM system_users WHERE id = {$uid}")->fetchColumn()), 'senha');
            } finally {
                ua_limpar_login($post['login']);
            }

            foreach ([[SystemGroup::MASTER_GROUP_ID], [2], [SystemGroup::GERENTE_GROUP_ID, SystemGroup::MASTER_GROUP_ID]] as $grupos) {
                $post = ua_post(['grupos' => $grupos]);
                try {
                    assertContainsText('Perfil não permitido', eg_post('UsuarioForm', $post));
                    assertSameValue(false, $pdo->query("SELECT id FROM system_users WHERE login = '{$post['login']}'")->fetchColumn(), 'não grava');
                } finally {
                    ua_limpar_login($post['login']);
                }
            }
        });
    });
});

test('usuários: editar troca só os perfis da tela e mantém os outros grupos do usuário', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        $uid = $f['usuarios'][0];
        $pdo->prepare('INSERT INTO system_user_group (id, system_user_id, system_group_id) VALUES (?, ?, 2)')->execute([eg_id('system_user_group', 'id'), $uid]);
        $login = $pdo->query("SELECT login FROM system_users WHERE id = {$uid}")->fetchColumn();
        eg_como($f['admin'], function () use ($uid, $login) {
            eg_post('UsuarioForm', ua_post([
                'id' => $uid, 'login' => $login, 'password' => '', 'repassword' => '',
                'grupos' => [SystemGroup::GERENTE_GROUP_ID, SystemGroup::VENDEDOR_GROUP_ID],
            ]));
        });
        assertSameValue([2, SystemGroup::GERENTE_GROUP_ID, SystemGroup::VENDEDOR_GROUP_ID], ua_grupos($uid));
    });
});

test('usuários: GestaoUsuarios por perfil', function () {
    eg_com_fixture(function (array $f) {
        eg_como($f['admin'], function () {
            assertSameValue(GestaoUsuarios::GRUPOS_ADMIN, GestaoUsuarios::gruposAtribuiveis());
        });
        eg_como($f['master'], function () use ($f) {
            assertSameValue(SystemGroup::MASTER_GROUP_ID, GestaoUsuarios::gruposAtribuiveis()[0]);
            \Adianti\Database\TTransaction::open('permission');
            try {
                assertThrows(fn () => GestaoUsuarios::gravarGrupos($f['master'], [SystemGroup::ADMIN_GROUP_ID], $f['master']), 'próprio perfil Master');
            } finally {
                \Adianti\Database\TTransaction::rollback();
            }
        });
    });
});
