<?php

declare(strict_types=1);

/**
 * Regressões dos defeitos da homologação R1 (DEF-001 a DEF-012 e B101).
 * Plano: docs/exec-plans/active/2026-12-27-homologacao-campo-zooloo-app.md
 */

/** Primeira mensagem de recusa do `validar` (do jogo ou geral), ou null se o carrinho é válido. */
function r1_recusa(PDO $pdo, array $jogos, array $extra = []): ?string
{
    $vendedor = fx_vendedor($pdo);
    $r = BilheteRestService::validar([
        '_auth' => ['id' => $vendedor['usuario_id']],
        'data'  => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => $jogos] + $extra,
    ]);
    return $r['erros'][0]['mensagem'] ?? $r['erro_geral'];
}

function r1_previsao(PDO $pdo, array $jogo): float
{
    $jb = br_registrar($pdo, [$jogo])['jb_id'];
    return (float) $pdo->query("SELECT previsao_premio FROM mov_jb_sorteio WHERE jb_id = {$jb} ORDER BY jb_sorteio_id LIMIT 1")->fetchColumn();
}

test('DEF-001: perfil Vendedor não tem tela de negócio no banco', function () {
    assertSameValue([], array_values(array_diff(pa_programas_do_grupo(SystemGroup::VENDEDOR_GROUP_ID), PA_BASICAS)));
});

test('DEF-001: Vendedor com o programa na sessão continua barrado no servidor', function () {
    eg_com_fixture(function (array $f) {
        fx_pdo()->exec("UPDATE system_user_group SET system_group_id = 5 WHERE system_user_id = {$f['orfao']}");
        eg_como($f['orfao'], function () {
            Adianti\Registry\TSession::setValue('programs', ['VendedorList' => 1, 'VendedorForm' => 1, 'SystemProfileView' => 1]);
            foreach ([['VendedorList', null], ['VendedorList', 'onReload'], ['VendedorForm', 'onSave']] as [$classe, $metodo]) {
                assertSameValue(false, (bool) SystemPermission::checkPermission($classe, $metodo), "{$classe}::{$metodo}");
            }
            assertSameValue(true, (bool) SystemPermission::checkPermission('SystemProfileView'));
        });
        eg_como($f['usuarios'][0], fn () => assertSameValue(true, (bool) SystemPermission::checkPermission('VendedorForm', 'onSave'), 'gerente'));
    });
});

test('DEF-002: extração só aceita Prêmio Máximo de 1 a 10', function () {
    $pdo = fx_pdo();
    $nome = 'R1-' . uniqid();
    $post = fn (string $premio) => [
        'extracao_id' => '', 'extracao_instantanea' => 'N', 'descricao' => $nome, 'descricao_mobile' => 'R1', 'hora_limite' => '23:59',
        'premiacao_maxima' => $premio, 'dia_sorteio_inicial' => date('d/m/Y'), 'ultimo_sorteio_numero' => '', 'calculo_id' => '1',
        'semanas' => ['segunda'], 'ativo' => 'S',
    ];
    $ids = fn () => $pdo->query("SELECT extracao_id FROM cad_extracao WHERE descricao = '{$nome}'")->fetchAll(PDO::FETCH_COLUMN);
    try {
        tl_como_master(function () use ($post, $ids) {
            foreach (['11', '0', ''] as $premio) {
                assertContainsText('de 1 a 10', eg_post('ExtracaoForm', $post($premio)), "premio '{$premio}'");
                assertSameValue([], $ids(), "premio '{$premio}' não grava");
            }
            eg_post('ExtracaoForm', $post('10'));
            assertSameValue(1, count($ids()), '10 grava');
            // A edição direta herdada da lista (só Master) também passa pela regra.
            eg_saida(fn () => (new ExtracaoList())->onInlineEdit(['key' => $ids()[0], 'field' => 'premiacao_maxima', 'value' => '11']));
            assertSameValue(10, (int) fx_pdo()->query("SELECT premiacao_maxima FROM cad_extracao WHERE extracao_id = {$ids()[0]}")->fetchColumn());
            // Cadastro anterior à regra, com 11: dá para desativar, não para reativar.
            fx_pdo()->exec("UPDATE cad_extracao SET premiacao_maxima = 11 WHERE extracao_id = {$ids()[0]}");
            foreach (['desativa', 'não reativa'] as $caso) {
                eg_saida(fn () => (new ExtracaoList())->onTurnOnOff(['extracao_id' => $ids()[0]]));
                assertSameValue('N', fx_pdo()->query("SELECT ativo FROM cad_extracao WHERE extracao_id = {$ids()[0]}")->fetchColumn(), $caso);
            }
        });
    } finally {
        foreach ($ids() as $id) fx_limpar_extracao($pdo, (int) $id);
    }
});

test('DEF-003: lista de cotações abre com cotação de todas as extrações', function () {
    tl_como_master(function (array $f) {
        $pdo = fx_pdo();
        $modalidade = (int) $pdo->query('SELECT MIN(modalidade_id) FROM cad_modalidade')->fetchColumn();
        $extracao = $pdo->query('SELECT extracao_id, descricao FROM cad_extracao ORDER BY extracao_id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        tl_limpar_sessao('AreaCotacaoList');
        $pdo->exec("INSERT INTO cfg_area_cotacao (area_id, extracao_id, modalidade_id, multiplicador)
                    VALUES ({$f['areas'][0]}, NULL, {$modalidade}, 321), ({$f['areas'][0]}, {$extracao['extracao_id']}, {$modalidade}, 322)");
        try {
            $html = tl_tela('AreaCotacaoList', ['area_id' => (string) $f['areas'][0]], fn ($p) => $p->onSearch());
            assertContainsText('321,00', $html);
            assertContainsText('TODAS', $html);
            assertContainsText($extracao['descricao'], $html);
        } finally {
            tl_limpar_sessao('AreaCotacaoList');
            $pdo->exec("DELETE FROM cfg_area_cotacao WHERE area_id = {$f['areas'][0]}");
        }
    });
});

test('DEF-004: área com nome repetido é recusada; editar a própria área passa', function () {
    tl_como_master(function (array $f) {
        $pdo = fx_pdo();
        $nome = $pdo->query("SELECT descricao FROM cad_area WHERE area_id = {$f['areas'][0]}")->fetchColumn();
        $campos = ['ativo' => 'S', 'instantaneo_hora_inicial' => '', 'instantaneo_hora_final' => ''];
        $quantas = fn () => (int) $pdo->query('SELECT COUNT(*) FROM cad_area')->fetchColumn();
        $antes = $quantas();
        assertContainsText('Já existe uma área', eg_post('AreaForm', ['area_id' => '', 'descricao' => ' ' . strtolower($nome) . ' '] + $campos));
        assertContainsText('Já existe uma área', eg_post('AreaForm', ['area_id' => (string) $f['areas'][1], 'descricao' => $nome] + $campos));
        assertSameValue($antes, $quantas());
        eg_saida(fn () => (new AreaList())->onInlineEdit(['key' => $f['areas'][1], 'field' => 'descricao', 'value' => $nome]));
        assertSameValue(1, (int) $pdo->query("SELECT COUNT(*) FROM cad_area WHERE descricao = '{$nome}'")->fetchColumn(), 'edição direta da lista');
        assertContainsText('sucesso', eg_post('AreaForm', ['area_id' => (string) $f['areas'][0], 'descricao' => $nome] + $campos));
    });
});

test('DEF-005: previsão considera o palpite cotado, inclusive nos jogos compostos', function () {
    rn_com_sorteio(['M', 'C', 'MC', 'MI'], function (PDO $pdo, int $sorteio, array $mod) {
        $mult = fn (string $s) => (float) $pdo->query("SELECT multiplicador FROM cad_modalidade WHERE modalidade_id = {$mod[$s]}")->fetchColumn();
        [$m, $c] = [$mult('M'), $mult('C')];
        // Valor que dá R$ 1,00 por combinação: MC cobra duas (milhar e centena), MI de quatro dígitos cobra 24.
        $porCombinacao = ['M' => 1.00, 'MC' => 2.00, 'MI' => 24.00];
        $jogo = fn (string $s, array $p) => bm_jogo($sorteio, $mod[$s], $p, 1, 1, $porCombinacao[$s], false);
        $cotados = [bm_inserir_cotado($pdo, $mod['M'], '1234', 50.0), bm_inserir_cotado($pdo, $mod['C'], '678', 50.0)];
        try {
            assertSameValue($m / 2, r1_previsao($pdo, $jogo('M', ['1234'])), 'só o cotado');
            assertSameValue($m, r1_previsao($pdo, $jogo('M', ['1234', '9999'])), 'o maior prêmio possível entre os palpites');
            assertSameValue($m / 2 + $c, r1_previsao($pdo, $jogo('MC', ['1234'])), 'MC: só a milhar é cotada');
            assertSameValue(max($m / 2 + $c, $m + $c / 2), r1_previsao($pdo, $jogo('MC', ['1234', '5678'])), 'MC: soma do mesmo palpite');
            // A centena 678 sai das duas milhares e a apuração soma as duas linhas: metade + metade.
            $jb = br_registrar($pdo, [bm_jogo($sorteio, $mod['MC'], ['5678', '9678'], 1, 1, 2.00, false)])['jb_id'];
            $item = fn (string $campo) => (float) $pdo->query("SELECT {$campo} FROM mov_jb_sorteio WHERE jb_id = {$jb} ORDER BY jb_sorteio_id LIMIT 1")->fetchColumn();
            assertSameValue($m + $c, $item('previsao_premio'), 'MC: centena repetida');
            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '5678,0000,0000,0000,0000' WHERE sorteio_id = {$sorteio}");
            $pago = $item('sorteado_valor');
            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '' WHERE sorteio_id = {$sorteio}");
            assertSameValue($m + $c, $pago, 'a apuração paga o previsto');
            assertSameValue($m, r1_previsao($pdo, $jogo('MI', ['1234'])), 'MI: os outros arranjos pagam cheio');
            assertSameValue($m, r1_previsao($pdo, $jogo('M', ['4321'])), 'sem cotação nada muda');
        } finally {
            bm_remover_cotados($pdo, $cotados);
        }
    });
});

test('DEF-007: PDF do descarrego sem gravação avisa em vez de abrir vazio', function () {
    assertThrows(fn () => DescarregoList::gravarPdf('/pasta-que-nao-existe/x.pdf', 'conteúdo'), 'Não foi possível gravar o PDF');
    $vazio = sys_get_temp_dir() . '/r1-vazio-' . uniqid() . '.pdf';
    assertThrows(fn () => DescarregoList::gravarPdf($vazio, ''), 'Não foi possível gravar o PDF');
    assertSameValue(false, file_exists($vazio));
});

test('DEF-008: log de acessos abre com acesso sem sessão', function () {
    tl_como_master(function () {
        $pdo = fx_pdo();
        $id = eg_id('system_access_log', 'id');
        $pdo->exec("INSERT INTO system_access_log (id, sessionid, login, login_time) VALUES ({$id}, NULL, 'r1-sem-sessao', '2026-12-27 10:00:00')");
        tl_limpar_sessao('SystemAccessLogList');
        try {
            assertContainsText('r1-sem-sessao', tl_tela('SystemAccessLogList', [], fn ($p) => $p->onReload(['order' => 'id', 'direction' => 'desc'])));
        } finally {
            $pdo->exec("DELETE FROM system_access_log WHERE id = {$id}");
        }
    });
});

test('DEF-009: aposta com base de prêmio zero é recusada com aviso, no validar e no registrar', function () {
    rn_com_sorteio(['M', 'CI'], function (PDO $pdo, int $sorteio, array $mod) {
        $pdo->exec("UPDATE cad_extracao SET premiacao_maxima = 10 WHERE extracao_id = (SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteio})");
        $casos = [
            'milhar 0,02 em dez prêmios'   => bm_jogo($sorteio, $mod['M'], ['5555'], 1, 10, 0.02, true),
            'centena invertida de R$ 1,00' => bm_jogo($sorteio, $mod['CI'], ['0123456789'], 1, 1, 1.00, true),
        ];
        foreach ($casos as $caso => $jogo) {
            $antes = bvl_bilhetes($pdo);
            assertContainsText('Aumente o valor', (string) r1_recusa($pdo, [$jogo]), $caso);
            assertThrows(fn () => br_registrar($pdo, [$jogo]), 'Aumente o valor');
            assertSameValue($antes, bvl_bilhetes($pdo), $caso);
        }
        assertSameValue(null, r1_recusa($pdo, [bm_jogo($sorteio, $mod['M'], ['5555'], 1, 10, 0.10, true)]), 'um centavo por prêmio vende');
    });
});

test('DEF-010: duque, terno e passe só vendem na janela da modalidade', function () {
    rn_com_sorteio(['TG1/3', 'DG1/5', 'DG1/2', 'DD', 'PS1/2'], function (PDO $pdo, int $sorteio, array $mod) {
        // Dez prêmios: quem recusa é a janela da modalidade, não o limite da extração.
        $pdo->exec("UPDATE cad_extracao SET premiacao_maxima = 10 WHERE extracao_id = (SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteio})");
        $recusa = fn (string $s, string $p, int $ini, int $fim) => r1_recusa($pdo, [bm_jogo($sorteio, $mod[$s], [$p], $ini, $fim, 1.00, true)]);
        foreach ([['TG1/3', '01x02x03', 4, 6], ['TG1/3', '01x02x03', 1, 5], ['DG1/5', '01x02', 1, 2], ['DG1/2', '01x02', 2, 3], ['DD', '10x20', 6, 10], ['PS1/2', '01x02', 2, 3]] as $c) {
            assertContainsText('esta modalidade vale do 1º', (string) $recusa(...$c), implode(' ', $c));
            assertThrows(fn () => br_registrar($pdo, [bm_jogo($sorteio, $mod[$c[0]], [$c[1]], $c[2], $c[3], 1.00, true)]), 'esta modalidade vale do 1º');
        }
        foreach ([['TG1/3', '01x02x03', 1, 3], ['DG1/5', '01x02', 1, 5], ['DG1/2', '01x02', 1, 2], ['DD', '10x20', 1, 5], ['PS1/2', '01x02', 1, 2]] as $c) {
            assertSameValue(null, $recusa(...$c), implode(' ', $c));
        }
    });
});

test('DEF-012: validar recusa meio de pagamento bloqueado como o registrar', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        $vendedor = fx_vendedor($pdo);
        $jogos = [bm_jogo($sorteio, fd_modalidade_mb($pdo), ['1234'], 1, 1, 1.00, true)];
        MeioPagamento::bloquear($pdo, MeioPagamento::DINHEIRO, null, (int) $vendedor['vendedor_id']);
        assertContainsText('Dinheiro não está liberado', (string) r1_recusa($pdo, $jogos, ['meio_pagamento' => 'DINHEIRO']));
        assertThrows(fn () => r1_recusa($pdo, $jogos, ['meio_pagamento' => 'CHEQUE']), 'Meio de pagamento inválido');

        // O app valida antes de o vendedor escolher o meio: sem o campo, só recusa se não sobrar nenhum.
        assertSameValue(null, r1_recusa($pdo, $jogos), 'só o Pix liberado');
        assertSameValue(null, r1_recusa($pdo, $jogos, ['meio_pagamento' => 'PIX']));
        MeioPagamento::bloquear($pdo, MeioPagamento::PIX, null, (int) $vendedor['vendedor_id']);
        assertContainsText('Nenhum meio de pagamento', (string) r1_recusa($pdo, $jogos));
    });
});

test('B101: o bloqueio aparece na grade logo depois de salvar', function () {
    tl_como_master(function (array $f) {
        $pdo = fx_pdo();
        $area = $pdo->query("SELECT descricao FROM cad_area WHERE area_id = {$f['areas'][0]}")->fetchColumn();
        $post = ['meio' => 'PIX', 'area_id' => (string) $f['areas'][0], 'vendedor_id' => ''];
        [$antesPost, $antesGet] = [$_POST, $_GET];
        try {
            // Pela URL, como no painel: TPage::show executa o método depois de a tela carregar.
            [$_POST, $_GET] = [$post, ['class' => 'MeioPagamentoList', 'method' => 'onSave']];
            $html = eg_saida(fn () => (new MeioPagamentoList())->show());
            assertContainsText("Área: {$area}", $html);
        } finally {
            [$_POST, $_GET] = [$antesPost, $antesGet];
            $pdo->exec("DELETE FROM cfg_meio_pagamento_bloqueio WHERE area_id = {$f['areas'][0]}");
        }
    });
});
