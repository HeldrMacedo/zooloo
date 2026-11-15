<?php

declare(strict_types=1);

/** Executa onSalvarData na tela real e devolve o HTML/JS emitido. */
function vs_salvar_data(int $sorteioId, string $novaData): string
{
    ob_start();
    try {
        $page = new VendasPorSorteioList();
        $page->onSalvarData(['sorteio_id' => $sorteioId, 'nova_data' => $novaData]);
    } finally {
        $saida = (string) ob_get_clean();
    }
    return $saida;
}

function vs_data_do_sorteio(PDO $pdo, int $sorteioId): string
{
    return (string) $pdo->query("SELECT data_sorteio::text FROM mov_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn();
}

test('painel: alterar data para dia com outro sorteio aberto da extração é bloqueado', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        $saida = vs_salvar_data($sid, fx_hoje(2));
        assertContainsText('Já existe sorteio desta extração nessa data.', $saida);
        assertSameValue(fx_hoje(1), vs_data_do_sorteio($pdo, $sid));
    });
});

test('painel: alterar data para dia livre continua permitido', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        $livre = fx_hoje(20);
        $saida = vs_salvar_data($sid, $livre);
        assertContainsText('Data do sorteio alterada com sucesso!', $saida);
        assertSameValue($livre, vs_data_do_sorteio($pdo, $sid));
    });
});
