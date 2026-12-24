<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

/**
 * Paridade do Descarrego (DescarregoList) com o legado allsystem:
 *   DescarregojbService.gettAllDescarregoJb / processarPalpites / processarPalpitesAgrupado /
 *   processarTodosPalpites (+ DescarregojbResource e a tela descarrego-jb).
 *
 * Regras cobertas (todas existem no legado):
 *  - excesso = SUM(valor_palpite) - limite, só quando SUM > limite e limite <> 0
 *  - limite: cfg_extracao_descarga da extração; senão cad_modalidade.limite_descarga
 *  - bilhete cancelado fora da soma; filtro por data, extração e (opcional) área
 *  - uma linha por colocação jogada ("MB 1234 1P" ... "10P"); agrupada: uma linha "PP" somando
 *  - processar marca processado_colocacao_NN = 'S' nas apostas não canceladas que jogaram a colocação
 *    e grava o histórico em data_jb_sort_palpite (usuário, data/hora)
 *  - processar uma colocação não mexe nas outras
 *  - processar todas zera os pendentes; processadas passam para "Descarregadas"
 */

function ds_pdo(): PDO
{
    return fx_pdo();
}

/** Extração + sorteio aberto (padrão: daqui a 40 dias); roda $fn($pdo, $extracaoId, $sorteioId, $data). */
function ds_com_sorteio(callable $fn, ?string $situacao = 'A', int $dias = 40): void
{
    $pdo = ds_pdo();
    $id = fx_criar_extracao($pdo, [
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S',
        'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
    ]);
    $data = fx_hoje($dias);
    try {
        // geração automática de sorteios abertos não importa aqui: apaga e cria o nosso
        $pdo->prepare("DELETE FROM mov_sorteio WHERE extracao_id = ?")->execute([$id]);
        $stmt = $pdo->prepare(
            "INSERT INTO mov_sorteio (extracao_id, data_sorteio, hora_sorteio, sorteio_numero, situacao, numeros_sorteados)
             VALUES (?, ?, '00:00:01', 777001, ?, '') RETURNING sorteio_id"
        );
        $stmt->execute([$id, $data, $situacao]);
        $sorteioId = (int) $stmt->fetchColumn();
        $fn($pdo, $id, $sorteioId, $data);
    } finally {
        $pdo->prepare("DELETE FROM system_change_log WHERE class_name = 'DescarregoList' AND newvalue LIKE ?")
            ->execute(["%extracao={$id};%"]);
        $pdo->prepare('DELETE FROM cfg_extracao_descarga WHERE extracao_id = ?')->execute([$id]);
        fx_limpar_extracao($pdo, $id);
        TSession::setValue('DescarregoList_filter', null);
        TSession::setValue('DescarregoList_filter_data', null);
    }
}

function ds_modalidade(PDO $pdo): int
{
    $id = (int) $pdo->query(
        "SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
         WHERE trim(j.abreviacao) IN ('MB', 'MBP') ORDER BY m.modalidade_id LIMIT 1"
    )->fetchColumn();
    if (!$id) {
        throw new RuntimeException('banco teste sem modalidade Milhar Brinde');
    }
    return $id;
}

function ds_abreviacao(PDO $pdo, int $modalidadeId): string
{
    return trim((string) $pdo->query(
        "SELECT j.abreviacao FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id WHERE m.modalidade_id = {$modalidadeId}"
    )->fetchColumn());
}

function ds_outra_area(PDO $pdo, int $areaId): int
{
    $id = (int) $pdo->query("SELECT area_id FROM cad_area WHERE area_id <> {$areaId} ORDER BY area_id LIMIT 1")->fetchColumn();
    if (!$id) {
        throw new RuntimeException('banco teste precisa de 2 áreas');
    }
    return $id;
}

function ds_limite(PDO $pdo, int $extracaoId, int $modalidadeId, string $limite): void
{
    $pdo->prepare('INSERT INTO cfg_extracao_descarga (limite_descarga, extracao_id, modalidade_id) VALUES (?, ?, ?)')
        ->execute([$limite, $extracaoId, $modalidadeId]);
}

/**
 * Aposta de $valor no palpite, na área informada. O trigger gera mov_jb_sort_palpite (1P jogada);
 * $colocacoes > 1 liga também 02..N na linha gerada.
 * @return array{jb_id:int, palpite_id:int}
 */
function ds_aposta(PDO $pdo, int $sorteioId, int $areaId, string $valor, string $palpite = '1234', int $colocacoes = 1, string $cancelado = 'N'): array
{
    static $numero = 880000;
    $v = fx_vendedor($pdo);
    $terminal = (int) $pdo->query('SELECT terminal_id FROM cad_terminal ORDER BY terminal_id LIMIT 1')->fetchColumn();
    $modalidade = ds_modalidade($pdo);

    $stmt = $pdo->prepare(
        "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                             bilhete_numero, data_hora, total_bilhete, comissao_valor, cancelado)
         VALUES (?, ?, ?, ?, 1, ?, ?, now() AT TIME ZONE 'America/Sao_Paulo', ?, 0, ?) RETURNING jb_id"
    );
    $stmt->execute([$areaId, $v['coletor_id'], $terminal, (string) $sorteioId, $v['vendedor_id'], ++$numero, $valor, $cancelado]);
    $jbId = (int) $stmt->fetchColumn();

    $pdo->prepare(
        "INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade, colocao_inicial, colocao_final,
                                     valor_palpites, total_sorteio, comissao_sorteio, sorteado_valor, previsao_premio)
         VALUES (?, ?, ?, ?, 1, 1, 1, ?, ?, 0, 0, 0)"
    )->execute([$jbId, $sorteioId, $modalidade, $palpite, $valor, $valor]);

    $palpiteId = (int) $pdo->query("SELECT jb_palpites_id FROM mov_jb_sort_palpite WHERE jb_id = {$jbId}")->fetchColumn();
    if (!$palpiteId) {
        throw new RuntimeException('trigger não gerou mov_jb_sort_palpite');
    }
    for ($c = 2; $c <= $colocacoes; $c++) {
        $col = str_pad((string) $c, 2, '0', STR_PAD_LEFT);
        $pdo->exec("UPDATE mov_jb_sort_palpite SET jogou_colocacao_{$col} = 'S' WHERE jb_palpites_id = {$palpiteId}");
    }
    return ['jb_id' => $jbId, 'palpite_id' => $palpiteId];
}

/** Executa a consulta real da tela. @return array<int,array<string,mixed>> */
function ds_lista(PDO $pdo, int $extracaoId, string $data, bool $processados, bool $agrupado, ?int $area = null): array
{
    $sql = DescarregoList::getDescarregoQuery($processados, $agrupado, $area !== null);
    $stmt = $pdo->prepare($sql);
    $params = [':dataSorteio' => $data, ':extracao' => $extracaoId];
    if ($area !== null) {
        $params[':area'] = $area;
    }
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** @return string[] rótulos "jogou" ordenados */
function ds_jogou(array $linhas): array
{
    $r = array_map(fn ($l) => $l['jogou'], $linhas);
    sort($r);
    return $r;
}

/** data_jb_sort_palpite.id_usuario tem FK para system_users: usa um usuário que existe. */
function ds_usuario_id(): int
{
    return (int) ds_pdo()->query('SELECT MIN(id) FROM system_users')->fetchColumn();
}

function ds_processar(PDO $pdo, int $extracaoId, string $data, string $palpite, string $colocacao): int
{
    return DescarregoList::executarProcessamento(
        $pdo, $data, $extracaoId, ds_abreviacao($pdo, ds_modalidade($pdo)), $palpite, $colocacao, ds_usuario_id(), 'USUARIO TESTE'
    );
}

/** Renderiza a tela já filtrada, no modo pedido. */
function ds_tela(int $extracaoId, string $data, string $modo, ?int $area = null): string
{
    $filtro = ['data' => $data, 'area_id' => $area ?? '', 'extracao_id' => $extracaoId, 'tipo_consulta' => $modo];
    TSession::setValue('DescarregoList_filter', $filtro);
    TSession::setValue('DescarregoList_filter_data', (object) $filtro);
    ob_start();
    try {
        $page = new DescarregoList();
        $page->onReload([]);
        $page->show();
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
}

/** Roda um método da tela (onProcessarTodas / onProcessarItem) com sessão de usuário e devolve o HTML. */
function ds_acao(int $extracaoId, string $data, string $metodo, array $param = [], string $modo = DescarregoList::MODO_PENDENTE_DETALHADA, ?int $area = null): string
{
    $filtro = ['data' => $data, 'area_id' => $area ?? '', 'extracao_id' => $extracaoId, 'tipo_consulta' => $modo];
    TSession::setValue('DescarregoList_filter', $filtro);
    TSession::setValue('DescarregoList_filter_data', (object) $filtro);
    // mesmas chaves que ApplicationAuthenticationService grava no login
    TSession::setValue('userid', ds_usuario_id());
    TSession::setValue('username', 'USUARIO TESTE');
    TSession::setValue('login', 'usuario.teste');
    EscopoAcesso::limparCache();
    ob_start();
    try {
        $page = new DescarregoList();
        $page->$metodo($param);
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
}

// ---------------------------------------------------------------------------------------------
// Consulta de pendentes (gettAllDescarregoJb com consultar_processados = false)
// ---------------------------------------------------------------------------------------------

test('descarrego: apostado = soma das apostas menos o limite, rótulo "MB palpite 1P"', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        ds_limite($pdo, $ext, $mod, '10.00');
        ds_aposta($pdo, $sorteio, $area, '6.00');
        ds_aposta($pdo, $sorteio, $area, '7.00');

        $linhas = ds_lista($pdo, $ext, $data, false, false);
        assertSameValue(1, count($linhas));
        assertSameValue(ds_abreviacao($pdo, $mod) . ' 1234 1P', $linhas[0]['jogou']);
        assertSameValue('3.00', number_format((float) $linhas[0]['apostado'], 2, '.', ''));
        assertSameValue('jogou_colocacao_01', $linhas[0]['colocacao']);
        assertSameValue('1234', $linhas[0]['palpite']);
        assertSameValue('A', trim((string) $linhas[0]['situacao']));
    });
});

test('descarrego: soma igual ou menor que o limite não aparece (HAVING SUM > limite)', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        ds_aposta($pdo, $sorteio, $area, '4.00', '1111');
        ds_aposta($pdo, $sorteio, $area, '6.00', '1111');   // soma 10 == limite
        ds_aposta($pdo, $sorteio, $area, '3.00', '2222');   // soma 3 < limite

        assertSameValue([], ds_lista($pdo, $ext, $data, false, false));
    });
});

test('descarrego: limite 0 em cfg_extracao_descarga desliga o descarrego do jogo (limite_descarga <> 0)', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '0');
        ds_aposta($pdo, $sorteio, $area, '500.00');

        assertSameValue([], ds_lista($pdo, $ext, $data, false, false));
    });
});

test('descarrego: sem cfg_extracao_descarga vale cad_modalidade.limite_descarga; cfg da extração tem precedência', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        $original = $pdo->query("SELECT limite_descarga FROM cad_modalidade WHERE modalidade_id = {$mod}")->fetchColumn();
        try {
            ds_aposta($pdo, $sorteio, $area, '8.00');

            $pdo->exec("UPDATE cad_modalidade SET limite_descarga = 5 WHERE modalidade_id = {$mod}");
            $linhas = ds_lista($pdo, $ext, $data, false, false);
            assertSameValue(1, count($linhas), 'limite da modalidade (5) deve gerar excesso de 3');
            assertSameValue('3.00', number_format((float) $linhas[0]['apostado'], 2, '.', ''));

            ds_limite($pdo, $ext, $mod, '20.00');
            assertSameValue([], ds_lista($pdo, $ext, $data, false, false), 'cfg da extração (20) vence o da modalidade');
        } finally {
            $pdo->prepare('UPDATE cad_modalidade SET limite_descarga = ? WHERE modalidade_id = ?')->execute([$original, $mod]);
        }
    });
});

test('descarrego: bilhete cancelado não entra na soma', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        ds_aposta($pdo, $sorteio, $area, '8.00');
        ds_aposta($pdo, $sorteio, $area, '8.00', '1234', 1, 'S'); // cancelado

        assertSameValue([], ds_lista($pdo, $ext, $data, false, false), '8 ativo < 10; o cancelado não conta');
    });
});

test('descarrego: filtra por data e extração do sorteio', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '1.00');
        ds_aposta($pdo, $sorteio, $area, '5.00');

        assertSameValue(1, count(ds_lista($pdo, $ext, $data, false, false)));
        assertSameValue([], ds_lista($pdo, $ext, fx_hoje(41), false, false), 'outra data');
        assertSameValue([], ds_lista($pdo, $ext + 100000, $data, false, false), 'outra extração');
    });
});

test('descarrego: filtro de área restringe a soma; sem área soma todas (TODAS)', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $areaA = fx_vendedor($pdo)['area_id'];
        $areaB = ds_outra_area($pdo, $areaA);
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        ds_aposta($pdo, $sorteio, $areaA, '6.00');
        ds_aposta($pdo, $sorteio, $areaB, '6.00');

        $todas = ds_lista($pdo, $ext, $data, false, false);
        assertSameValue(1, count($todas));
        assertSameValue('2.00', number_format((float) $todas[0]['apostado'], 2, '.', ''), 'TODAS: 12 - 10');
        assertSameValue([], ds_lista($pdo, $ext, $data, false, false, $areaA), 'área A: 6 < 10');
        assertSameValue([], ds_lista($pdo, $ext, $data, false, false, $areaB), 'área B: 6 < 10');
    });
});

test('descarrego: uma linha por colocação jogada na detalhada; agrupada soma tudo numa linha PP', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        $abrev = ds_abreviacao($pdo, $mod);
        ds_limite($pdo, $ext, $mod, '10.00');
        ds_aposta($pdo, $sorteio, $area, '12.00', '1234', 3); // jogou 1P, 2P, 3P

        $det = ds_lista($pdo, $ext, $data, false, false);
        assertSameValue(["{$abrev} 1234 1P", "{$abrev} 1234 2P", "{$abrev} 1234 3P"], ds_jogou($det));
        foreach ($det as $l) {
            assertSameValue('2.00', number_format((float) $l['apostado'], 2, '.', ''));
        }
        $cols = array_map(fn ($l) => $l['colocacao'], $det);
        sort($cols);
        assertSameValue(['jogou_colocacao_01', 'jogou_colocacao_02', 'jogou_colocacao_03'], $cols);

        $agr = ds_lista($pdo, $ext, $data, false, true);
        assertSameValue(1, count($agr));
        assertSameValue("{$abrev} 1234 PP", $agr[0]['jogou']);
        assertSameValue('jogou_colocacao_PP', $agr[0]['colocacao']);
        assertSameValue('6.00', number_format((float) $agr[0]['apostado'], 2, '.', ''), 'agrupada = soma dos excessos 3 x 2');
    });
});

test('descarrego: ordena por apostado decrescente e depois por jogo', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '1.00');
        ds_aposta($pdo, $sorteio, $area, '3.00', '1111');   // excesso 2
        ds_aposta($pdo, $sorteio, $area, '9.00', '2222');   // excesso 8
        ds_aposta($pdo, $sorteio, $area, '3.00', '0999');   // excesso 2 (desempata por jogou)

        $palpites = array_map(fn ($l) => $l['palpite'], ds_lista($pdo, $ext, $data, false, false));
        assertSameValue(['2222', '0999', '1111'], $palpites);
    });
});

// ---------------------------------------------------------------------------------------------
// Processar (processarPalpites) e histórico (data_jb_sort_palpite)
// ---------------------------------------------------------------------------------------------

test('descarrego: processar marca todas as apostas do palpite, grava histórico e move para descarregadas', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        ds_limite($pdo, $ext, $mod, '10.00');
        $a = ds_aposta($pdo, $sorteio, $area, '6.00');
        $b = ds_aposta($pdo, $sorteio, $area, '7.00');
        $outro = ds_aposta($pdo, $sorteio, $area, '5.00', '9999');

        $afetadas = ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_01');
        assertSameValue(2, $afetadas, 'UPDATE atinge as 2 apostas do palpite 1234');

        foreach ([$a, $b] as $ap) {
            assertSameValue('S', trim((string) $pdo->query("SELECT processado_colocacao_01 FROM mov_jb_sort_palpite WHERE jb_palpites_id = {$ap['palpite_id']}")->fetchColumn()));
            $hist = $pdo->query("SELECT id_usuario, nome, data_hora FROM data_jb_sort_palpite WHERE jb_palpites_id = {$ap['palpite_id']}")->fetchAll();
            assertSameValue(1, count($hist));
            assertSameValue(ds_usuario_id(), (int) $hist[0]['id_usuario']);
            assertSameValue('USUARIO TESTE', $hist[0]['nome']);
            assertTrue($hist[0]['data_hora'] !== null);
        }
        assertSameValue('N', trim((string) $pdo->query("SELECT processado_colocacao_01 FROM mov_jb_sort_palpite WHERE jb_palpites_id = {$outro['palpite_id']}")->fetchColumn()), 'outro palpite intacto');
        assertSameValue(0, (int) $pdo->query("SELECT count(*) FROM data_jb_sort_palpite WHERE jb_palpites_id = {$outro['palpite_id']}")->fetchColumn());

        assertSameValue([], ds_lista($pdo, $ext, $data, false, false), 'saiu dos pendentes');

        $feitas = ds_lista($pdo, $ext, $data, true, false);
        assertSameValue(1, count($feitas));
        assertSameValue('3.00', number_format((float) $feitas[0]['apostado'], 2, '.', ''));
        assertSameValue('USUARIO TESTE', $feitas[0]['nome']);
        assertTrue($feitas[0]['data_hora'] !== null);
    });
});

test('descarrego: processar uma colocação não mexe nas demais', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        $abrev = ds_abreviacao($pdo, $mod);
        ds_limite($pdo, $ext, $mod, '10.00');
        $ap = ds_aposta($pdo, $sorteio, $area, '12.00', '1234', 2);

        ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_01');

        $row = $pdo->query("SELECT processado_colocacao_01 AS p1, processado_colocacao_02 AS p2 FROM mov_jb_sort_palpite WHERE jb_palpites_id = {$ap['palpite_id']}")->fetch();
        assertSameValue('S', trim($row['p1']));
        assertSameValue('N', trim($row['p2']));
        assertSameValue(["{$abrev} 1234 2P"], ds_jogou(ds_lista($pdo, $ext, $data, false, false)), '2P continua pendente');
        assertSameValue(["{$abrev} 1234 1P"], ds_jogou(ds_lista($pdo, $ext, $data, true, false)), '1P descarregada');
    });
});

test('descarrego: colocação desconhecida não altera nada e devolve 0', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '1.00');
        $ap = ds_aposta($pdo, $sorteio, $area, '5.00');

        assertSameValue(0, ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_11'));
        assertSameValue(0, ds_processar($pdo, $ext, $data, '1234', "jogou_colocacao_01'; DROP TABLE x;--"));
        assertSameValue(0, (int) $pdo->query("SELECT count(*) FROM data_jb_sort_palpite WHERE jb_palpites_id = {$ap['palpite_id']}")->fetchColumn());
        assertSameValue(1, count(ds_lista($pdo, $ext, $data, false, false)));
    });
});

test('descarrego: descarregadas não duplicam a soma quando o histórico tem várias linhas do mesmo palpite (DISTINCT ON)', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        ds_limite($pdo, $ext, $mod, '10.00');
        $ap = ds_aposta($pdo, $sorteio, $area, '12.00', '1234', 2);

        ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_01');
        ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_02');
        assertSameValue(2, (int) $pdo->query("SELECT count(*) FROM data_jb_sort_palpite WHERE jb_palpites_id = {$ap['palpite_id']}")->fetchColumn(), 'histórico: 1 linha por processamento');

        $det = ds_lista($pdo, $ext, $data, true, false);
        assertSameValue(2, count($det));
        foreach ($det as $l) {
            assertSameValue('2.00', number_format((float) $l['apostado'], 2, '.', ''), 'sem duplicar por causa do histórico');
        }
        $agr = ds_lista($pdo, $ext, $data, true, true);
        assertSameValue(1, count($agr));
        assertSameValue('4.00', number_format((float) $agr[0]['apostado'], 2, '.', ''));
    });
});

// ---------------------------------------------------------------------------------------------
// Ações da tela: Processar (detalhada e agrupada) e Processar Todas
// ---------------------------------------------------------------------------------------------

test('descarrego: tela — Processar (detalhada) processa só a colocação do item', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        $abrev = ds_abreviacao($pdo, $mod);
        ds_limite($pdo, $ext, $mod, '10.00');
        ds_aposta($pdo, $sorteio, $area, '12.00', '1234', 2);

        $saida = ds_acao($ext, $data, 'onProcessarItem', [
            'data_sorteio' => $data, 'extracao' => $ext, 'mod_abreviacao' => $abrev,
            'palpite' => '1234', 'colocacao' => 'jogou_colocacao_01', 'jogou' => "{$abrev} 1234 1P",
        ]);
        assertContainsText('Processado com sucesso!', $saida);
        assertSameValue(["{$abrev} 1234 2P"], ds_jogou(ds_lista($pdo, $ext, $data, false, false)));
        assertSameValue(["{$abrev} 1234 1P"], ds_jogou(ds_lista($pdo, $ext, $data, true, false)));
    });
});

test('descarrego: tela — Processar (agrupada) processa todas as colocações ativas do palpite', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        $abrev = ds_abreviacao($pdo, $mod);
        ds_limite($pdo, $ext, $mod, '10.00');
        ds_aposta($pdo, $sorteio, $area, '12.00', '1234', 3);
        ds_aposta($pdo, $sorteio, $area, '12.00', '5678', 1);

        $saida = ds_acao($ext, $data, 'onProcessarItem', [
            'data_sorteio' => $data, 'extracao' => $ext, 'mod_abreviacao' => $abrev,
            'palpite' => '1234', 'colocacao' => 'jogou_colocacao_PP', 'jogou' => "{$abrev} 1234 PP",
        ], DescarregoList::MODO_PENDENTE_AGRUPADA);
        assertContainsText('Processado com sucesso!', $saida);

        assertSameValue(["{$abrev} 5678 1P"], ds_jogou(ds_lista($pdo, $ext, $data, false, false)), 'só o 5678 sobra');
        assertSameValue(3, count(ds_lista($pdo, $ext, $data, true, false)), '1234 1P/2P/3P descarregadas');
    });
});

test('descarrego: tela — Processar Todas zera os pendentes e informa o total', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        ds_limite($pdo, $ext, $mod, '10.00');
        ds_aposta($pdo, $sorteio, $area, '12.00', '1234', 2);
        ds_aposta($pdo, $sorteio, $area, '12.00', '5678', 1);
        ds_aposta($pdo, $sorteio, $area, '2.00', '0001', 1); // abaixo do limite, fica de fora

        $saida = ds_acao($ext, $data, 'onProcessarTodas');
        assertContainsText('Descarrego processado com sucesso! Total de registros: 3', $saida);
        assertSameValue([], ds_lista($pdo, $ext, $data, false, false));
        assertSameValue(3, count(ds_lista($pdo, $ext, $data, true, false)));
        assertSameValue(0, (int) $pdo->query(
            "SELECT count(*) FROM data_jb_sort_palpite d JOIN mov_jb_sort_palpite p USING (jb_palpites_id) WHERE p.palpite = '0001' AND p.sorteio_id = {$sorteio}"
        )->fetchColumn(), 'apostas sem excesso não entram no histórico');

        // legado: rowupdate == 0 responde erro e a tela mostra "Erro ao processar!"
        $de_novo = ds_acao($ext, $data, 'onProcessarTodas');
        assertContainsText('Erro ao processar!', $de_novo);
    });
});

// ---------------------------------------------------------------------------------------------
// Tela: modos de consulta
// ---------------------------------------------------------------------------------------------

test('descarrego: tela — pendentes mostram Data, Apostado, Jogo e botão Processar', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        $abrev = ds_abreviacao($pdo, $mod);
        ds_limite($pdo, $ext, $mod, '10.00');
        ds_aposta($pdo, $sorteio, $area, '13.50');

        $html = ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_DETALHADA);
        assertContainsText("{$abrev} 1234 1P", $html);
        assertContainsText('R$ 3,50', $html);
        assertContainsText((new DateTime($data))->format('d/m/Y'), $html);
        assertContainsText('onConfirmProcessarItem', $html, 'sorteio aberto: botão Processar por linha');

        $agr = ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_AGRUPADA);
        assertContainsText("{$abrev} 1234 PP", $agr);
    });
});

test('descarrego: tela — descarregadas mostram usuário e data/hora, sem botão Processar por linha', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        $mod = ds_modalidade($pdo);
        $abrev = ds_abreviacao($pdo, $mod);
        ds_limite($pdo, $ext, $mod, '10.00');
        ds_aposta($pdo, $sorteio, $area, '13.50');
        ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_01');

        $html = ds_tela($ext, $data, DescarregoList::MODO_DESCARREGADA_DETALHADA);
        assertContainsText("{$abrev} 1234 1P", $html);
        assertContainsText('USUARIO TESTE', $html);
        assertContainsText(date('d/m/Y'), $html, 'data/hora do processamento');
        assertTrue(strpos($html, 'onConfirmProcessarItem') === false, 'descarregadas não oferecem Processar');
        assertTrue(strpos($html, 'onConfirmProcessarTodas') === false, 'descarregadas não oferecem Processar Todas');

        $pend = ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_DETALHADA);
        assertTrue(strpos($pend, "{$abrev} 1234 1P") === false, 'já descarregada não aparece nos pendentes');
    });
});

test('descarrego: tela — pendentes oferecem Processar Todas; descarregadas não', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        foreach ([DescarregoList::MODO_PENDENTE_DETALHADA, DescarregoList::MODO_PENDENTE_AGRUPADA] as $modo) {
            assertContainsText('Processar Todas', ds_tela($ext, $data, $modo), $modo);
        }
        foreach ([DescarregoList::MODO_DESCARREGADA_DETALHADA, DescarregoList::MODO_DESCARREGADA_AGRUPADA] as $modo) {
            assertTrue(strpos(ds_tela($ext, $data, $modo), 'Processar Todas') === false, $modo);
        }
    });
});

// ---------------------------------------------------------------------------------------------
// Paridade com o legado (docs/exec-plans/completed/2026-12-05-descarrego-paridade-legado.md)
// ---------------------------------------------------------------------------------------------

/** Conteúdo do <tfoot> do datagrid (linha de total). */
function ds_rodape(string $html): string
{
    return preg_match('/<tfoot[^>]*>(.*?)<\/tfoot>/s', $html, $m) ? $m[1] : '';
}

/** Parâmetros de onProcessarItem para o palpite/colocação. */
function ds_item(PDO $pdo, int $ext, string $data, string $palpite, string $colocacao): array
{
    $abrev = ds_abreviacao($pdo, ds_modalidade($pdo));
    return [
        'data_sorteio' => $data, 'extracao' => $ext, 'mod_abreviacao' => $abrev,
        'palpite' => $palpite, 'colocacao' => $colocacao, 'jogou' => "{$abrev} {$palpite}",
    ];
}

function ds_processado(PDO $pdo, int $palpiteId, string $col = '01'): string
{
    return trim((string) $pdo->query("SELECT processado_colocacao_{$col} FROM mov_jb_sort_palpite WHERE jb_palpites_id = {$palpiteId}")->fetchColumn());
}

/** @return array<int,array<string,mixed>> logs da ação Descarrego gravados para a extração */
function ds_logs(PDO $pdo, int $ext): array
{
    $stmt = $pdo->prepare(
        "SELECT login, operation, columnname, newvalue, tablename FROM system_change_log
         WHERE class_name = 'DescarregoList' AND newvalue LIKE ? ORDER BY id"
    );
    $stmt->execute(["%extracao={$ext};%"]);
    return $stmt->fetchAll();
}

// 1. Sorteio fechado (legado: botões só com situacao === 'A') ---------------------------------

test('descarrego: sorteio encerrado esconde Processar, Processar Todas e PDF', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        ds_aposta($pdo, $sorteio, $area, '13.00');

        $aberto = ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_DETALHADA);
        assertContainsText('onConfirmProcessarTodas', $aberto);
        assertContainsText('onGerarPdf', $aberto);

        fx_encerrar($pdo, $sorteio);
        foreach ([DescarregoList::MODO_PENDENTE_DETALHADA, DescarregoList::MODO_PENDENTE_AGRUPADA] as $modo) {
            $html = ds_tela($ext, $data, $modo);
            assertContainsText(' 1234 ', $html, "{$modo}: a linha continua listada");
            assertTrue(strpos($html, 'onConfirmProcessarItem') === false, "{$modo}: sem Processar por linha");
            assertTrue(strpos($html, 'onConfirmProcessarTodas') === false, "{$modo}: sem Processar Todas");
            assertTrue(strpos($html, 'onGerarPdf') === false, "{$modo}: sem PDF");
        }
    });
});

test('descarrego: sorteio encerrado nega processar no servidor e não altera nada', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        $ap = ds_aposta($pdo, $sorteio, $area, '13.00');
        fx_encerrar($pdo, $sorteio);

        $item = ds_acao($ext, $data, 'onProcessarItem', ds_item($pdo, $ext, $data, '1234', 'jogou_colocacao_01'));
        assertContainsText('Sorteio encerrado', $item);
        $todas = ds_acao($ext, $data, 'onProcessarTodas');
        assertContainsText('Sorteio encerrado', $todas);
        $pdf = ds_acao($ext, $data, 'onGerarPdf');
        assertContainsText('Sorteio encerrado', $pdf);

        assertSameValue('N', ds_processado($pdo, $ap['palpite_id']));
        assertSameValue(0, (int) $pdo->query("SELECT count(*) FROM data_jb_sort_palpite WHERE jb_palpites_id = {$ap['palpite_id']}")->fetchColumn());
    });
});

// 2. Total do rodapé = todas as linhas, não só a página -----------------------------------------

test('descarrego: total do rodapé soma todas as linhas, não só a página de 10', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '1.00');
        for ($i = 1; $i <= 12; $i++) {
            ds_aposta($pdo, $sorteio, $area, '2.00', str_pad((string) $i, 4, '0', STR_PAD_LEFT)); // excesso 1 cada
        }

        $rodape = ds_rodape(ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_DETALHADA));
        assertContainsText('R$ 12,00', $rodape, 'total geral = 12 x R$ 1,00');
    });
});

// 3. Processar ignora o filtro de área (legado: area sempre null no processamento) -------------

test('descarrego: Processar com área filtrada marca o palpite em todas as áreas', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $areaA = fx_vendedor($pdo)['area_id'];
        $areaB = ds_outra_area($pdo, $areaA);
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        $a = ds_aposta($pdo, $sorteio, $areaA, '12.00');
        $b = ds_aposta($pdo, $sorteio, $areaB, '12.00');

        $saida = ds_acao($ext, $data, 'onProcessarItem', ds_item($pdo, $ext, $data, '1234', 'jogou_colocacao_01'),
            DescarregoList::MODO_PENDENTE_DETALHADA, $areaA);
        assertContainsText('Processado com sucesso!', $saida);
        assertSameValue('S', ds_processado($pdo, $a['palpite_id']));
        assertSameValue('S', ds_processado($pdo, $b['palpite_id']), 'aposta da outra área também é descarregada');
    });
});

test('descarrego: Processar Todas com área filtrada processa o excesso de todas as áreas', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $areaA = fx_vendedor($pdo)['area_id'];
        $areaB = ds_outra_area($pdo, $areaA);
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        $a = ds_aposta($pdo, $sorteio, $areaA, '12.00', '1111');
        $b = ds_aposta($pdo, $sorteio, $areaB, '12.00', '2222');

        $saida = ds_acao($ext, $data, 'onProcessarTodas', [], DescarregoList::MODO_PENDENTE_DETALHADA, $areaA);
        assertContainsText('Total de registros: 2', $saida);
        assertSameValue('S', ds_processado($pdo, $a['palpite_id']));
        assertSameValue('S', ds_processado($pdo, $b['palpite_id']));
        assertSameValue([], ds_lista($pdo, $ext, $data, false, false));
    });
});

// 4. Nenhuma linha afetada = erro (legado: rowupdate == 0 responde ERROR) ----------------------

test('descarrego: Processar sem nenhuma aposta afetada mostra "Erro ao processar!"', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        $saida = ds_acao($ext, $data, 'onProcessarItem', ds_item($pdo, $ext, $data, '9999', 'jogou_colocacao_01'));
        assertContainsText('Erro ao processar!', $saida);
        assertTrue(strpos($saida, 'Processado com sucesso!') === false);
    });
});

// 5a. PDF ---------------------------------------------------------------------------------------

test('descarrego: PDF tem banca, extração, #/Jogo/Valor de todas as linhas e TOTAL', function () {
    $html = DescarregoList::htmlPdf('BANCA TESTE', 'EXTRACAO 14:00', [
        (object) ['jogou' => 'MB 1234 1P', 'apostado' => '3.5'],
        (object) ['jogou' => 'MB 5678 2P', 'apostado' => '1'],
    ]);
    assertContainsText('BANCA TESTE', $html);
    assertContainsText('Descarrego: EXTRACAO 14:00', $html);
    foreach (['#', 'Jogo', 'Valor', 'MB 1234 1P', 'R$ 3,50', 'MB 5678 2P', 'R$ 1,00', 'TOTAL', 'R$ 4,50'] as $t) {
        assertContainsText($t, $html);
    }
    assertTrue(strpos($html, '<script') === false);
    assertContainsText('&lt;b&gt;', DescarregoList::htmlPdf('<b>', 'x', []), 'escapa o texto');
});

test('descarrego: Gerar PDF cria o arquivo com todas as linhas pendentes; descarregadas não oferecem PDF', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        ds_aposta($pdo, $sorteio, $area, '13.00');

        $saida = ds_acao($ext, $data, 'onGerarPdf');
        assertTrue((bool) preg_match('#__adianti_download_file\(\'(app/output/[\w.-]+\.pdf)\'#', $saida, $m), 'baixa o PDF gerado');
        try {
            assertTrue(is_file($m[1]), 'arquivo existe');
            assertSameValue('%PDF', substr((string) file_get_contents($m[1]), 0, 4));
        } finally {
            @unlink($m[1]);
        }

        foreach ([DescarregoList::MODO_DESCARREGADA_DETALHADA, DescarregoList::MODO_DESCARREGADA_AGRUPADA] as $modo) {
            assertTrue(strpos(ds_tela($ext, $data, $modo), 'onGerarPdf') === false, $modo);
        }
    });
});

// 5b. Contagem regressiva até a hora limite da extração ----------------------------------------

test('descarrego: contagem regressiva "Xh Ym Zs para encerrar" só no dia, antes da hora limite', function () {
    $agora = new DateTimeImmutable('2026-12-05 15:30:15');
    assertSameValue('2h 29m 45s para encerrar', DescarregoList::textoContagem('2026-12-05', '18:00:00', $agora));
    assertSameValue('0h 0m 45s para encerrar', DescarregoList::textoContagem('2026-12-05', '15:31', $agora), 'segundos zerados como no legado');
    assertSameValue('', DescarregoList::textoContagem('2026-12-06', '18:00:00', $agora), 'outro dia');
    assertSameValue('', DescarregoList::textoContagem('2026-12-05', '15:30:00', $agora), 'já passou');
});

test('descarrego: tela mostra a contagem quando a data consultada é hoje', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $html = ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_DETALHADA);
        assertContainsText('para encerrar', $html);
        assertContainsText('data-encerra-em', $html);
    }, 'A', 0);

    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        assertTrue(strpos(ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_DETALHADA), 'para encerrar') === false, 'data futura');
    });
});

// 5c. Log da ação (legado: register_log acao "Descarrego") --------------------------------------

test('descarrego: Processar e Processar Todas gravam log com usuário e histórico do legado', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        ds_aposta($pdo, $sorteio, $area, '12.00', '1234', 2);
        ds_aposta($pdo, $sorteio, $area, '12.00', '5678', 1);
        ds_aposta($pdo, $sorteio, $area, '12.00', '4321', 1);

        ds_acao($ext, $data, 'onProcessarItem', ds_item($pdo, $ext, $data, '1234', 'jogou_colocacao_01'));
        ds_acao($ext, $data, 'onProcessarItem', ds_item($pdo, $ext, $data, '1234', 'jogou_colocacao_PP'), DescarregoList::MODO_PENDENTE_AGRUPADA);
        ds_acao($ext, $data, 'onProcessarTodas', [], DescarregoList::MODO_PENDENTE_AGRUPADA);
        ds_aposta($pdo, $sorteio, $area, '12.00', '8765', 1);
        ds_acao($ext, $data, 'onProcessarTodas');

        $logs = ds_logs($pdo, $ext);
        assertSameValue(['Processar', 'Processado Agrupado', 'Processar Todas Agrupado', 'Processar Todas'], array_column($logs, 'columnname'));
        foreach ($logs as $l) {
            assertSameValue('Descarrego', $l['operation']);
            assertSameValue('usuario.teste', $l['login']);
            assertSameValue('mov_jb_sort_palpite', $l['tablename']);
            assertContainsText("data={$data};", $l['newvalue']);
        }
        assertContainsText('1234', $logs[0]['newvalue']);
    });
});

test('descarrego: falha ao processar não grava log', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        ds_acao($ext, $data, 'onProcessarItem', ds_item($pdo, $ext, $data, '9999', 'jogou_colocacao_01'));
        assertSameValue([], ds_logs($pdo, $ext));
    });
});

// 5d. Trava do agrupado (legado: lst.size() > 10 lança exceção) --------------------------------

test('descarrego: agrupado com mais de 10 linhas para o palpite é recusado', function () {
    DescarregoList::validarResultadoAgrupado(array_fill(0, 10, new stdClass));
    $erro = '';
    try {
        DescarregoList::validarResultadoAgrupado(array_fill(0, 11, new stdClass));
    } catch (Exception $e) {
        $erro = $e->getMessage();
    }
    assertSameValue('Erro na consulta de descarrego, resultado = 11', $erro);
});

// 6. Combo de extração: só ativas do JB ---------------------------------------------------------

test('descarrego: combo de extração lista só extrações ativas do JB', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $inativa = fx_criar_extracao($pdo, ['ativo' => 'N']);
        $quininha = fx_criar_extracao($pdo, ['filtro_banca' => 2]);
        try {
            $descr = fn (int $id) => (string) $pdo->query("SELECT descricao FROM cad_extracao WHERE extracao_id = {$id}")->fetchColumn();
            $html = ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_DETALHADA);
            assertContainsText($descr($ext), $html);
            assertTrue(strpos($html, $descr($inativa)) === false, 'inativa fora');
            assertTrue(strpos($html, $descr($quininha)) === false, 'outra banca fora');
        } finally {
            fx_limpar_extracao($pdo, $inativa);
            fx_limpar_extracao($pdo, $quininha);
        }
    });
});

// 7. Usuário do histórico = usuário logado ------------------------------------------------------

test('descarrego: histórico grava id e nome do usuário logado (sessão userid/username)', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        $ap = ds_aposta($pdo, $sorteio, $area, '12.00');

        ds_acao($ext, $data, 'onProcessarItem', ds_item($pdo, $ext, $data, '1234', 'jogou_colocacao_01'));
        $hist = $pdo->query("SELECT id_usuario, nome FROM data_jb_sort_palpite WHERE jb_palpites_id = {$ap['palpite_id']}")->fetch();
        assertSameValue(ds_usuario_id(), (int) $hist['id_usuario']);
        assertSameValue('USUARIO TESTE', $hist['nome']);
    });
});

// 8. Gerente (somente leitura) não vê botões de ação --------------------------------------------

test('descarrego: gerente não vê Processar Todas nem PDF', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $uid = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM system_users')->fetchColumn();
        $login = 'ds_gerente_' . uniqid();
        $pdo->prepare("INSERT INTO system_users (id, name, login, email, active, frontpage_id) VALUES (?, 'DS GERENTE', ?, ?, 'Y', 30)")
            ->execute([$uid, $login, $login . '@ds.test']);
        $pdo->prepare('INSERT INTO system_user_group (id, system_user_id, system_group_id) VALUES ((SELECT COALESCE(MAX(id), 0) + 1 FROM system_user_group), ?, ?)')
            ->execute([$uid, SystemGroup::GERENTE_GROUP_ID]);
        $antes = TSession::getValue('userid');
        TSession::setValue('userid', $uid);
        EscopoAcesso::limparCache();
        try {
            $html = ds_tela($ext, $data, DescarregoList::MODO_PENDENTE_DETALHADA);
            assertTrue(strpos($html, 'onConfirmProcessarTodas') === false, 'sem Processar Todas');
            assertTrue(strpos($html, 'onGerarPdf') === false, 'sem PDF');
        } finally {
            TSession::setValue('userid', $antes);
            EscopoAcesso::limparCache();
            $pdo->prepare('DELETE FROM system_user_group WHERE system_user_id = ?')->execute([$uid]);
            $pdo->prepare('DELETE FROM system_users WHERE id = ?')->execute([$uid]);
        }
    });
});

// Buscar recarrega a página: colunas e botões são montados no construtor a partir do filtro salvo.

test('descarrego: Buscar salva o filtro e recarrega a tela para montar colunas e botões do novo filtro', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        TSession::setValue('DescarregoList_filter', null);
        TSession::setValue('DescarregoList_filter_data', null);
        $antes = $_POST;
        $_POST = [
            'data' => (new DateTime($data))->format('d/m/Y'), 'area_id' => '', 'extracao_id' => (string) $ext,
            'tipo_consulta' => DescarregoList::MODO_DESCARREGADA_DETALHADA,
        ];
        ob_start();
        try {
            (new DescarregoList())->onSearch($_POST);
        } finally {
            $saida = (string) ob_get_clean();
            $_POST = $antes;
        }
        assertContainsText('class=DescarregoList&method=onReload', $saida);
        $filtro = TSession::getValue('DescarregoList_filter');
        assertSameValue($ext, (int) $filtro['extracao_id']);
        assertSameValue($data, $filtro['data']);
        assertSameValue(DescarregoList::MODO_DESCARREGADA_DETALHADA, $filtro['tipo_consulta']);
    });
});

test('descarrego: processar ignora cancelada e colocação não jogada, no UPDATE e no histórico (B55)', function () {
    ds_com_sorteio(function (PDO $pdo, int $ext, int $sorteio, string $data) {
        $area = fx_vendedor($pdo)['area_id'];
        ds_limite($pdo, $ext, ds_modalidade($pdo), '10.00');
        $so1p = ds_aposta($pdo, $sorteio, $area, '13.00')['palpite_id'];
        $ate2p = ds_aposta($pdo, $sorteio, $area, '12.00', '1234', 2)['palpite_id'];
        $cancelada = ds_aposta($pdo, $sorteio, $area, '8.00', '1234', 2, 'S')['palpite_id'];
        $historico = fn (int $id) => (int) $pdo->query("SELECT COUNT(*) FROM data_jb_sort_palpite WHERE jb_palpites_id = {$id}")->fetchColumn();
        $totais = fn () => array_column(ds_lista($pdo, $ext, $data, true, false), 'apostado', 'jogou');

        assertSameValue(2, ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_01'));
        assertSameValue(['S', 'S', 'N'], array_map(fn ($id) => ds_processado($pdo, $id), [$so1p, $ate2p, $cancelada]));
        assertSameValue([1, 1, 0], array_map($historico, [$so1p, $ate2p, $cancelada]));

        assertSameValue(1, ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_02'));
        assertSameValue(['N', 'S', 'N'], array_map(fn ($id) => ds_processado($pdo, $id, '02'), [$so1p, $ate2p, $cancelada]));
        assertSameValue([1, 2, 0], array_map($historico, [$so1p, $ate2p, $cancelada]));

        // reprocessar não muda o total descarregado nem alcança a cancelada
        $esperado = function () use ($totais) {
            $t = array_map(fn ($v) => number_format((float) $v, 2, '.', ''), $totais());
            ksort($t);
            return array_values($t);
        };
        assertSameValue(['15.00', '2.00'], $esperado()); // 1P: 13 + 12 - 10; 2P: 12 - 10
        assertSameValue(2, ds_processar($pdo, $ext, $data, '1234', 'jogou_colocacao_01'));
        assertSameValue(['15.00', '2.00'], $esperado());
        assertSameValue([2, 3, 0], array_map($historico, [$so1p, $ate2p, $cancelada])); // uma linha por processamento
    });
});
