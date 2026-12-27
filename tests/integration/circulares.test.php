<?php

declare(strict_types=1);

/** B54: avisos da banca ao vendedor (`Circular`, `CircularRestService`, `CircularList`). */

function ci_quando(string $deslocamento): string
{
    return (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->modify($deslocamento)->format('d/m/Y H:i');
}

function ci_salvar(array $campos = []): int
{
    return Circular::salvar(fx_pdo(), $campos + [
        'titulo' => 'Aviso', 'mensagem' => 'Texto', 'area_id' => null, 'inicio' => ci_quando('-1 hour'), 'fim' => null,
    ], 1);
}

/** Duas áreas com um vendedor ativo cada; `usuarios` são os logins deles. Banco sem nenhum aviso. */
function ci_cenario(callable $fn): void
{
    eg_com_fixture(function (array $f) use ($fn) {
        $pdo = fx_pdo();
        $limpar = fn () => $pdo->exec('DELETE FROM mov_circular_leitura; DELETE FROM cad_circular');
        foreach ($f['vendedores'] as $i => $v) {
            $pdo->exec("UPDATE cad_vendedor SET usuario_id = {$f['usuarios'][$i]} WHERE vendedor_id = {$v}");
        }
        $limpar();
        try {
            $fn($pdo, $f);
        } finally {
            $limpar();
        }
    });
}

/** Abre a tela como o Adianti: o método da URL roda dentro de show(), depois da carga da grade. */
function ci_abrir(string $metodo, array $post, array $get = []): string
{
    $antes = [$_GET, $_REQUEST];
    $_GET = ['class' => 'CircularList', 'method' => $metodo] + $get;
    $_REQUEST = $_GET + $post;
    try {
        return tl_tela('CircularList', $post, fn ($p) => null);
    } finally {
        [$_GET, $_REQUEST] = $antes;
    }
}

function ci_pendentes(int $usuario): array
{
    return CircularRestService::pendentes(['_auth' => ['id' => $usuario]])['circulares'];
}

function ci_ler(int $usuario, $id, $versao): array
{
    return CircularRestService::marcarLida(['_auth' => ['id' => $usuario], 'circular_id' => $id, 'versao' => $versao]);
}

function ci_recusa(callable $fn, string $mensagem): void
{
    try {
        $fn();
    } catch (BusinessException $e) {
        assertContainsText($mensagem, $e->getMessage());
        return;
    }
    throw new RuntimeException("não recusou: {$mensagem}");
}

test('circulares: vendedor recebe só as vigentes, globais ou da área dele', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        ci_salvar(['titulo' => 'Vencida', 'inicio' => ci_quando('-2 day'), 'fim' => ci_quando('-1 minute')]);
        ci_salvar(['titulo' => 'Futura', 'inicio' => ci_quando('+5 minute')]);
        ci_salvar(['titulo' => 'Outra área', 'area_id' => $f['areas'][1]]);
        Circular::ativar($pdo, ci_salvar(['titulo' => 'Desativada']), false);
        $area = ci_salvar(['titulo' => 'Da área', 'area_id' => $f['areas'][0], 'fim' => ci_quando('+1 day')]);
        ci_salvar(['titulo' => 'Global', 'mensagem' => "Linha 1\r\nLinha 2", 'inicio' => ci_quando('-3 hour')]);

        $lista = ci_pendentes($f['usuarios'][0]);
        assertSameValue(['Global', 'Da área'], array_column($lista, 'titulo'));
        assertSameValue(['circular_id', 'titulo', 'mensagem', 'inicio', 'versao'], array_keys($lista[1]));
        assertSameValue($area, $lista[1]['circular_id']);
        assertSameValue("Linha 1\nLinha 2", $lista[0]['mensagem']);
        assertSameValue(['Global', 'Outra área'], array_column(ci_pendentes($f['usuarios'][1]), 'titulo'));
    });
});

test('circulares: leitura é por usuário e repetida não muda a primeira', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        ci_salvar();
        [$a, $b] = $f['usuarios'];
        $c = ci_pendentes($a)[0];
        $primeira = ci_ler($a, $c['circular_id'], $c['versao']);
        assertSameValue(['circular_id' => $c['circular_id'], 'lida' => true], $primeira);
        $quando = $pdo->query('SELECT lido_em FROM mov_circular_leitura')->fetchColumn();
        assertSameValue($primeira, ci_ler($a, $c['circular_id'], $c['versao']));
        assertSameValue([$quando], $pdo->query('SELECT lido_em FROM mov_circular_leitura')->fetchAll(PDO::FETCH_COLUMN));
        assertSameValue([], ci_pendentes($a));
        assertSameValue(1, count(ci_pendentes($b)), 'a leitura de um não vale para o outro');
    });
});

test('circulares: marcarLida recusa aviso de outra área, futuro, inexistente e texto trocado', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        [$a, $b] = $f['usuarios'];
        $id = ci_salvar(['area_id' => $f['areas'][1]]);
        $versao = ci_pendentes($b)[0]['versao'];
        ci_recusa(fn () => ci_ler($a, $id, $versao), 'Aviso não encontrado');
        ci_recusa(fn () => ci_ler($b, 0, $versao), 'Aviso não encontrado');
        ci_recusa(fn () => ci_ler($b, ['x'], $versao), 'Aviso não encontrado');
        ci_recusa(fn () => ci_ler($b, 99999999999, $versao), 'Aviso não encontrado');

        ci_salvar(['circular_id' => $id, 'mensagem' => 'Corrigido', 'area_id' => $f['areas'][1]]);
        ci_recusa(fn () => ci_ler($b, $id, $versao), 'O aviso mudou');
        ci_recusa(fn () => ci_ler($b, $id, null), 'O aviso mudou');
        $atual = ci_pendentes($b)[0]['versao'];
        ci_salvar(['circular_id' => $id, 'mensagem' => 'Corrigido', 'area_id' => $f['areas'][1], 'inicio' => ci_quando('+1 hour')]);
        ci_recusa(fn () => ci_ler($b, $id, $atual), 'Aviso não encontrado');
        assertSameValue(0, (int) $pdo->query('SELECT COUNT(*) FROM mov_circular_leitura')->fetchColumn());
    });
});

test('circulares: aviso que venceu com a tela aberta ainda aceita o "Li"', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        $id = ci_salvar();
        $c = ci_pendentes($f['usuarios'][0])[0];
        Circular::ativar($pdo, $id, false);
        assertSameValue(true, ci_ler($f['usuarios'][0], $id, $c['versao'])['lida']);
    });
});

test('circulares: sem usuário é recusa; coletor sem vendedor ativo não recebe aviso', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        $id = ci_salvar();
        ci_recusa(fn () => CircularRestService::pendentes([]), 'Usuário não autenticado');
        ci_recusa(fn () => CircularRestService::marcarLida(['circular_id' => $id]), 'Usuário não autenticado');
        assertSameValue([], ci_pendentes($f['orfao']));
        ci_recusa(fn () => ci_ler($f['orfao'], $id, 'x'), 'Vendedor não encontrado');
        $pdo->exec("UPDATE cad_vendedor SET ativo = 'N' WHERE vendedor_id = {$f['vendedores'][0]}");
        assertSameValue([], ci_pendentes($f['usuarios'][0]));
    });
});

test('circulares: aviso lido só muda o fim e o ativo; não é apagado', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        $dados = ['titulo' => 'T', 'mensagem' => 'M', 'area_id' => null, 'inicio' => ci_quando('-1 hour'), 'fim' => null];
        $id = ci_salvar($dados);
        $c = ci_pendentes($f['usuarios'][0])[0];
        ci_ler($f['usuarios'][0], $id, $c['versao']);
        foreach ([['titulo' => 'X'], ['mensagem' => 'X'], ['area_id' => $f['areas'][0]], ['inicio' => ci_quando('-2 hour')]] as $troca) {
            ci_recusa(fn () => ci_salvar($troca + $dados + ['circular_id' => $id]), 'já foi lido');
        }
        ci_recusa(fn () => Circular::excluir($pdo, $id), 'já foi lido');
        $fim = ci_quando('+1 day');
        assertSameValue($id, ci_salvar(['fim' => $fim] + $dados + ['circular_id' => $id]));
        Circular::ativar($pdo, $id, false);
        Circular::ativar($pdo, $id, false); // o segundo administrador que desativa não reativa
        $linha = $pdo->query("SELECT titulo, to_char(fim, 'DD/MM/YYYY HH24:MI') AS fim, ativo FROM cad_circular")->fetch();
        assertSameValue(['titulo' => 'T', 'fim' => $fim, 'ativo' => 'N'], $linha);

        $outra = ci_salvar();
        Circular::excluir($pdo, $outra);
        assertSameValue(1, (int) $pdo->query('SELECT COUNT(*) FROM cad_circular')->fetchColumn(), 'sem leitura, apaga');
    });
});

test('circulares: cadastro valida texto, área e vigência', function () {
    ci_cenario(function (PDO $pdo) {
        ci_recusa(fn () => ci_salvar(['titulo' => '  ']), 'título');
        ci_recusa(fn () => ci_salvar(['titulo' => str_repeat('á', 101)]), 'título');
        ci_recusa(fn () => ci_salvar(['mensagem' => '']), 'mensagem');
        ci_recusa(fn () => ci_salvar(['mensagem' => str_repeat('á', 1001)]), 'mensagem');
        ci_recusa(fn () => ci_salvar(['inicio' => '']), 'início');
        ci_recusa(fn () => ci_salvar(['inicio' => '31/02/2027 10:00']), 'início');
        ci_recusa(fn () => ci_salvar(['fim' => 'amanhã']), 'fim');
        ci_recusa(fn () => ci_salvar(['fim' => '0']), 'fim');
        ci_recusa(fn () => ci_salvar(['fim' => ci_quando('-2 hour')]), 'depois do início');
        ci_recusa(fn () => ci_salvar(['area_id' => 987654321]), 'Área não encontrada');
        foreach (['abc', '1x', '-1', '0', ['1'], '99999999999'] as $area) {
            ci_recusa(fn () => ci_salvar(['area_id' => $area]), 'Área não encontrada');
        }
        ci_recusa(fn () => ci_salvar(['circular_id' => 987654321]), 'Aviso não encontrado');
        ci_recusa(fn () => Circular::ativar($pdo, 987654321, true), 'Aviso não encontrado');
        assertSameValue(0, (int) $pdo->query('SELECT COUNT(*) FROM cad_circular')->fetchColumn());
        ci_salvar(['titulo' => str_repeat('á', 100), 'mensagem' => str_repeat('á', 1000)]);
    });
});

test('circulares: painel cria, lista com leituras, edita, desativa e exclui', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        eg_como($f['admin'], function () use ($pdo, $f) {
            tl_tela('CircularList', [], fn ($p) => null); // abre a tela: cria o token da sessão
            $token = ['token' => \Adianti\Registry\TSession::getValue('CircularList_token')];
            $post = $token + ['circular_id' => '', 'titulo' => 'Banca <b>fechada</b>', 'mensagem' => 'Dia 1º', 'area_id' => (string) $f['areas'][0],
                     'inicio' => '01/01/2026 08:30', 'fim' => ''];
            $html = ci_abrir('onSave', $post, $token);
            assertContainsText('Confirme pela tela', eg_post('CircularList', ['token' => 'forjado'] + $post));
            $linha = $pdo->query('SELECT * FROM cad_circular')->fetch();
            assertSameValue(1, (int) $pdo->query('SELECT COUNT(*) FROM cad_circular')->fetchColumn());
            assertSameValue(['2026-01-01 08:30:00', null, $f['admin']], [$linha['inicio'], $linha['fim'], (int) $linha['usuario_id']]);
            assertContainsText('Banca &lt;b&gt;fechada&lt;/b&gt;', $html);
            assertContainsText('Vigente', $html);
            $id = (int) $linha['circular_id'];

            $c = ci_pendentes($f['usuarios'][0])[0];
            ci_ler($f['usuarios'][0], $id, $c['versao']);
            $html = tl_tela('CircularList', [], fn ($p) => $p->onEdit(['circular_id' => $id]));
            assertContainsText('01/01/2026 08:30', $html);
            assertContainsText('já foi lido', eg_post('CircularList', ['circular_id' => (string) $id, 'titulo' => 'Outro'] + $post));

            // Data que não existe não pode virar outra ao passar pelo formulário.
            assertContainsText('início', eg_post('CircularList', ['inicio' => '31/02/2027 10:00'] + $post));
            assertSameValue(1, (int) $pdo->query('SELECT COUNT(*) FROM cad_circular')->fetchColumn());

            assertContainsText('Desativar este aviso', eg_saida(fn () => CircularList::onAtivar(['circular_id' => $id, 'ativo' => 'S'])));
            foreach ([[], ['token' => 'forjado']] as $forjado) { // link de fora não altera
                $saida = eg_saida(fn () => CircularList::onConfirmAtivar(['circular_id' => $id, 'ativar' => 'N'] + $forjado));
                assertContainsText('Confirme pela tela', $saida);
                assertContainsText('Confirme pela tela', eg_saida(fn () => CircularList::onConfirmExcluir(['circular_id' => $id] + $forjado)));
            }
            assertSameValue('S', $pdo->query('SELECT ativo FROM cad_circular')->fetchColumn());
            eg_saida(fn () => CircularList::onConfirmAtivar(['circular_id' => $id, 'ativar' => 'N'] + $token));
            assertContainsText('Desativado', tl_tela('CircularList', [], fn ($p) => $p->onReload([])));
            assertContainsText('Ativar este aviso', eg_saida(fn () => CircularList::onAtivar(['circular_id' => $id, 'ativo' => 'N'])));
            assertContainsText('Excluir', eg_saida(fn () => CircularList::onExcluir(['circular_id' => $id])));
            assertContainsText('já foi lido', eg_saida(fn () => CircularList::onConfirmExcluir(['circular_id' => $id] + $token)));
            assertContainsText('Aviso não encontrado', eg_saida(fn () => (new CircularList())->onEdit(['circular_id' => 987654321])));

            $pdo->exec('DELETE FROM mov_circular_leitura');
            eg_saida(fn () => CircularList::onConfirmExcluir(['circular_id' => $id] + $token));
            assertSameValue(0, (int) $pdo->query('SELECT COUNT(*) FROM cad_circular')->fetchColumn());
        });
    });
});

test('circulares: só Master e Administrador abrem a tela', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        foreach ([[$f['master'], true], [$f['admin'], true], [$f['usuarios'][0], false]] as [$uid, $abre]) {
            eg_como($uid, fn () => assertSameValue($abre, SystemPermission::checkPermission('CircularList', 'onSave')));
        }
    });
});

test('circulares: edição do texto espera a leitura em gravação e depois é recusada', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        $id = ci_salvar();
        $versao = ci_pendentes($f['usuarios'][0])[0]['versao'];
        $leitura = fd_outra_conexao();
        $leitura->beginTransaction();
        Circular::marcarLida($leitura, $id, $versao, $f['usuarios'][0], $f['areas'][0]);

        $editar = function () use ($pdo, $id) {
            $pdo->beginTransaction();
            try {
                $pdo->exec("SET LOCAL lock_timeout = '300ms'");
                ci_salvar(['circular_id' => $id, 'mensagem' => 'Outro texto']);
            } finally {
                $pdo->rollBack();
            }
        };
        assertThrows($editar, 'lock timeout');
        $leitura->commit();
        ci_recusa($editar, 'já foi lido');
    });
});

test('circulares: rest.php exige token e devolve o envelope', function () {
    ci_cenario(function (PDO $pdo, array $f) {
        ci_salvar(['titulo' => 'Pelo HTTP']);
        seg_com_servidor([], function ($pedir) use ($f) {
            $corpo = ['class' => 'CircularRestService', 'method' => 'pendentes'];
            assertSameValue(401, $pedir('rest.php', $corpo)['http']);
            [$http, $r] = er_resposta($pedir, ['CircularRestService', 'pendentes', []], er_bearer($f['usuarios'][0]));
            assertSameValue([200, 'success', 'Pelo HTTP'], [$http, $r['status'], $r['data']['circulares'][0]['titulo']]);
            [$http, $r] = er_resposta($pedir, ['CircularRestService', 'marcarLida', ['circular_id' => 0]], er_bearer($f['usuarios'][0]));
            assertSameValue([422, 'Aviso não encontrado.'], [$http, $r['data']]);
        });
    });
});
