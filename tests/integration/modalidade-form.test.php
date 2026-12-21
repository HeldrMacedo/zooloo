<?php

declare(strict_types=1);

use Adianti\Database\TTransaction;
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

/** Roda $fn com a grade de todas as modalidades do jogo trocada e devolve cada uma ao valor original. */
function mf_com_grades(PDO $pdo, int $jogoId, array $gradePorModalidade, callable $fn): void
{
    $antes = $pdo->query("SELECT modalidade_id, qtd_dezenas_grade FROM cad_modalidade WHERE jogo_id = {$jogoId}")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $upd = $pdo->prepare('UPDATE cad_modalidade SET qtd_dezenas_grade = ? WHERE modalidade_id = ?');
    foreach ($antes as $id => $grade) {
        $upd->execute([$gradePorModalidade[$id] ?? $gradePorModalidade['*'] ?? $grade, $id]);
    }
    try {
        $fn();
    } finally {
        foreach ($antes as $id => $grade) {
            $upd->execute([$grade, $id]);
        }
    }
}

function mf_campo(PDO $pdo, int $id, string $coluna): string
{
    return (string) $pdo->query("SELECT {$coluna} FROM cad_modalidade WHERE modalidade_id = {$id}")->fetchColumn();
}

test('modalidade dezenas: Quininha de 3 marcadas com terno desativado é recusada e nada grava', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        $saida = mf_salvar_quininha($mod, ['multiplicador' => '3', 'multiplicador_colocacao_03' => '0,00']);
        assertContainsText('Qtd Números (3) nunca ganha', $saida);
        assertSameValue((string) (int) $mod['multiplicador'], (string) (int) mf_campo($pdo, (int) $mod['modalidade_id'], 'multiplicador'));

        $saida = mf_salvar_quininha($mod, ['multiplicador' => '3']);
        assertContainsText('Modalidade salva com sucesso!', $saida);
    });
});

test('modalidade dezenas: todas as faixas zeradas é recusado', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        $saida = mf_salvar_quininha($mod, ['multiplicador_colocacao_01' => '0,00', 'multiplicador_colocacao_02' => '0,00', 'multiplicador_colocacao_03' => '0,00']);
        assertContainsText('nunca ganha', $saida);
    });
});

test('modalidade dezenas: grade 6 com cinco marcadas e quina e quadra pagas sempre ganha', function () {
    $pdo = fx_pdo();
    mf_com_quininha(function (PDO $pdo, array $mod) {
        // Banca inteira em cartela de 6: o sorteio sai de 01 a 06 e 5 marcadas acertam 4 ou 5.
        mf_com_grades($pdo, 25, ['*' => 6], function () use ($mod) {
            $saida = mf_salvar_quininha($mod, ['multiplicador' => '5', 'qtd_dezenas_grade' => '6', 'multiplicador_colocacao_03' => '0,00']);
            assertContainsText('Qtd Números (5) sempre ganha', $saida);
        });
    });
});

test('modalidade dezenas: grade menor que o sorteio é recusada', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        mf_com_grades($pdo, 25, ['*' => 4], function () use ($mod) {
            $saida = mf_salvar_quininha($mod, ['multiplicador' => '3', 'qtd_dezenas_grade' => '4']);
            assertContainsText('Cartela de 4 números não sorteia 5 dezenas distintas', $saida);
        });
    });
});

test('modalidade dezenas: limite de 67 números salva e 68 é recusado', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        assertContainsText('Modalidade salva com sucesso!', mf_salvar_quininha($mod, ['multiplicador' => '67', 'qtd_dezenas_grade' => '99']));
        assertContainsText('passa do máximo de 67', mf_salvar_quininha($mod, ['multiplicador' => '68', 'qtd_dezenas_grade' => '99']));
    });
});

test('modalidade dezenas: reduzir a maior grade que deixaria outra modalidade sempre premiada é recusado', function () {
    $pdo = fx_pdo();
    mf_com_quininha(function (PDO $pdo, array $mod) {
        // Só a modalidade editada tem cartela de 80; as demais, 46. Sem ela, o universo cai para 46
        // e a Quininha 45 passa a acertar 4 ou 5 sempre (as duas pagam).
        mf_com_grades($pdo, 25, ['*' => 46, (int) $mod['modalidade_id'] => 80], function () use ($pdo, $mod) {
            $saida = mf_salvar_quininha($mod, ['multiplicador' => '3', 'qtd_dezenas_grade' => '10']);
            assertContainsText('deixaria a modalidade', $saida);
            assertContainsText('sempre ganha', $saida);
            assertSameValue('80', mf_campo($pdo, (int) $mod['modalidade_id'], 'qtd_dezenas_grade'));
            assertSameValue('13', (string) (int) mf_campo($pdo, (int) $mod['modalidade_id'], 'multiplicador'));
        });
    });
});

test('modalidade dezenas: modalidade inativa salva mesmo com faixas incompatíveis', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        $saida = mf_salvar_quininha($mod, ['multiplicador' => '3', 'multiplicador_colocacao_03' => '0,00', 'ativo' => 'N']);
        assertContainsText('Modalidade salva com sucesso!', $saida);
        assertSameValue('N', trim(mf_campo($pdo, (int) $mod['modalidade_id'], 'ativo')));
    });
});

test('modalidade dezenas: validarFaixasDaBanca usa o universo da banca e ignora a própria grade antiga', function () {
    $pdo = fx_pdo();
    TTransaction::open('permission');
    try {
        // Banca QUI tem 80 em todas: 3 marcadas com terno pago vale; sem terno, não.
        Modalidade::validarFaixasDaBanca('QUI', 2, 5, 3, 80, [4000, 120, 15]);
        assertThrows(fn () => Modalidade::validarFaixasDaBanca('QUI', 2, 5, 3, 80, [4000, 120, 0]), 'nunca ganha');
    } finally {
        TTransaction::rollback();
    }
});

test('modalidade dezenas: diagnóstico lista só as configurações incompatíveis, sem gravar', function () {
    $pdo = fx_pdo();
    $listar = function (): array {
        TTransaction::open('permission');
        try {
            return Modalidade::diagnosticarCartelas();
        } finally {
            TTransaction::rollback();
        }
    };
    assertSameValue([], $listar(), 'banco de teste com cartelas válidas');

    mf_com_quininha(function (PDO $pdo, array $mod) use ($listar) {
        $pdo->exec("UPDATE cad_modalidade SET multiplicador_colocacao_01 = 0, multiplicador_colocacao_02 = 0, multiplicador_colocacao_03 = 0
                     WHERE modalidade_id = {$mod['modalidade_id']}");
        $achados = $listar();
        assertSameValue(1, count($achados));
        assertSameValue((int) $mod['modalidade_id'], (int) $achados[0]['modalidade_id']);
        assertSameValue('QUI', $achados[0]['sigla']);
        assertContainsText('nunca ganha', $achados[0]['problema']);
    });
});

test('modalidade dezenas: desativar a modalidade que sustenta a maior grade também é recusado se invalidar outra ativa', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        mf_com_grades($pdo, 25, ['*' => 46, (int) $mod['modalidade_id'] => 80], function () use ($pdo, $mod) {
            // Inativa continua contando no universo do sorteio (gradeDaBanca): reduzir a grade dela pesa igual.
            $saida = mf_salvar_quininha($mod, ['multiplicador' => '3', 'qtd_dezenas_grade' => '10', 'ativo' => 'N']);
            assertContainsText('deixaria a modalidade', $saida);
            assertSameValue('80', mf_campo($pdo, (int) $mod['modalidade_id'], 'qtd_dezenas_grade'));
        });
    });
});

test('modalidade dezenas: validarFaixasDaBanca recusa modalidade de outra banca', function () {
    TTransaction::open('permission');
    try {
        // Modalidade 25 é Lotinha (banca 4): o form da Quininha não pode validar nem gravar nela.
        assertThrows(fn () => Modalidade::validarFaixasDaBanca('QUI', 2, 25, 3, 80, [4000, 120, 15]), 'não pertence');
    } finally {
        TTransaction::rollback();
    }
});

test('modalidade dezenas: Qtd Números fracionada é recusada (a venda lê numeric::int)', function () {
    assertThrows(fn () => Modalidade::validarCartela('4.9', 80, 3), 'Qtd Números deve ser um número inteiro');
    Modalidade::validarCartela('13.00', 80, 3);
});

test('modalidade dezenas: a grade antiga da própria modalidade não conta no universo novo', function () {
    mf_com_quininha(function (PDO $pdo, array $mod) {
        // Esta modalidade tem 80 e as demais 46. Proposta: 45 marcadas em cartela 46 => universo 46
        // (acertos 4 a 5, todos pagos). Se a grade antiga (80) entrasse na conta, a proposta passaria.
        mf_com_grades($pdo, 25, ['*' => 46, (int) $mod['modalidade_id'] => 80], function () use ($mod) {
            TTransaction::open('permission');
            try {
                assertThrows(
                    fn () => Modalidade::validarFaixasDaBanca('QUI', 2, (int) $mod['modalidade_id'], 45, 46, [12, 0.36, 0]),
                    'sempre ganha'
                );
            } finally {
                TTransaction::rollback();
            }
        });
    });
});
