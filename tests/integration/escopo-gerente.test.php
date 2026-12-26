<?php

declare(strict_types=1);

use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;

/**
 * Escopo do gerente (EscopoAcesso) e áreas exclusivas por gerente (Gerente::gravarAreas).
 * Plano: docs/exec-plans/active/2026-11-29-perfis-master-admin-gerente.md (Fases 2 e 3)
 *
 * Fixture: duas áreas novas (A e B), um gerente em cada, um vendedor e um terminal em cada.
 * Tudo criado e apagado aqui; ids explícitos (MAX + n) porque as sequences do banco teste
 * ficaram atrás dos dados.
 */

function eg_id(string $tabela, string $pk): int
{
    return (int) fx_pdo()->query("SELECT COALESCE(MAX({$pk}), 0) + 1 FROM {$tabela}")->fetchColumn();
}

function eg_usuario(string $login, array $grupos): int
{
    $pdo = fx_pdo();
    $uid = eg_id('system_users', 'id');
    $pdo->prepare("INSERT INTO system_users (id, name, login, email, active, frontpage_id) VALUES (?, ?, ?, ?, 'Y', 30)")
        ->execute([$uid, strtoupper($login), $login, $login . '@eg.test']);
    foreach ($grupos as $g) {
        $pdo->prepare('INSERT INTO system_user_group (id, system_user_id, system_group_id) VALUES (?, ?, ?)')
            ->execute([eg_id('system_user_group', 'id'), $uid, $g]);
    }
    return $uid;
}

/** @return array{areas:int[], gerentes:int[], usuarios:int[], vendedores:int[], terminais:int[], admin:int, master:int, orfao:int} */
function eg_criar(): array
{
    $pdo = fx_pdo();
    $sufixo = uniqid();
    $f = ['areas' => [], 'gerentes' => [], 'usuarios' => [], 'vendedores' => [], 'terminais' => []];

    foreach (['A', 'B'] as $i => $letra) {
        $area = eg_id('cad_area', 'area_id');
        $pdo->prepare("INSERT INTO cad_area (area_id, descricao, ativo) VALUES (?, ?, 'S')")->execute([$area, "EG-AREA-{$letra}-{$sufixo}"]);
        $uid = eg_usuario("eg_ger_{$letra}_{$sufixo}", [SystemGroup::GERENTE_GROUP_ID]);
        $coletor = eg_id('cad_coletor', 'coletor_id');
        $pdo->prepare("INSERT INTO cad_coletor (coletor_id, nome, area_id, usuario_id, ativo) VALUES (?, ?, ?, ?, 'S')")
            ->execute([$coletor, "EG GERENTE {$letra}", $area, $uid]);
        $pdo->prepare("INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome) VALUES (?, ?, true, 'EG')")->execute([$coletor, $area]);
        $vend = eg_id('cad_vendedor', 'vendedor_id');
        $pdo->prepare(
            "INSERT INTO cad_vendedor (vendedor_id, area_id, coletor_id, nome, comissao, pode_cancelar, limite_venda,
                                       exibe_comissao, exibe_premiacao, treinamento, ativo)
             VALUES (?, ?, ?, ?, 10, 'N', 100, 'S', 'S', 'N', 'S')"
        )->execute([$vend, $area, $coletor, "EG VENDEDOR {$letra} {$sufixo}"]);
        $term = eg_id('cad_terminal', 'terminal_id');
        $pdo->prepare("INSERT INTO cad_terminal (terminal_id, vendedor_id, tipo, serial, multi_usuario, ativo) VALUES (?, ?, 'APP', ?, 'N', 'S')")
            ->execute([$term, $vend, "EG-SERIAL-{$letra}-{$sufixo}"]);

        $f['areas'][$i] = $area;
        $f['gerentes'][$i] = $coletor;
        $f['usuarios'][$i] = $uid;
        $f['vendedores'][$i] = $vend;
        $f['terminais'][$i] = $term;
    }
    $f['admin']  = eg_usuario("eg_admin_{$sufixo}", [SystemGroup::ADMIN_GROUP_ID, SystemGroup::GERENTE_GROUP_ID]);
    $f['master'] = eg_usuario("eg_master_{$sufixo}", [SystemGroup::MASTER_GROUP_ID]);
    $f['orfao']  = eg_usuario("eg_orfao_{$sufixo}", [SystemGroup::GERENTE_GROUP_ID]);
    return $f;
}

function eg_limpar(array $f): void
{
    $pdo = fx_pdo();
    $in = fn (array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $usuarios = array_merge($f['usuarios'], [$f['admin'], $f['master'], $f['orfao']]);
    $pdo->exec('DELETE FROM cad_terminal WHERE terminal_id IN (' . $in($f['terminais']) . ')');
    $pdo->exec('DELETE FROM cad_terminal WHERE vendedor_id IN (' . $in($f['vendedores']) . ')');
    $pdo->exec('DELETE FROM cad_vendedor WHERE vendedor_id IN (' . $in($f['vendedores']) . ')');
    $pdo->exec('DELETE FROM cfg_coletor_area WHERE coletor_id IN (' . $in($f['gerentes']) . ') OR area_id IN (' . $in($f['areas']) . ')');
    $pdo->exec('DELETE FROM cad_coletor WHERE coletor_id IN (' . $in($f['gerentes']) . ')');
    $pdo->exec('DELETE FROM cad_area WHERE area_id IN (' . $in($f['areas']) . ')');
    $pdo->exec('DELETE FROM system_user_old_password WHERE system_user_id IN (' . $in($usuarios) . ')');
    $pdo->exec('DELETE FROM system_user_group WHERE system_user_id IN (' . $in($usuarios) . ')');
    $pdo->exec('DELETE FROM system_users WHERE id IN (' . $in($usuarios) . ')');
}

/** Roda $fn logado como $uid (sessão do painel), restaurando a sessão depois. */
function eg_como(?int $uid, callable $fn)
{
    $antes = [TSession::getValue('userid'), TSession::getValue('programs')];
    TSession::setValue('userid', $uid);
    $programas = [];
    if ($uid) {
        TTransaction::open('permission');
        $programas = (new SystemUser($uid))->getPrograms();
        TTransaction::close();
    }
    TSession::setValue('programs', $programas);
    EscopoAcesso::limparCache();
    try {
        return $fn();
    } finally {
        TSession::setValue('userid', $antes[0]);
        TSession::setValue('programs', $antes[1]);
        EscopoAcesso::limparCache();
    }
}

function eg_com_fixture(callable $fn): void
{
    $f = eg_criar();
    try {
        $fn($f);
    } finally {
        if (TTransaction::get()) {
            TTransaction::rollback();
        }
        eg_limpar($f);
    }
}

/** Saída (HTML/JS) de uma chamada de tela. */
function eg_saida(callable $fn): string
{
    ob_start();
    try {
        $fn();
    } finally {
        $saida = (string) ob_get_clean();
    }
    return $saida;
}

function eg_post(string $classe, array $post): string
{
    $antes = $_POST;
    $_POST = $post;
    try {
        return eg_saida(fn () => (new $classe())->onSave($post));
    } finally {
        $_POST = $antes;
    }
}

test('escopo: perfil e áreas por grupo (Master/Admin sem restrição, gerente só as áreas dele)', function () {
    eg_com_fixture(function (array $f) {
        eg_como($f['master'], function () {
            assertSameValue(EscopoAcesso::MASTER, EscopoAcesso::perfil());
            assertSameValue(null, EscopoAcesso::areaIds());
        });
        eg_como($f['admin'], function () {
            assertSameValue(EscopoAcesso::ADMIN, EscopoAcesso::perfil(), 'Admin vence Gerente');
            assertSameValue(false, EscopoAcesso::restrito());
        });
        eg_como($f['usuarios'][0], function () use ($f) {
            assertSameValue(EscopoAcesso::GERENTE, EscopoAcesso::perfil());
            assertSameValue([$f['areas'][0]], EscopoAcesso::areaIds());
            assertSameValue([$f['vendedores'][0]], EscopoAcesso::vendedorIds());
            assertSameValue($f['gerentes'][0], EscopoAcesso::coletorId());
        });
        eg_como($f['orfao'], function () {
            assertSameValue(EscopoAcesso::GERENTE, EscopoAcesso::perfil());
            assertSameValue([], EscopoAcesso::areaIds(), 'gerente sem cad_coletor vê nada');
            $params = [];
            assertSameValue('1 = 0', EscopoAcesso::condicaoArea('x.area_id', $params));
        });
    });
});

test('escopo: gerente inativo vê nada; área nova vale sem relogin (D5)', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        eg_como($f['usuarios'][0], function () use ($f, $pdo) {
            $pdo->prepare("UPDATE cad_coletor SET ativo = 'N' WHERE coletor_id = ?")->execute([$f['gerentes'][0]]);
            EscopoAcesso::limparCache(); // nova requisição
            assertSameValue([], EscopoAcesso::areaIds());
            $pdo->prepare("UPDATE cad_coletor SET ativo = 'S' WHERE coletor_id = ?")->execute([$f['gerentes'][0]]);

            $pdo->prepare('DELETE FROM cfg_coletor_area WHERE coletor_id = ?')->execute([$f['gerentes'][1]]);
            $pdo->prepare("INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome) VALUES (?, ?, true, 'EG')")->execute([$f['gerentes'][0], $f['areas'][1]]);
            EscopoAcesso::limparCache();
            $areas = EscopoAcesso::areaIds();
            sort($areas);
            assertSameValue([$f['areas'][0], $f['areas'][1]], $areas);
        });
    });
});

test('escopo: condicaoArea gera IN com parâmetros nomeados sem colidir', function () {
    eg_com_fixture(function (array $f) {
        eg_como($f['usuarios'][0], function () use ($f) {
            $params = [':area_id' => 1];
            $sql = EscopoAcesso::condicaoArea('mb.area_id', $params);
            assertSameValue('mb.area_id IN (:escopo_1)', $sql);
            assertSameValue($f['areas'][0], $params[':escopo_1']);
        });
        eg_como($f['admin'], function () {
            $params = [];
            assertSameValue(null, EscopoAcesso::condicaoArea('mb.area_id', $params));
            assertSameValue([], $params);
        });
    });
});

test('escopo: SystemPermission nega escrita nas telas somente leitura e exclusão/edição inline herdadas', function () {
    eg_com_fixture(function (array $f) {
        eg_como($f['usuarios'][0], function () {
            assertSameValue(true, SystemPermission::checkPermission('ExtracaoList', 'onReload'));
            assertSameValue(false, SystemPermission::checkPermission('ExtracaoList', 'onTurnOnOff'));
            assertSameValue(false, SystemPermission::checkPermission('ModalidadeList', 'onDelete'));
            assertSameValue(false, SystemPermission::checkPermission('VendasPorSorteioList', 'onSalvarData'));
            assertSameValue(false, SystemPermission::checkPermission('DescarregoList', 'onProcessarTodas'));
            assertSameValue(false, SystemPermission::checkPermission('GerenteList', 'onTurnOnOff'));
            assertSameValue(true, SystemPermission::checkPermission('GerenteForm', 'onSave'));
            assertSameValue(true, SystemPermission::checkPermission('VendedorForm', 'onSave'));
            assertSameValue(false, SystemPermission::checkPermission('VendedorList', 'onInlineEdit'));
            assertSameValue(false, SystemPermission::checkPermission('TerminalList', 'Delete'));
            // Métodos PHP não diferenciam maiúsculas: a URL não pode contornar as listas.
            assertSameValue(false, SystemPermission::checkPermission('VendedorList', 'ONINLINEEDIT'));
            assertSameValue(false, SystemPermission::checkPermission('TerminalList', 'delete'));
            assertSameValue(false, SystemPermission::checkPermission('ExtracaoList', 'ONTURNONOFF'));
            assertSameValue(true, SystemPermission::checkPermission('ExtracaoList', 'onreload'));
            assertSameValue(false, SystemPermission::checkPermission('AreaExtracaoList', 'onReload'), 'Configurações fora do gerente');
            assertSameValue(false, SystemPermission::checkPermission('ExtracaoForm', 'onSave'));
        });
        eg_como($f['admin'], function () {
            assertSameValue(true, SystemPermission::checkPermission('ExtracaoList', 'onTurnOnOff'));
            assertSameValue(true, SystemPermission::checkPermission('VendedorList', 'onDelete'));
            assertSameValue(false, SystemPermission::checkPermission('VendedorList', 'onInlineEdit'), 'inline só Master');
            assertSameValue(false, SystemPermission::checkPermission('VendedorList', 'oninlineedit'), 'inline só Master, qualquer caixa');
            assertSameValue(false, SystemPermission::checkPermission('ParametrosSistemaList', 'onReload'));
        });
        eg_como($f['master'], function () {
            assertSameValue(true, SystemPermission::checkPermission('SystemUserList', 'onInlineEdit'));
        });
    });
});

test('áreas do gerente: área de outro gerente é recusada; gravar sincroniza área principal e vendedores', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        TTransaction::open('permission');
        try {
            assertThrows(fn () => Gerente::gravarAreas($f['gerentes'][0], [$f['areas'][0], $f['areas'][1]]), 'já tem o gerente');
            assertThrows(fn () => Gerente::gravarAreas($f['gerentes'][0], []), 'ao menos uma área');
            $livres = Gerente::areasDisponiveis($f['gerentes'][0]);
            assertTrue(isset($livres[$f['areas'][0]]) && !isset($livres[$f['areas'][1]]), 'só áreas livres ou dele');
        } finally {
            TTransaction::rollback();
        }

        // B solta a área; A assume as duas.
        $pdo->prepare('DELETE FROM cfg_coletor_area WHERE coletor_id = ?')->execute([$f['gerentes'][1]]);
        TTransaction::open('permission');
        Gerente::gravarAreas($f['gerentes'][0], [$f['areas'][1], $f['areas'][0]]);
        TTransaction::close();

        $areas = $pdo->query("SELECT area_id FROM cfg_coletor_area WHERE coletor_id = {$f['gerentes'][0]} AND ativo ORDER BY area_id")->fetchAll(PDO::FETCH_COLUMN);
        assertSameValue([$f['areas'][0], $f['areas'][1]], array_map('intval', $areas));
        assertSameValue(min($f['areas']), (int) $pdo->query("SELECT area_id FROM cad_coletor WHERE coletor_id = {$f['gerentes'][0]}")->fetchColumn());
        assertSameValue($f['gerentes'][0], (int) $pdo->query("SELECT coletor_id FROM cad_vendedor WHERE vendedor_id = {$f['vendedores'][1]}")->fetchColumn(), 'vendedor segue o gerente da área');

        // O banco também barra dois gerentes ativos na mesma área.
        assertThrows(fn () => $pdo->prepare("INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome) VALUES (?, ?, true, 'EG')")
            ->execute([$f['gerentes'][1], $f['areas'][0]]), 'uq_coletor_area_area_ativa');
    });
});

test('telas: VendedorList e TerminalList do gerente só listam dados das áreas dele', function () {
    eg_com_fixture(function (array $f) {
        eg_como($f['usuarios'][0], function () {
            foreach (['VendedorList' => 'EG VENDEDOR', 'TerminalList' => 'EG-SERIAL'] as $classe => $marca) {
                TSession::setValue($classe . '_filter', null);
                TSession::setValue($classe . '_filters', null);
                $html = eg_saida(function () use ($classe) {
                    $page = new $classe();
                    $page->onReload([]);
                    $page->show();
                });
                assertContainsText($marca . (str_contains($marca, '-') ? '-A-' : ' A '), $html, "{$classe}: dado da área A");
                assertTrue(!str_contains($html, $marca . (str_contains($marca, '-') ? '-B-' : ' B ')), "{$classe}: nada da área B");
            }
        });
    });
});

test('telas: gerente não abre nem grava vendedor/terminal de outra área forjando key ou POST', function () {
    eg_com_fixture(function (array $f) {
        eg_como($f['usuarios'][0], function () use ($f) {
            assertContainsText(EscopoAcesso::MSG_FORA, eg_saida(fn () => (new VendedorForm())->onEdit(['key' => $f['vendedores'][1]])));
            assertContainsText(EscopoAcesso::MSG_FORA, eg_saida(fn () => (new TerminalForm())->onEdit(['key' => $f['terminais'][1]])));

            $nomeB = fx_pdo()->query("SELECT nome FROM cad_vendedor WHERE vendedor_id = {$f['vendedores'][1]}")->fetchColumn();
            $saida = eg_post('VendedorForm', [
                'vendedor_id' => $f['vendedores'][1], 'nome' => 'HACK', 'login' => 'hack_' . uniqid(),
                'area_id' => $f['areas'][0], 'comissao' => '1,00', 'limite_venda' => '1,00', 'exibe_premiacao' => 'S',
            ]);
            assertContainsText(EscopoAcesso::MSG_FORA, $saida);
            assertSameValue($nomeB, fx_pdo()->query("SELECT nome FROM cad_vendedor WHERE vendedor_id = {$f['vendedores'][1]}")->fetchColumn());

            // Vendedor novo numa área que não é dele.
            $saida = eg_post('VendedorForm', [
                'vendedor_id' => '', 'nome' => 'NOVO', 'login' => 'novo_' . uniqid(), 'password' => 'x', 'repassword' => 'x',
                'area_id' => $f['areas'][1], 'comissao' => '1,00', 'limite_venda' => '1,00', 'exibe_premiacao' => 'S',
            ]);
            assertContainsText(EscopoAcesso::MSG_FORA, $saida);

            // Terminal: mover o próprio terminal para vendedor de outra área.
            $saida = eg_post('TerminalForm', [
                'terminal_id' => $f['terminais'][0], 'serial' => 'EG-HACK', 'vendedor_id' => $f['vendedores'][1],
                'tipo' => 'APP', 'multi_usuario' => 'N', 'ativo' => 'S',
            ]);
            assertContainsText(EscopoAcesso::MSG_FORA, $saida);
            assertSameValue($f['vendedores'][0], (int) fx_pdo()->query("SELECT vendedor_id FROM cad_terminal WHERE terminal_id = {$f['terminais'][0]}")->fetchColumn());
        });
    });
});

test('GerenteForm: gerente só muda o próprio login/senha; área e outro gerente intocados', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        eg_como($f['usuarios'][0], function () use ($f, $pdo) {
            // key forjada: abre o próprio cadastro.
            $html = eg_saida(function () use ($f) {
                $page = new GerenteForm();
                $page->onEdit(['key' => $f['gerentes'][1]]);
                $page->show();
            });
            assertContainsText('EG GERENTE A', $html);
            assertTrue(!str_contains($html, 'EG GERENTE B'), 'não carrega o gerente B');

            // POST com o id do outro gerente.
            $saida = eg_post('GerenteForm', ['coletor_id' => $f['gerentes'][1], 'login' => 'eg_hack_' . uniqid(), 'areas' => [$f['areas'][0]]]);
            assertContainsText(EscopoAcesso::MSG_FORA, $saida);

            // Próprio cadastro: muda login; nome, ativo e áreas forjados são ignorados.
            $novo = 'eg_novo_' . uniqid();
            eg_post('GerenteForm', [
                'coletor_id' => $f['gerentes'][0], 'login' => $novo, 'password' => 'Nova@123', 'repassword' => 'Nova@123',
                'nome' => 'OUTRO NOME', 'ativo' => 'N', 'areas' => [$f['areas'][1]],
            ]);
            assertSameValue($novo, $pdo->query("SELECT login FROM system_users WHERE id = {$f['usuarios'][0]}")->fetchColumn());
            assertTrue(password_verify('Nova@123', (string) $pdo->query("SELECT password FROM system_users WHERE id = {$f['usuarios'][0]}")->fetchColumn()), 'senha nova');
            assertSameValue('EG GERENTE A', $pdo->query("SELECT nome FROM cad_coletor WHERE coletor_id = {$f['gerentes'][0]}")->fetchColumn());
            assertSameValue('S', $pdo->query("SELECT ativo FROM cad_coletor WHERE coletor_id = {$f['gerentes'][0]}")->fetchColumn());
            $areas = $pdo->query("SELECT area_id FROM cfg_coletor_area WHERE coletor_id = {$f['gerentes'][0]} AND ativo")->fetchAll(PDO::FETCH_COLUMN);
            assertSameValue([$f['areas'][0]], array_map('intval', $areas));
        });
    });
});

test('GerenteForm: Administrador cria gerente com várias áreas livres e não pega área ocupada', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        eg_como($f['admin'], function () use ($f, $pdo) {
            $saida = eg_post('GerenteForm', [
                'coletor_id' => $f['gerentes'][0], 'nome' => 'EG GERENTE A', 'login' => 'eg_ger_a_' . uniqid(),
                'ativo' => 'S', 'areas' => [$f['areas'][0], $f['areas'][1]],
            ]);
            assertContainsText('já tem o gerente', $saida);

            $pdo->prepare('DELETE FROM cfg_coletor_area WHERE coletor_id = ?')->execute([$f['gerentes'][1]]);
            $login = $pdo->query("SELECT login FROM system_users WHERE id = {$f['usuarios'][0]}")->fetchColumn();
            eg_post('GerenteForm', [
                'coletor_id' => $f['gerentes'][0], 'nome' => 'EG GERENTE A', 'login' => $login,
                'ativo' => 'S', 'areas' => [$f['areas'][0], $f['areas'][1]],
            ]);
            $areas = $pdo->query("SELECT area_id FROM cfg_coletor_area WHERE coletor_id = {$f['gerentes'][0]} AND ativo ORDER BY area_id")->fetchAll(PDO::FETCH_COLUMN);
            assertSameValue([$f['areas'][0], $f['areas'][1]], array_map('intval', $areas));
            $grupos = $pdo->query("SELECT system_group_id FROM system_user_group WHERE system_user_id = {$f['usuarios'][0]}")->fetchAll(PDO::FETCH_COLUMN);
            assertSameValue([SystemGroup::GERENTE_GROUP_ID], array_map('intval', $grupos), 'grupo Gerente sem duplicar');
        });
    });
});

test('GerenteForm: Administrador não troca login/senha de usuário Master ligado a um gerente', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        $original = (int) $pdo->query("SELECT usuario_id FROM cad_coletor WHERE coletor_id = {$f['gerentes'][0]}")->fetchColumn();
        $pdo->exec("UPDATE cad_coletor SET usuario_id = {$f['master']} WHERE coletor_id = {$f['gerentes'][0]}");
        try {
            $antes = $pdo->query("SELECT login || password FROM system_users WHERE id = {$f['master']}")->fetchColumn();
            eg_como($f['admin'], function () use ($f) {
                $saida = eg_post('GerenteForm', [
                    'coletor_id' => $f['gerentes'][0], 'nome' => 'EG GERENTE A', 'login' => 'eg_hack_' . uniqid(),
                    'senha' => 'Hack#12345', 'ativo' => 'S', 'areas' => [$f['areas'][0]],
                ]);
                assertContainsText('Usuário não encontrado', $saida);
            });
            assertSameValue($antes, $pdo->query("SELECT login || password FROM system_users WHERE id = {$f['master']}")->fetchColumn());
        } finally {
            $pdo->exec("UPDATE cad_coletor SET usuario_id = " . ($original ?: 'NULL') . " WHERE coletor_id = {$f['gerentes'][0]}");
        }
    });
});

test('relatórios e operacional: todas as telas do gerente rodam a consulta com o escopo (sem erro de SQL)', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        $extracao = (int) $pdo->query('SELECT extracao_id FROM cad_extracao ORDER BY extracao_id LIMIT 1')->fetchColumn();
        $modalidade = (int) $pdo->query('SELECT modalidade_id FROM cad_modalidade ORDER BY modalidade_id LIMIT 1')->fetchColumn();
        $filtro = [
            'data_ini' => fx_hoje(), 'data_fim' => fx_hoje(), 'data' => fx_hoje(), 'extracao_id' => $extracao,
            'modalidade_id' => $modalidade, 'area_id' => '', 'vendedor_id' => '', 'situacao' => '', 'pago' => '',
            'nsu' => '', 'ordem' => '0', 'tipo_consulta' => '1',
        ];
        $classes = [
            'ConsultaVendasList', 'VendasPorSorteioList', 'PremiacaoList', 'ApuracaoList', 'MapaApostasList',
            'BilheteList', 'DescarregoList', 'MovimentoExtracaoList', 'GeralCaixaJbList', 'GeralFinanceiroList',
            'ColetaList', 'GeralComissaoList', 'MovimentoVendasModalidadeList', 'MovimentoVendasVendedorList', 'MovimentoVendasExtracaoList',
        ];
        eg_como($f['usuarios'][0], function () use ($classes, $filtro) {
            foreach ($classes as $classe) {
                TSession::setValue($classe . '_filter', $filtro);
                $html = eg_saida(function () use ($classe) {
                    $page = new $classe();
                    $page->show();
                });
                assertTrue(!str_contains($html, 'SQLSTATE'), "{$classe}: consulta com escopo sem erro");
                TSession::setValue($classe . '_filter', null);
            }
        });
    });
});

test('GeralCaixaJbList: filtro de área roda sem coluna ambígua (Gerente e Master)', function () {
    eg_com_fixture(function (array $f) {
        foreach ([$f['usuarios'][0], $f['master']] as $uid) {
            eg_como($uid, function () use ($f) {
                TSession::setValue('GeralCaixaJbList_filter', ['data_ini' => fx_hoje(), 'data_fim' => fx_hoje(), 'area_id' => $f['areas'][0]]);
                try {
                    $saida = eg_saida(fn () => (new GeralCaixaJbList())->onReload());
                } finally {
                    TSession::setValue('GeralCaixaJbList_filter', null);
                }
                assertTrue(!str_contains($saida, 'ambiguous'), 'coluna ambígua: ' . strip_tags($saida));
                assertTrue(!str_contains($saida, 'SQLSTATE'), 'erro de SQL: ' . strip_tags($saida));
            });
        }
    });
});

test('relatórios: toda tela de dados do gerente aplica EscopoAcesso no código', function () {
    $raiz = dirname(__DIR__, 2) . '/app/control/';
    $arquivos = [
        'relatorio/ConsultaVendasList', 'relatorio/VendasPorSorteioList', 'premiacao/PremiacaoList', 'relatorio/ApuracaoList',
        'relatorio/MapaApostasList', 'relatorio/BilheteList', 'descarrego/DescarregoList', 'relatorio/MovimentoExtracaoList',
        'relatorio/GeralCaixaJbList', 'relatorio/GeralFinanceiroList', 'relatorio/ColetaList', 'relatorio/GeralComissaoList',
        'relatorio/MovimentoVendasModalidadeList', 'relatorio/MovimentoVendasVendedorList', 'relatorio/MovimentoVendasExtracaoList',
        'vendedor/VendedorList', 'vendedor/VendedorForm', 'terminal/TerminalList', 'terminal/TerminalForm',
        'gerente/GerenteList', 'gerente/GerenteForm',
    ];
    foreach ($arquivos as $a) {
        assertContainsText('EscopoAcesso::', (string) file_get_contents($raiz . $a . '.php'), $a);
    }
});

test('vendas: gerente não vê venda de outra área nem forjando NSU, e não paga prêmio dela', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        $extracao = fx_criar_extracao($pdo, [
            'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S', 'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
        ]);
        try {
            $sorteio = (int) $pdo->query("SELECT sorteio_id FROM mov_sorteio WHERE extracao_id = {$extracao} ORDER BY sorteio_id LIMIT 1")->fetchColumn();
            $modalidade = (int) $pdo->query('SELECT modalidade_id FROM cad_modalidade ORDER BY modalidade_id LIMIT 1')->fetchColumn();
            $st = $pdo->prepare(
                "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                                     bilhete_numero, data_hora, total_bilhete, comissao_valor, cancelado)
                 VALUES (?, ?, ?, ?, 1, ?, 88001, now() AT TIME ZONE 'America/Sao_Paulo', 10, 1, 'N') RETURNING jb_id"
            );
            $st->execute([$f['areas'][1], $f['gerentes'][1], $f['terminais'][1], (string) $sorteio, $f['vendedores'][1]]);
            $jb = (int) $st->fetchColumn();
            $st = $pdo->prepare(
                "INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade, colocao_inicial,
                                             colocao_final, valor_palpites, total_sorteio, comissao_sorteio, sorteado,
                                             sorteado_valor, sorteado_pago, sorteado_colocacao)
                 VALUES (?, ?, ?, '1234', 1, 1, 1, 10, 10, 1, 'S', 50, 'N', '01') RETURNING jb_sorteio_id"
            );
            $st->execute([$jb, $sorteio, $modalidade]);
            $item = (int) $st->fetchColumn();
            $filtro = ['nsu' => (string) $jb, 'data_ini' => '', 'data_fim' => '', 'area_id' => '', 'extracao_id' => '', 'vendedor_id' => '', 'situacao' => '', 'pago' => ''];

            $consulta = function () use ($filtro) {
                $html = '';
                foreach (['ConsultaVendasList', 'PremiacaoList'] as $classe) {
                    TSession::setValue($classe . '_filter', $filtro);
                    $html .= eg_saida(function () use ($classe) {
                        $page = new $classe();
                        $page->onReload([]);
                        $page->show();
                    });
                    TSession::setValue($classe . '_filter', null);
                }
                return $html;
            };

            $marca = 'EG VENDEDOR B';
            eg_como($f['admin'], function () use ($consulta, $marca) {
                // 2 nos combos de vendedor + 2 nas linhas das listagens.
                assertSameValue(4, substr_count($consulta(), $marca), 'controle: admin vê a venda nas duas telas');
            });
            eg_como($f['usuarios'][0], function () use ($consulta, $marca, $item) {
                assertTrue(!str_contains($consulta(), $marca), 'gerente A não vê venda da área B pelo NSU');
                assertContainsText('Venda não encontrada', eg_saida(fn () => (new ConsultaVendasList())->onView(['jb_sorteio_id' => $item])));
                assertContainsText('Premiação não encontrada', eg_saida(fn () => (new PremiacaoList())->onPagar(['jb_sorteio_id' => $item])));
                assertContainsText(EscopoAcesso::MSG_FORA, eg_saida(fn () => (new PremiacaoList())->onConfirmPagar(['jb_sorteio_id' => $item])));
            });
            assertSameValue('N', $pdo->query("SELECT sorteado_pago FROM mov_jb_sorteio WHERE jb_sorteio_id = {$item}")->fetchColumn(), 'prêmio não pago');
        } finally {
            fx_limpar_extracao($pdo, $extracao);
        }
    });
});
