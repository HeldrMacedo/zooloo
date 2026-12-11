<?php

declare(strict_types=1);

/**
 * Cadastro de vendedor pelo painel (VendedorForm). Usa a fixture de escopo-gerente.test.php
 * (área com gerente) e o padrão eg_como/eg_post.
 */

test('vendedor: criar pelo painel grava treinamento = N', function () {
    eg_com_fixture(function (array $f) {
        $pdo = fx_pdo();
        $login = 'int_' . uniqid();
        try {
            $saida = eg_como($f['master'], fn () => eg_post('VendedorForm', [
                'vendedor_id' => '', 'nome' => 'INT VENDEDOR NOVO', 'login' => $login,
                'password' => 'Senha@123', 'repassword' => 'Senha@123', 'area_id' => $f['areas'][0],
                'comissao' => '1,00', 'limite_venda' => '1,00', 'pode_cancelar' => 'N',
                'exibe_comissao' => 'S', 'exibe_premiacao' => 'S', 'ativo' => 'S',
            ]));
            assertContainsText('Vendedor salvo com sucesso', $saida);
            $uid = (int) $pdo->query("SELECT id FROM system_users WHERE login = '{$login}'")->fetchColumn();
            assertTrue($uid > 0, 'usuário do vendedor não criado');
            $treinamento = $pdo->query("SELECT treinamento FROM cad_vendedor WHERE usuario_id = {$uid}")->fetchColumn();
            assertSameValue('N', $treinamento);
        } finally {
            $uid = (int) $pdo->query("SELECT id FROM system_users WHERE login = '{$login}'")->fetchColumn();
            if ($uid) {
                $pdo->exec("DELETE FROM cad_vendedor WHERE usuario_id = {$uid}");
                $pdo->exec("DELETE FROM system_user_old_password WHERE system_user_id = {$uid}");
                $pdo->exec("DELETE FROM system_user_group WHERE system_user_id = {$uid}");
                $pdo->exec("DELETE FROM system_users WHERE id = {$uid}");
            }
        }
    });
});
