<?php

declare(strict_types=1);

/**
 * Lançamento de resultado das loterias de dezenas pelo painel: o form de cada banca só grava
 * sorteio de extração dela, mesmo com sorteio_id forjado no POST.
 */

test('QuininhaResultadoForm: onSave recusa sorteio de extração que não é Quininha', function () {
    $pdo = fx_pdo();
    // hora_limite 00:00:00: o sorteio já pode ser lançado, então só o assert da banca barra.
    $extracao = fx_criar_extracao($pdo, [
        'filtro_banca' => 1, 'hora_limite' => '00:00:00',
        'segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S', 'sexta' => 'S', 'sabado' => 'S', 'domingo' => 'S',
    ]);
    try {
        $abertos = fx_abertos($pdo, $extracao);
        assertTrue($abertos !== [], 'extração sem sorteio aberto');
        $sorteio = (int) $abertos[0]['sorteio_id'];

        $post = ['sorteio_id' => $sorteio, 'numeros_sorteados' => '01,02,03,04,05'];
        $antes = $_POST;
        $_POST = $post;
        ob_start();
        try {
            (new QuininhaResultadoForm())->onSave($post);
        } finally {
            $saida = (string) ob_get_clean();
            $_POST = $antes;
        }

        assertContainsText('não pertence à Quininha', $saida);
        $numeros = $pdo->query("SELECT numeros_sorteados FROM mov_sorteio WHERE sorteio_id = {$sorteio}")->fetchColumn();
        assertTrue(empty($numeros), "dezenas gravadas no sorteio de JB: {$numeros}");
    } finally {
        fx_limpar_extracao($pdo, $extracao);
    }
});
