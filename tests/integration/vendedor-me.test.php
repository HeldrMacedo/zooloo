<?php

declare(strict_types=1);

test('rest vendedor: me devolve o vendedor ativo do usuário (tela Meu perfil do app)', function () {
    $v = fx_vendedor(fx_pdo());
    $r = VendedorRestService::me(['_auth' => ['id' => $v['usuario_id']]]);
    assertSameValue($v['vendedor_id'], $r['vendedor_id']);
    assertSameValue($v['area_id'], $r['area_id']);
    assertTrue(is_string($r['area_descricao']), 'area_descricao');
});

test('rest vendedor: usuário sem vendedor ativo recebe BusinessException (mensagem chega ao app)', function () {
    $semVendedor = (int) fx_pdo()->query(
        "SELECT COALESCE(MAX(id), 0) + 1000 FROM system_users"
    )->fetchColumn();
    $e = null;
    try {
        VendedorRestService::me(['_auth' => ['id' => $semVendedor]]);
    } catch (Throwable $t) {
        $e = $t;
    }
    assertTrue($e instanceof BusinessException, 'BusinessException');
    assertContainsText('cadastro de vendedor ativo', $e->getMessage());
});

test('CR-06: me devolve comissao null quando exibe_comissao <> S e o valor quando S', function () {
    $v = fx_vendedor(fx_pdo());
    pv_com_flags(['exibe_comissao' => 'N'], function () use ($v) {
        $r = VendedorRestService::me(['_auth' => ['id' => $v['usuario_id']]]);
        assertSameValue(null, $r['comissao']);
        assertSameValue('N', $r['exibe_comissao']);
    });
    pv_com_flags(['exibe_comissao' => 'S'], function () use ($v) {
        $r = VendedorRestService::me(['_auth' => ['id' => $v['usuario_id']]]);
        assertTrue(is_float($r['comissao']), 'autorizado recebe a comissão');
    });
});
