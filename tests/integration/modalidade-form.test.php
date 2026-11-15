<?php

declare(strict_types=1);

/**
 * Tela de edição de modalidade (ModalidadeForm). O combo de jogo só lista jogos sem modalidade;
 * na edição ele precisa trazer o jogo atual, senão fica vazio e o "obrigatório" impede salvar.
 */

/** Uma modalidade existente do banco `teste` e um jogo diferente do dela. */
function mf_modalidade(PDO $pdo): array
{
    $mod = $pdo->query('SELECT modalidade_id, jogo_id, apresentacao, multiplicador, ativo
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
        $st = $pdo->prepare('UPDATE cad_modalidade SET jogo_id = :j, apresentacao = :a, multiplicador = :m, ativo = :at
                              WHERE modalidade_id = :id');
        $st->execute([':j' => $mod['jogo_id'], ':a' => $mod['apresentacao'], ':m' => $mod['multiplicador'],
                      ':at' => $mod['ativo'], ':id' => $mod['modalidade_id']]);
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
