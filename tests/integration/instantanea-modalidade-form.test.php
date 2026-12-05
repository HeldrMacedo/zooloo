<?php

declare(strict_types=1);


/**
 * Painel JB > Instantânea (InstantaneaModalidadeList/Form): cadastro das modalidades dos jogos
 * instantâneos (MINST 22, CINST 38, DINST 39, GINST 40). Ver
 * docs/exec-plans/completed/2026-12-03-milhar-instantanea.md (Task 5).
 */

/** POST completo e válido para o jogo; $campos sobrescreve. */
function imf_post(int $jogoId, array $campos = []): array
{
    return array_merge([
        'modalidade_id'                       => '',
        'jogo_id'                             => (string) $jogoId,
        'apresentacao'                        => 'MILHAR INST TESTE',
        'multiplicador'                       => '4.000,00',
        'qtd_premios'                         => '5',
        'qtd_max_palpites'                    => '',
        'limite_palpite'                      => '50,00',
        'limite_descarga'                     => '100,00',
        'limite_min_sorteio_diario'           => '20.000,00',
        'limite_min_sorteio_colocacao_diario' => '5.000,00',
        'ativo'                               => 'S',
    ], $campos);
}

/** Envia o formulário como o navegador e devolve o HTML/JS emitido. */
function imf_salvar(array $post): string
{
    $postAntes = $_POST;
    $_POST = $post;
    ob_start();
    try {
        (new InstantaneaModalidadeForm())->onSave($post);
    } finally {
        $saida = (string) ob_get_clean();
        $_POST = $postAntes;
    }
    return $saida;
}

/** Roda $fn($pdo) e apaga as modalidades instantâneas criadas no teste. */
function imf_limpo(callable $fn): void
{
    $pdo = fx_pdo();
    $antes = $pdo->query('SELECT modalidade_id FROM cad_modalidade WHERE jogo_id IN (22, 38, 39, 40)')
        ->fetchAll(PDO::FETCH_COLUMN);
    try {
        $fn($pdo);
    } finally {
        $sql = 'DELETE FROM cad_modalidade WHERE jogo_id IN (22, 38, 39, 40)';
        if ($antes) {
            $sql .= ' AND modalidade_id NOT IN (' . implode(',', array_map('intval', $antes)) . ')';
        }
        $pdo->exec($sql);
    }
}

function imf_modalidade(PDO $pdo, int $jogoId): ?array
{
    $row = $pdo->query("SELECT * FROM cad_modalidade WHERE jogo_id = {$jogoId} ORDER BY modalidade_id DESC LIMIT 1")
        ->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

test('instantânea painel: combo de jogo só oferece os quatro instantâneos ainda sem modalidade', function () {
    imf_limpo(function (PDO $pdo) {
        $pdo->exec("INSERT INTO cad_modalidade (jogo_id, ordem, apresentacao, multiplicador, ativo)
                    VALUES (38, 99, 'CENTENA INST TESTE', 600, 'S')");
        ob_start();
        try {
            $page = new InstantaneaModalidadeForm();
            $form = (new ReflectionProperty(InstantaneaModalidadeForm::class, 'form'))->getValue($page);
        } finally {
            ob_end_clean();
        }
        $itens = array_map('intval', array_keys($form->getField('jogo_id')->getItems()));
        sort($itens);
        assertSameValue([22, 39, 40], $itens);
    });
});

test('instantânea painel: salvar sem os limites da trava é recusado', function () {
    imf_limpo(function (PDO $pdo) {
        foreach (['limite_min_sorteio_diario', 'limite_min_sorteio_colocacao_diario'] as $campo) {
            $saida = imf_salvar(imf_post(22, [$campo => '']));
            assertContainsText('Informe o máximo de prêmios diários e o máximo de prêmio por poule.', $saida);
        }
        assertSameValue(null, imf_modalidade($pdo, 22));
    });
});

test('instantânea painel: quantidade de prêmios fora de 1 a 10 é recusada', function () {
    imf_limpo(function (PDO $pdo) {
        foreach (['0', '11', ''] as $qtd) {
            $saida = imf_salvar(imf_post(22, ['qtd_premios' => $qtd]));
            assertContainsText('Quantidade de prêmios deve ser de 1 a 10.', $saida);
        }
        assertSameValue(null, imf_modalidade($pdo, 22));
    });
});

test('instantânea painel: multiplicador vazio ou zero é recusado', function () {
    imf_limpo(function (PDO $pdo) {
        foreach (['', '0,00'] as $mult) {
            $saida = imf_salvar(imf_post(22, ['multiplicador' => $mult]));
            assertContainsText('Informe o multiplicador.', $saida);
        }
        assertSameValue(null, imf_modalidade($pdo, 22));
    });
});

test('instantânea painel: quantidade máxima de palpites zero é recusada', function () {
    imf_limpo(function (PDO $pdo) {
        $saida = imf_salvar(imf_post(40, ['qtd_max_palpites' => '0']));
        assertContainsText('Quantidade máxima de palpites deve ser maior que zero (ou vazia, sem limite).', $saida);
        assertSameValue(null, imf_modalidade($pdo, 40));
    });
});

test('instantânea painel: jogo que não é instantâneo é recusado', function () {
    imf_limpo(function (PDO $pdo) {
        $saida = imf_salvar(imf_post(1));
        assertContainsText('Escolha um jogo instantâneo.', $saida);
    });
});

test('instantânea painel: com tudo preenchido grava a modalidade', function () {
    imf_limpo(function (PDO $pdo) {
        $saida = imf_salvar(imf_post(40, ['apresentacao' => 'grupo inst teste', 'multiplicador' => '18,00',
                                          'qtd_premios' => '3', 'qtd_max_palpites' => '1']));
        assertContainsText('Modalidade salva com sucesso!', $saida);
        $m = imf_modalidade($pdo, 40);
        assertTrue($m !== null, 'modalidade não gravada');
        assertSameValue('GRUPO INST TESTE', $m['apresentacao']);
        assertSameValue(18.0, (float) $m['multiplicador']);
        assertSameValue(3, (int) $m['qtd_premios']);
        assertSameValue(1, (int) $m['qtd_max_palpites']);
        assertSameValue(50.0, (float) $m['limite_palpite']);
        assertSameValue(100.0, (float) $m['limite_descarga']);
        assertSameValue(20000.0, (float) $m['limite_min_sorteio_diario']);
        assertSameValue(5000.0, (float) $m['limite_min_sorteio_colocacao_diario']);
        assertSameValue('S', $m['ativo']);
    });
});

test('instantânea painel: editar mantém o jogo e grava máximo de palpites vazio como sem limite', function () {
    imf_limpo(function (PDO $pdo) {
        imf_salvar(imf_post(22, ['qtd_max_palpites' => '3']));
        $m = imf_modalidade($pdo, 22);
        $saida = imf_salvar(imf_post(39, ['modalidade_id' => (string) $m['modalidade_id'], 'qtd_max_palpites' => '',
                                          'qtd_premios' => '10']));
        assertContainsText('Modalidade salva com sucesso!', $saida);
        $depois = $pdo->query("SELECT * FROM cad_modalidade WHERE modalidade_id = {$m['modalidade_id']}")->fetch(PDO::FETCH_ASSOC);
        assertSameValue(22, (int) $depois['jogo_id']);
        assertSameValue(null, $depois['qtd_max_palpites']);
        assertSameValue(10, (int) $depois['qtd_premios']);

        ob_start();
        try {
            $page = new InstantaneaModalidadeForm();
            $page->onEdit(['key' => $m['modalidade_id']]);
            $form = (new ReflectionProperty(InstantaneaModalidadeForm::class, 'form'))->getValue($page);
        } finally {
            ob_end_clean();
        }
        $combo = $form->getField('jogo_id');
        assertTrue(array_key_exists(22, $combo->getItems()), 'jogo atual fora do combo na edição');
        assertTrue(!$combo->getEditable(), 'jogo editável na edição');
    });
});

test('instantânea painel: a lista só traz modalidades de jogo instantâneo', function () {
    imf_limpo(function (PDO $pdo) {
        imf_salvar(imf_post(39, ['apresentacao' => 'DEZENA INST TESTE']));
        ob_start();
        try {
            $objetos = (new InstantaneaModalidadeList())->onReload();
        } finally {
            ob_end_clean();
        }
        $jogos = array_unique(array_map(fn ($o) => (int) $o->jogo_id, $objetos));
        assertTrue(in_array(39, $jogos, true), 'modalidade instantânea fora da lista');
        assertSameValue([], array_values(array_diff($jogos, Modalidade::INSTANTANEOS)));
    });
});
