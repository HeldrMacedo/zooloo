<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

/**
 * Tela de edição de modalidade (ModalidadeForm). O combo de jogo só lista jogos sem modalidade;
 * na edição ele precisa trazer o jogo atual, senão fica vazio e o "obrigatório" impede salvar.
 */

/** Uma modalidade existente do banco `teste` e um jogo diferente do dela. */
function mf_modalidade(PDO $pdo): array
{
    $mod = $pdo->query('SELECT modalidade_id, jogo_id, apresentacao, multiplicador, ativo, multiplicador_colocacao_01
                          FROM cad_modalidade ORDER BY modalidade_id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if (!$mod) {
        throw new RuntimeException('banco teste sem cad_modalidade');
    }
    $outroJogo = (int) $pdo->query("SELECT jogo_id FROM int_jogo WHERE jogo_id <> {$mod['jogo_id']} ORDER BY jogo_id LIMIT 1")->fetchColumn();
    return [$mod, $outroJogo];
}

/** Abre a edição na tela real e devolve [form, HTML/JS emitido]. */
function mf_editar(int $modalidadeId): array
{
    ob_start();
    try {
        $page = new ModalidadeForm();
        $page->onEdit(['key' => $modalidadeId]);
        $ref = new ReflectionProperty(ModalidadeForm::class, 'form');
        $form = $ref->getValue($page);
    } finally {
        $saida = (string) ob_get_clean();
    }
    return [$form, $saida];
}

/** Envia o formulário como o navegador faria e devolve o HTML/JS emitido. */
function mf_salvar(array $post): string
{
    $postAntes = $_POST;
    $_POST = $post;
    ob_start();
    try {
        $page = new ModalidadeForm();
        $page->onSave($post);
    } finally {
        $saida = (string) ob_get_clean();
        $_POST = $postAntes;
    }
    return $saida;
}

/** Roda $fn e devolve a modalidade ao estado original, mesmo se falhar. */
function mf_com_modalidade(callable $fn): void
{
    $pdo = fx_pdo();
    [$mod, $outroJogo] = mf_modalidade($pdo);
    try {
        $fn($pdo, $mod, $outroJogo);
    } finally {
        $st = $pdo->prepare('UPDATE cad_modalidade SET jogo_id = :j, apresentacao = :a, multiplicador = :m, ativo = :at,
                                     multiplicador_colocacao_01 = :mc1
                              WHERE modalidade_id = :id');
        $st->execute([':j' => $mod['jogo_id'], ':a' => $mod['apresentacao'], ':m' => $mod['multiplicador'],
                      ':at' => $mod['ativo'], ':mc1' => $mod['multiplicador_colocacao_01'], ':id' => $mod['modalidade_id']]);
    }
}

function mf_linha(PDO $pdo, int $id): array
{
    return $pdo->query("SELECT jogo_id, apresentacao FROM cad_modalidade WHERE modalidade_id = {$id}")->fetch(PDO::FETCH_ASSOC);
}

test('modalidade: editar preenche o combo com o jogo atual', function () {
    mf_com_modalidade(function (PDO $pdo, array $mod) {
        [$form] = mf_editar((int) $mod['modalidade_id']);
        $combo = $form->getField('jogo_id');
        assertTrue(array_key_exists((int) $mod['jogo_id'], $combo->getItems()), 'jogo atual fora das opções do combo');
        assertSameValue((string) $mod['jogo_id'], (string) $combo->getValue());
    });
});

test('modalidade: editar não deixa trocar o jogo no combo', function () {
    mf_com_modalidade(function (PDO $pdo, array $mod) {
        [$form] = mf_editar((int) $mod['modalidade_id']);
        assertTrue(!$form->getField('jogo_id')->getEditable(), 'combo de jogo editável na edição');
    });
});

test('modalidade: salvar edição mantendo o jogo grava os dados', function () {
    mf_com_modalidade(function (PDO $pdo, array $mod) {
        $saida = mf_salvar([
            'modalidade_id' => $mod['modalidade_id'],
            'jogo_id' => $mod['jogo_id'],
            'apresentacao' => 'Editada pelo teste',
            'multiplicador' => '10,00',
            'ativo' => 'S',
        ]);
        assertContainsText('Modalidade salva com sucesso!', $saida);
        $linha = mf_linha($pdo, (int) $mod['modalidade_id']);
        assertSameValue('Editada pelo teste', $linha['apresentacao']);
        assertSameValue((int) $mod['jogo_id'], (int) $linha['jogo_id']);
    });
});

test('modalidade: Milhar Moto grava e reabre o Valor Palpite', function () {
    mf_com_modalidade(function (PDO $pdo, array $mod) {
        $pdo->exec("UPDATE cad_modalidade SET jogo_id = 34 WHERE modalidade_id = {$mod['modalidade_id']}");
        $saida = mf_salvar([
            'modalidade_id' => $mod['modalidade_id'],
            'jogo_id' => 34,
            'apresentacao' => $mod['apresentacao'],
            'multiplicador' => '10,00',
            'multiplicador_colocacao_01' => '2,50',
            'ativo' => 'S',
        ]);
        assertContainsText('Modalidade salva com sucesso!', $saida);
        $valor = $pdo->query("SELECT multiplicador_colocacao_01 FROM cad_modalidade WHERE modalidade_id = {$mod['modalidade_id']}")->fetchColumn();
        assertSameValue('2.50', $valor);

        [$form] = mf_editar((int) $mod['modalidade_id']);
        assertSameValue('2,50', (string) $form->getField('multiplicador_colocacao_01')->getValue());
    });
});

test('modalidade: salvar edição ignora jogo trocado no envio', function () {
    mf_com_modalidade(function (PDO $pdo, array $mod, int $outroJogo) {
        $saida = mf_salvar([
            'modalidade_id' => $mod['modalidade_id'],
            'jogo_id' => $outroJogo,
            'apresentacao' => $mod['apresentacao'],
            'multiplicador' => '10,00',
            'ativo' => 'S',
        ]);
        assertContainsText('Modalidade salva com sucesso!', $saida);
        assertSameValue((int) $mod['jogo_id'], (int) mf_linha($pdo, (int) $mod['modalidade_id'])['jogo_id']);
    });
});

/**
 * Forms de modalidade da Quininha/Seninha/Lotinha: "Qtd Números" (multiplicador) e
 * "Números na cartela" (qtd_dezenas_grade). Roda $fn com a modalidade Quininha 13 e restaura.
 */
function mf_com_quininha(callable $fn): void
{
    $pdo = fx_pdo();
    $mod = $pdo->query("SELECT * FROM cad_modalidade WHERE jogo_id = 25 ORDER BY modalidade_id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$mod) {
        throw new RuntimeException('banco teste sem modalidade de Quininha');
    }
    try {
        $fn($pdo, $mod);
    } finally {
        $st = $pdo->prepare('UPDATE cad_modalidade SET apresentacao = :a, multiplicador = :m, qtd_dezenas_grade = :g,
                                    limite_palpite = :l, multiplicador_colocacao_01 = :c1, multiplicador_colocacao_02 = :c2,
                                    multiplicador_colocacao_03 = :c3, ativo = :at WHERE modalidade_id = :id');
        $st->execute([':a' => $mod['apresentacao'], ':m' => $mod['multiplicador'], ':g' => $mod['qtd_dezenas_grade'],
                      ':l' => $mod['limite_palpite'], ':c1' => $mod['multiplicador_colocacao_01'],
                      ':c2' => $mod['multiplicador_colocacao_02'], ':c3' => $mod['multiplicador_colocacao_03'],
                      ':at' => $mod['ativo'], ':id' => $mod['modalidade_id']]);
    }
}

function mf_salvar_quininha(array $mod, array $campos): string
{
    $post = array_merge([
        'modalidade_id' => $mod['modalidade_id'],
        'apresentacao' => $mod['apresentacao'],
        'multiplicador' => '13',
        'qtd_dezenas_grade' => '80',
        'limite_palpite' => '0,00',
        'multiplicador_colocacao_01' => '4.000,00',
        'multiplicador_colocacao_02' => '120,00',
        'multiplicador_colocacao_03' => '15,00',
        'ativo' => 'S',
    ], $campos);
    $postAntes = $_POST;
    $_POST = $post;
    ob_start();
    try {
        (new QuininhaModalidadeForm())->onSave($post);
    } finally {
        $saida = (string) ob_get_clean();
        $_POST = $postAntes;
    }
    return $saida;
}

test('modalidade dezenas: salvar grava os números na cartela', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        $saida = mf_salvar_quininha($mod, ['qtd_dezenas_grade' => '60']);
        assertContainsText('Modalidade salva com sucesso!', $saida);
        $grade = (int) $pdo->query("SELECT qtd_dezenas_grade FROM cad_modalidade WHERE modalidade_id = {$mod['modalidade_id']}")->fetchColumn();
        assertSameValue(60, $grade);
    });
});

test('modalidade dezenas: recusa Qtd Números maior que a cartela', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        $saida = mf_salvar_quininha($mod, ['multiplicador' => '15', 'qtd_dezenas_grade' => '10']);
        assertContainsText('Qtd Números (15) precisa ser menor que os números da cartela (10)', $saida);
        $grade = (int) $pdo->query("SELECT qtd_dezenas_grade FROM cad_modalidade WHERE modalidade_id = {$mod['modalidade_id']}")->fetchColumn();
        assertSameValue((int) $mod['qtd_dezenas_grade'], $grade);
    });
});

test('modalidade dezenas: recusa marcar a cartela inteira (sempre ganha)', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        $saida = mf_salvar_quininha($mod, ['multiplicador' => '60', 'qtd_dezenas_grade' => '60']);
        assertContainsText('Qtd Números (60) precisa ser menor que os números da cartela (60)', $saida);
        $qtd = (int) $pdo->query("SELECT multiplicador FROM cad_modalidade WHERE modalidade_id = {$mod['modalidade_id']}")->fetchColumn();
        assertSameValue((int) $mod['multiplicador'], $qtd);
    });
});

test('modalidade dezenas: validarCartela usa o menor acerto premiado de cada jogo', function () {
    $qui = CartelaDezenas::minimoDezenas('QUI');
    Modalidade::validarCartela(59, 60, $qui);
    Modalidade::validarCartela(3, 80, $qui);
    assertThrows(fn () => Modalidade::validarCartela(80, 80, $qui), 'precisa ser menor que os números da cartela (80)');
    assertThrows(fn () => Modalidade::validarCartela(2, 80, $qui), 'abaixo do mínimo de 3');
    assertThrows(fn () => Modalidade::validarCartela(3, 80, CartelaDezenas::minimoDezenas('SEN')), 'abaixo do mínimo de 4');
    $lot = CartelaDezenas::minimoDezenas('LOT');
    Modalidade::validarCartela(15, 25, $lot);
    assertThrows(fn () => Modalidade::validarCartela(25, 25, $lot), 'precisa ser menor que os números da cartela (25)');
    assertThrows(fn () => Modalidade::validarCartela(14, 25, $lot), 'abaixo do mínimo de 15');
});

test('modalidade dezenas: editar mostra os números na cartela', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        ob_start();
        try {
            $page = new QuininhaModalidadeForm();
            $page->onEdit(['key' => $mod['modalidade_id']]);
            $form = (new ReflectionProperty(QuininhaModalidadeForm::class, 'form'))->getValue($page);
        } finally {
            ob_end_clean();
        }
        assertSameValue((string) $mod['qtd_dezenas_grade'], (string) $form->getField('qtd_dezenas_grade')->getValue());
    });
});

test('modalidade dezenas: recusa Qtd Números acima de 67 (tamanho do palpite gravado)', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        $saida = mf_salvar_quininha($mod, ['multiplicador' => '68', 'qtd_dezenas_grade' => '99']);
        assertContainsText('Qtd Números (68) passa do máximo de 67 dezenas por cartela.', $saida);
        $qtd = (int) $pdo->query("SELECT multiplicador FROM cad_modalidade WHERE modalidade_id = {$mod['modalidade_id']}")->fetchColumn();
        assertSameValue((int) $mod['multiplicador'], $qtd);
    });
});

test('modalidade: cadastro normal não oferece nem lista os jogos instantâneos', function () {
    imf_limpo(function (PDO $pdo) {
        imf_salvar(imf_post(22));
        ob_start();
        try {
            $form = (new ReflectionProperty(ModalidadeForm::class, 'form'))->getValue(new ModalidadeForm());
        } finally {
            ob_end_clean();
        }
        $itens = array_map('intval', array_keys($form->getField('jogo_id')->getItems()));
        assertSameValue([], array_values(array_intersect($itens, Modalidade::INSTANTANEOS)));

        TSession::setValue('ModalidadeList_filter_data', null);
        TSession::setValue('Modalidade_filter_data', null);
        TSession::setValue('ModalidadeList_limit', 1000);
        ob_start();
        try {
            $objetos = (new ModalidadeList())->onReload() ?: [];
        } finally {
            ob_end_clean();
            TSession::setValue('ModalidadeList_limit', null);
        }
        $jogos = array_map(fn ($o) => (int) $o->jogo_id, $objetos);
        assertSameValue([], array_values(array_intersect($jogos, Modalidade::INSTANTANEOS)));
    });
});

test('modalidade: cadastro normal recusa jogo instantâneo forjado no envio', function () {
    imf_limpo(function (PDO $pdo) {
        $saida = mf_salvar(['modalidade_id' => '', 'jogo_id' => '22', 'apresentacao' => 'FORJADA',
                            'multiplicador' => '10,00', 'ativo' => 'S']);
        assertContainsText('Modalidade instantânea é cadastrada em JB > Instantânea.', $saida);
        assertSameValue(null, imf_modalidade($pdo, 22));
    });
});

/** Jogo de JB sem modalidade com o informar_valores_modalidade pedido; apaga o que o teste criar. */
function mf_com_jogo_livre(string $informar, callable $fn): void
{
    $pdo = fx_pdo();
    $instantaneos = implode(',', Modalidade::INSTANTANEOS);
    $jogo = (int) $pdo->query("SELECT jogo_id FROM int_jogo
                                WHERE filtro_banca = 1 AND ativo = 'S' AND informar_valores_modalidade = '{$informar}'
                                  AND jogo_id NOT IN ({$instantaneos})
                                  AND jogo_id NOT IN (SELECT jogo_id FROM cad_modalidade)
                                ORDER BY jogo_id LIMIT 1")->fetchColumn();
    if (!$jogo) {
        throw new RuntimeException("banco teste sem jogo livre com informar_valores_modalidade = '{$informar}'");
    }
    try {
        $fn($pdo, $jogo);
    } finally {
        $pdo->exec("DELETE FROM cad_modalidade WHERE jogo_id = {$jogo}");
    }
}

test('modalidade: jogo sem valores próprios salva sem multiplicador', function () {
    mf_com_jogo_livre('N', function (PDO $pdo, int $jogo) {
        $saida = mf_salvar(['modalidade_id' => '', 'jogo_id' => $jogo, 'apresentacao' => 'SEM MULTIPLICADOR',
                            'multiplicador' => '', 'ativo' => 'S']);
        assertContainsText('Modalidade salva com sucesso!', $saida);
        $linha = $pdo->query("SELECT multiplicador FROM cad_modalidade WHERE jogo_id = {$jogo}")->fetch(PDO::FETCH_ASSOC);
        assertTrue($linha !== false, 'modalidade não gravada');
        assertSameValue(null, $linha['multiplicador']);
    });
});

test('modalidade: jogo com valores próprios recusa multiplicador vazio', function () {
    mf_com_jogo_livre('S', function (PDO $pdo, int $jogo) {
        $saida = mf_salvar(['modalidade_id' => '', 'jogo_id' => $jogo, 'apresentacao' => 'SEM MULTIPLICADOR',
                            'multiplicador' => '', 'ativo' => 'S']);
        assertContainsText('Multiplicador é obrigatório', $saida);
        assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM cad_modalidade WHERE jogo_id = {$jogo}")->fetchColumn());
    });
});
