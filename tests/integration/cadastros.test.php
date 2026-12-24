<?php

declare(strict_types=1);

use Adianti\Database\TTransaction;

/**
 * Cadastro de gerente, vendedor e usuário (auditoria de paridade).
 * Plano: docs/exec-plans/completed/2026-12-07-auditoria-cadastros.md
 *
 * Usa a fixture de escopo-gerente.test.php (eg_*): duas áreas, um gerente e um vendedor em cada.
 */

/** Gerente sem vendedor nem movimento numa área nova. @return array{area:int, gerente:int} */
function cad_gerente_livre(int $usuario_id): array
{
    $pdo = fx_pdo();
    $area = eg_id('cad_area', 'area_id');
    $pdo->prepare("INSERT INTO cad_area (area_id, descricao, ativo) VALUES (?, ?, 'S')")->execute([$area, 'CAD-AREA-' . uniqid()]);
    $gerente = eg_id('cad_coletor', 'coletor_id');
    $pdo->prepare("INSERT INTO cad_coletor (coletor_id, nome, area_id, usuario_id, ativo) VALUES (?, 'CAD GERENTE LIVRE', ?, ?, 'S')")
        ->execute([$gerente, $area, $usuario_id]);
    $pdo->prepare("INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome) VALUES (?, ?, true, 'CAD')")->execute([$gerente, $area]);
    return ['area' => $area, 'gerente' => $gerente];
}

function cad_limpar_gerente(array $g): void
{
    $pdo = fx_pdo();
    $pdo->prepare('DELETE FROM cfg_coletor_area WHERE coletor_id = ? OR area_id = ?')->execute([$g['gerente'], $g['area']]);
    $pdo->prepare('DELETE FROM cad_coletor WHERE coletor_id = ?')->execute([$g['gerente']]);
    $pdo->prepare('DELETE FROM cad_area WHERE area_id = ?')->execute([$g['area']]);
}

/** Apaga o usuário com este login (qualquer caixa) e os vendedores criados pela tela para ele. */
function cad_limpar_login(string $login, array $f): void
{
    $pdo = fx_pdo();
    $ids = $pdo->prepare('SELECT id FROM system_users WHERE lower(login) = lower(?)');
    $ids->execute([$login]);
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        cad_limpar_usuario((int) $uid, $f);
    }
}

/** Apaga o usuário; vendedores da fixture ($f) só perdem o vínculo, os outros são apagados. */
function cad_limpar_usuario(int $uid, array $f): void
{
    $pdo = fx_pdo();
    $fixture = implode(',', array_map('intval', $f['vendedores']));
    $pdo->prepare("UPDATE cad_vendedor SET usuario_id = NULL WHERE usuario_id = ? AND vendedor_id IN ({$fixture})")->execute([$uid]);
    $pdo->prepare('DELETE FROM cad_vendedor WHERE usuario_id = ?')->execute([$uid]);
    $pdo->prepare('UPDATE cad_coletor SET usuario_id = NULL WHERE usuario_id = ?')->execute([$uid]);
    $pdo->prepare('DELETE FROM system_user_old_password WHERE system_user_id = ?')->execute([$uid]);
    $pdo->prepare('DELETE FROM system_user_group WHERE system_user_id = ?')->execute([$uid]);
    $pdo->prepare('DELETE FROM system_users WHERE id = ?')->execute([$uid]);
}

function cad_valor(string $sql)
{
    return fx_pdo()->query($sql)->fetchColumn();
}

function cad_vendedor_post(array $f, array $extra): array
{
    return $extra + [
        'vendedor_id' => '', 'nome' => 'CAD VENDEDOR', 'area_id' => $f['areas'][0], 'comissao' => '1,00',
        'limite_venda' => '1,00', 'exibe_premiacao' => 'S', 'exibe_comissao' => 'S', 'pode_cancelar' => 'N',
        'pode_pagar' => 'S', 'pode_pagar_outro' => 'N', 'pode_reimprimir' => 'N', 'ativo' => 'S',
    ];
}

test('gerente: desativar solta as áreas; reativar devolve só as que continuam livres', function () {
    eg_com_fixture(function (array $f) {
        [$ga, $gb] = $f['gerentes'];
        [$aa, $ab] = $f['areas'];
        $alternar = fn () => eg_saida(fn () => (new GerenteList())->onTurnOnOff(['coletor_id' => $ga, 'key' => $ga]));
        $dono = function (int $area) {
            TTransaction::open('permission');
            try {
                return Gerente::daArea($area);
            } finally {
                TTransaction::close();
            }
        };

        eg_como($f['admin'], function () use ($alternar, $dono, $ga, $gb, $aa, $ab) {
            // Desativa e reativa sem ninguém pegar a área: ela volta.
            $alternar();
            assertSameValue('N', cad_valor("SELECT ativo FROM cad_coletor WHERE coletor_id = {$ga}"));
            assertSameValue(null, $dono($aa), 'gerente inativo não é dono da área');
            $alternar();
            assertSameValue($ga, $dono($aa), 'reativar devolve a área livre');

            // Desativa; o gerente B assume a área; reativar não toma de volta.
            $alternar();
            TTransaction::open('permission');
            Gerente::gravarAreas($gb, [$ab, $aa]);
            TTransaction::close();
            $saida = $alternar();
            assertSameValue('S', cad_valor("SELECT ativo FROM cad_coletor WHERE coletor_id = {$ga}"));
            assertSameValue($gb, $dono($aa), 'área continua com o gerente B');
            assertContainsText((string) cad_valor("SELECT descricao FROM cad_area WHERE area_id = {$aa}"), $saida, 'mensagem cita a área perdida');
        });
    });
});

test('gerente: vendedor novo em área de gerente inativo não herda o gerente', function () {
    eg_com_fixture(function (array $f) {
        $login = 'cad_novo_' . uniqid();
        try {
            eg_como($f['admin'], function () use ($f, $login) {
                eg_saida(fn () => (new GerenteList())->onTurnOnOff(['coletor_id' => $f['gerentes'][0], 'key' => $f['gerentes'][0]]));
                $saida = eg_post('VendedorForm', cad_vendedor_post($f, ['login' => $login, 'password' => 'abc', 'repassword' => 'abc']));
                assertContainsText('não tem gerente', $saida);
            });
        } finally {
            cad_limpar_login($login, $f);
        }
    });
});

test('ativar/desativar copia o estado do cadastro para o usuário e aceita usuario_id nulo', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        [$ga, $gb] = $f['gerentes'];
        [$va, $vb] = $f['vendedores'];
        $uid_vend = eg_usuario('cad_vend_' . uniqid(), [SystemGroup::VENDEDOR_GROUP_ID]);
        try {
            // Estados divergentes: cadastro ativo, usuário inativo. Desativar deixa os dois 'N'.
            $pdo->exec("UPDATE system_users SET active = 'N' WHERE id = {$f['usuarios'][0]}");
            $pdo->exec("UPDATE cad_vendedor SET usuario_id = {$uid_vend} WHERE vendedor_id = {$va}");
            $pdo->exec("UPDATE system_users SET active = 'N' WHERE id = {$uid_vend}");
            $pdo->exec("UPDATE cad_coletor SET usuario_id = NULL WHERE coletor_id = {$gb}");

            eg_como($f['admin'], function () use ($ga, $gb, $va, $vb) {
                eg_saida(fn () => (new GerenteList())->onTurnOnOff(['coletor_id' => $ga, 'key' => $ga]));
                eg_saida(fn () => (new VendedorList())->onTurnOnOff(['vendedor_id' => $va, 'key' => $va]));
                eg_saida(fn () => (new GerenteList())->onTurnOnOff(['coletor_id' => $gb, 'key' => $gb]));
                eg_saida(fn () => (new VendedorList())->onTurnOnOff(['vendedor_id' => $vb, 'key' => $vb]));
            });

            assertSameValue('N', cad_valor("SELECT ativo FROM cad_coletor WHERE coletor_id = {$ga}"));
            assertSameValue('N', cad_valor("SELECT active FROM system_users WHERE id = {$f['usuarios'][0]}"), 'usuário do gerente copia o cadastro');
            assertSameValue('N', cad_valor("SELECT ativo FROM cad_vendedor WHERE vendedor_id = {$va}"));
            assertSameValue('N', cad_valor("SELECT active FROM system_users WHERE id = {$uid_vend}"), 'usuário do vendedor copia o cadastro');
            assertSameValue('N', cad_valor("SELECT ativo FROM cad_coletor WHERE coletor_id = {$gb}"), 'gerente sem usuário desativa');
            assertSameValue('N', cad_valor("SELECT ativo FROM cad_vendedor WHERE vendedor_id = {$vb}"), 'vendedor sem usuário desativa');
        } finally {
            $pdo->exec("UPDATE cad_vendedor SET usuario_id = NULL WHERE vendedor_id = {$va}");
            cad_limpar_usuario($uid_vend, $f);
        }
    });
});

test('excluir gerente: com vendedor dá mensagem de negócio; sem vínculo apaga áreas e usuário', function () {
    eg_com_fixture(function (array $f) {
        $ga = $f['gerentes'][0];
        $uid_livre = eg_usuario('cad_ger_livre_' . uniqid(), [SystemGroup::GERENTE_GROUP_ID]);
        $livre = cad_gerente_livre($uid_livre);
        $do_admin = cad_gerente_livre($f['admin']);
        try {
            eg_como($f['admin'], function () use ($ga, $livre, $do_admin) {
                $excluir = fn (int $id) => eg_saida(fn () => (new GerenteList())->Delete(['key' => $id, 'coletor_id' => $id]));

                $saida = $excluir($ga);
                assertContainsText('desative em vez de excluir', $saida);
                assertTrue(!str_contains($saida, 'SQLSTATE'), 'sem erro de FK');
                assertSameValue(1, (int) cad_valor("SELECT count(*) FROM cad_coletor WHERE coletor_id = {$ga}"));

                $excluir($livre['gerente']);
                $excluir($do_admin['gerente']);
            });

            assertSameValue(0, (int) cad_valor("SELECT count(*) FROM cad_coletor WHERE coletor_id = {$livre['gerente']}"));
            assertSameValue(0, (int) cad_valor("SELECT count(*) FROM cfg_coletor_area WHERE coletor_id = {$livre['gerente']}"));
            assertSameValue(0, (int) cad_valor("SELECT count(*) FROM system_users WHERE id = {$uid_livre}"), 'usuário só gerente é apagado');

            // Usuário com outros grupos (Administrador) fica; perde só o grupo Gerente.
            assertSameValue(0, (int) cad_valor("SELECT count(*) FROM cad_coletor WHERE coletor_id = {$do_admin['gerente']}"));
            $grupos = fx_pdo()->query("SELECT system_group_id FROM system_user_group WHERE system_user_id = {$f['admin']}")->fetchAll(PDO::FETCH_COLUMN);
            assertSameValue([SystemGroup::ADMIN_GROUP_ID], array_map('intval', $grupos));
        } finally {
            cad_limpar_gerente($livre);
            cad_limpar_gerente($do_admin);
            cad_limpar_usuario($uid_livre, $f);
        }
    });
});

test('vendedor não é excluído pela lista: onDelete e Delete herdados só mandam desativar', function () {
    eg_com_fixture(function (array $f) {
        $vb = $f['vendedores'][1];
        eg_como($f['admin'], function () use ($vb) {
            $param = ['vendedor_id' => $vb, 'key' => $vb];
            foreach (['onDelete', 'Delete', 'onDeleteCollection', 'deleteCollection'] as $metodo) {
                $saida = eg_saida(fn () => (new VendedorList())->$metodo($param));
                assertContainsText('desative o vendedor', $saida, $metodo);
            }
        });
        assertSameValue(1, (int) cad_valor("SELECT count(*) FROM cad_vendedor WHERE vendedor_id = {$vb}"));
    });
});

test('login: único sem diferenciar maiúsculas, gravado em minúsculas; senha de 3 a 16', function () {
    eg_com_fixture(function (array $f) {
        $login = 'CAD_Fulano_' . uniqid();
        try {
            eg_como($f['admin'], function () use ($f, $login) {
                $senha = fn (string $s) => ['password' => $s, 'repassword' => $s];

                $saida = eg_post('VendedorForm', cad_vendedor_post($f, ['login' => $login] + $senha('ab')));
                assertContainsText('de 3 a 16 caracteres', $saida);
                $saida = eg_post('VendedorForm', cad_vendedor_post($f, ['login' => $login] + $senha(str_repeat('x', 17))));
                assertContainsText('de 3 a 16 caracteres', $saida);

                // Vendedor A (sem usuário) ganha um usuário pela edição; criar vendedor é do plano de
                // correções rápidas (treinamento NOT NULL).
                $saida = eg_post('VendedorForm', cad_vendedor_post($f, ['vendedor_id' => $f['vendedores'][0], 'login' => "  {$login} "] + $senha('abc')));
                assertContainsText('Vendedor salvo com sucesso', $saida, strip_tags($saida));
                assertSameValue(strtolower($login), cad_valor("SELECT login FROM system_users WHERE lower(login) = lower('{$login}')"));

                // Editar o vendedor B (sem usuário) com o mesmo login em outra caixa.
                $saida = eg_post('VendedorForm', cad_vendedor_post($f, [
                    'vendedor_id' => $f['vendedores'][1], 'area_id' => $f['areas'][1], 'login' => strtoupper($login),
                ]));
                assertContainsText('Já existe um usuário com este login', $saida);

                // Gerente A com o login do gerente B em maiúsculas.
                $login_b = (string) cad_valor("SELECT login FROM system_users WHERE id = {$f['usuarios'][1]}");
                $saida = eg_post('GerenteForm', [
                    'coletor_id' => $f['gerentes'][0], 'nome' => 'EG GERENTE A', 'login' => strtoupper($login_b),
                    'ativo' => 'S', 'areas' => [$f['areas'][0]],
                ]);
                assertContainsText('Já existe um usuário com este login', $saida);
                $saida = eg_post('GerenteForm', [
                    'coletor_id' => $f['gerentes'][0], 'nome' => 'EG GERENTE A', 'login' => 'cad_ger_' . uniqid(),
                    'ativo' => 'S', 'areas' => [$f['areas'][0]]] + $senha('12345678901234567'));
                assertContainsText('de 3 a 16 caracteres', $saida);
            });

            assertSameValue(1, (int) cad_valor("SELECT count(*) FROM system_users WHERE lower(login) = lower('{$login}')"));
            TTransaction::open('permission');
            try {
                $user = SystemUser::newFromLogin(strtoupper($login));
                assertTrue($user instanceof SystemUser, 'login do painel e do app não diferencia maiúsculas');
            } finally {
                TTransaction::close();
            }
            assertThrows(fn () => fx_pdo()->exec(
                "INSERT INTO system_users (id, name, login, email, active) VALUES (" . eg_id('system_users', 'id') . ", 'X', '" . strtoupper($login) . "', 'x@x', 'Y')"
            ), 'uq_system_users_login');
        } finally {
            cad_limpar_login($login, $f);
        }
    });
});

test('VendedorForm: salvar preserva os outros grupos do usuário', function () {
    eg_com_fixture(function (array $f) {
        $vb = $f['vendedores'][1];
        $login = 'cad_grupos_' . uniqid();
        $uid = eg_usuario($login, [SystemGroup::VENDEDOR_GROUP_ID, SystemGroup::ADMIN_GROUP_ID]);
        try {
            fx_pdo()->exec("UPDATE cad_vendedor SET usuario_id = {$uid} WHERE vendedor_id = {$vb}");
            eg_como($f['admin'], function () use ($f, $vb, $login) {
                $saida = eg_post('VendedorForm', cad_vendedor_post($f, ['vendedor_id' => $vb, 'area_id' => $f['areas'][1], 'login' => $login]));
                assertContainsText('Vendedor salvo com sucesso', $saida, strip_tags($saida));
            });
            $grupos = fx_pdo()->query("SELECT system_group_id FROM system_user_group WHERE system_user_id = {$uid} ORDER BY system_group_id")->fetchAll(PDO::FETCH_COLUMN);
            $esperado = [SystemGroup::VENDEDOR_GROUP_ID, SystemGroup::ADMIN_GROUP_ID];
            sort($esperado);
            assertSameValue($esperado, array_map('intval', $grupos));
        } finally {
            fx_pdo()->exec("UPDATE cad_vendedor SET usuario_id = NULL WHERE vendedor_id = {$vb}");
            cad_limpar_usuario($uid, $f);
        }
    });
});

/** Gerentes (coletor_id) que a busca da GerenteList devolve para a área, com o filtro do formulário. */
function cad_gerentes_da_area(int $area, ?int $contador = null): array
{
    $post = $_POST;
    $_POST = ['area_id' => (string) $area];
    ob_start();
    try {
        $page = new GerenteList();
        $page->onSearch();
        $grid = (fn () => $this->datagrid)->call($page);
        $ids = array_map(fn ($o) => (int) $o->coletor_id, $grid->getItems());
        if ($contador !== null) {
            assertSameValue($contador, (int) (fn () => $this->pageNavigation)->call($page)->getCount(), 'contador da paginação');
        }
    } finally {
        ob_end_clean();
        $_POST = $post;
        foreach (array_keys($_SESSION ?? []) as $k) {
            if (strpos((string) $k, 'Gerente_filter') === 0 || strpos((string) $k, 'GerenteList_filter') === 0) {
                unset($_SESSION[$k]);
            }
        }
    }
    sort($ids);
    return $ids;
}

test('CR-18: GerenteList filtra por vínculo ativo de área (principal, secundária) e ignora vínculo inativo', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        [$ga, $gb] = $f['gerentes'];
        [$aa, $ab] = $f['areas'];
        $extra = eg_id('cad_area', 'area_id');
        $pdo->prepare("INSERT INTO cad_area (area_id, descricao, ativo) VALUES (?, ?, 'S')")->execute([$extra, 'CR18-AREA-' . uniqid()]);
        try {
            $pdo->prepare("INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome) VALUES (?, ?, true, 'CR18')")->execute([$ga, $extra]);
            eg_como($f['admin'], function () use ($ga, $gb, $aa, $ab, $extra, $pdo) {
                assertSameValue([$ga], cad_gerentes_da_area($aa), 'área principal');
                assertSameValue([$ga], cad_gerentes_da_area($extra), 'área secundária, uma vez só');

                // Vínculo inativo: a área continua sendo a "principal" em cad_coletor, mas não vale.
                $pdo->exec("UPDATE cfg_coletor_area SET ativo = false WHERE coletor_id = {$gb} AND area_id = {$ab}");
                assertSameValue([], cad_gerentes_da_area($ab), 'vínculo inativo não aparece');
                assertSameValue([$ga], cad_gerentes_da_area($aa), 'o outro segue');
            });
        } finally {
            $pdo->prepare('DELETE FROM cfg_coletor_area WHERE area_id = ?')->execute([$extra]);
            $pdo->prepare('DELETE FROM cad_area WHERE area_id = ?')->execute([$extra]);
        }
    });
});

test('B07: gerente com duas áreas aparece uma vez em cada filtro, o contador bate e o escopo do gerente vale', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        [$ga, $gb] = $f['gerentes'];
        [$aa, $ab] = $f['areas'];
        $extra = eg_id('cad_area', 'area_id');
        $pdo->prepare("INSERT INTO cad_area (area_id, descricao, ativo) VALUES (?, ?, 'S')")->execute([$extra, 'B07-AREA-' . uniqid()]);
        try {
            $pdo->prepare("INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome) VALUES (?, ?, true, 'B07')")->execute([$ga, $extra]);
            foreach (['master', 'admin'] as $perfil) {
                eg_como($f[$perfil], function () use ($ga, $gb, $aa, $ab, $extra, $perfil) {
                    assertSameValue([$ga], cad_gerentes_da_area($aa, 1), "{$perfil}: área principal");
                    assertSameValue([$ga], cad_gerentes_da_area($extra, 1), "{$perfil}: segunda área");
                    assertSameValue([$gb], cad_gerentes_da_area($ab, 1), "{$perfil}: área alheia só traz o dono");
                });
            }
            eg_como($f['usuarios'][0], function () use ($ga, $aa, $ab, $extra) {
                assertSameValue([$ga], cad_gerentes_da_area($aa, 1), 'gerente: área principal');
                assertSameValue([$ga], cad_gerentes_da_area($extra, 1), 'gerente: segunda área');
                assertSameValue([], cad_gerentes_da_area($ab, 0), 'gerente: área alheia vazia');
            });
        } finally {
            $pdo->prepare('DELETE FROM cfg_coletor_area WHERE area_id = ?')->execute([$extra]);
            $pdo->prepare('DELETE FROM cad_area WHERE area_id = ?')->execute([$extra]);
        }
    });
});

test('B06: VendedorList abre nos três perfis sem ação para classe inexistente', function () {
    eg_com_fixture(function (array $f) {
        assertTrue(!method_exists('VendedorList', 'onAdvanced'), 'onAdvanced não tem tela de destino');
        foreach (['master' => $f['master'], 'admin' => $f['admin'], 'gerente' => $f['usuarios'][0]] as $perfil => $uid) {
            eg_como($uid, function () use ($perfil) {
                $html = eg_saida(function () {
                    $page = new VendedorList();
                    $page->onReload([]);
                    $page->show();
                });
                assertContainsText('EG VENDEDOR A', $html, "{$perfil}: lista carregada");
                preg_match_all('/class=([A-Z][A-Za-z]+)/', $html, $m);
                assertTrue(in_array('VendedorForm', $m[1], true), "{$perfil}: ação de editar");
                foreach (array_unique($m[1]) as $classe) {
                    assertTrue(class_exists($classe), "{$perfil}: a tela aponta para {$classe}, que não existe");
                }
            });
        }
    });
});
