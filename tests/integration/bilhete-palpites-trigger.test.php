<?php

declare(strict_types=1);

/**
 * A trigger de mov_jb_sorteio expande os palpites da venda em mov_jb_sort_palpite, e a venda só
 * vale até data do sorteio + hora limite da extração, no horário de São Paulo.
 */

/** Venda de R$ 1 por palpite, do 1º ao 5º. Devolve os palpites gravados pela trigger, em ordem. */
function pt_vender(PDO $pdo, int $sorteioId, int $modalidadeId, array $palpites): array
{
    $jbId = bd_registrar($sorteioId, $modalidadeId, $palpites, 1.00)['jb_id'];
    return $pdo->query("SELECT trim(palpite) FROM mov_jb_sort_palpite WHERE jb_id = {$jbId} ORDER BY palpite")->fetchAll(PDO::FETCH_COLUMN);
}

test('trigger de palpites: Milhar gera uma linha por palpite', function () {
    $pdo = fx_pdo();
    $mods = bm_garantir_modalidades($pdo, ['M']);
    try {
        bd_com_sorteio(1, function (PDO $pdo, int $sorteioId) use ($mods) {
            assertSameValue(['2569', '3031'], pt_vender($pdo, $sorteioId, $mods['mapa']['M'], ['3031', '2569']));
        });
    } finally {
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});

test('trigger de palpites: Seninha gera uma linha só, com a cartela inteira', function () {
    bd_com_sorteio(3, function (PDO $pdo, int $sorteioId) {
        $cartela = array_map(fn ($n) => sprintf('%02d', $n), range(1, 18));
        $linhas = pt_vender($pdo, $sorteioId, (int) bd_modalidade($pdo, 27, 18)['modalidade_id'], $cartela);
        assertSameValue([implode(',', $cartela)], $linhas);
    });
});

test('limite de venda: até a hora limite do dia do sorteio, em São Paulo', function () {
    sd_com_extracao(['hora_limite' => '14:00:00'], function (PDO $pdo, int $extracaoId) {
        $sorteioId = sd_sorteio_na_data($pdo, $extracaoId, '2030-01-10') ?? sd_inserir_sorteio($pdo, $extracaoId, '2030-01-10', 9001);
        fx_com_relogio($pdo, function (callable $acertar) use ($pdo, $sorteioId) {
            $vender = fn () => pt_vender($pdo, $sorteioId, fd_modalidade_mb($pdo), ['1234']);
            foreach (['2030-01-09 23:30:00', '2030-01-10 13:59:59'] as $aberto) { // 23:30 já é dia 10 em UTC
                $acertar($aberto);
                assertSameValue(['1234'], $vender(), $aberto);
            }
            foreach (['2030-01-10 14:00:00', '2030-01-10 23:30:00', '2030-01-11 00:00:01'] as $encerrado) {
                $acertar($encerrado);
                assertThrows($vender, "Sorteio {$sorteioId} não disponível para esta área ou já encerrado");
            }
        });
    });
});

test('limite de venda: o relógio controlado vale só dentro do teste', function () {
    $ano = fn () => (int) fd_outra_conexao()->query('SELECT extract(year FROM now())')->fetchColumn();
    fx_com_relogio(fx_pdo(), function (callable $acertar) use ($ano) {
        $acertar('2030-01-10 12:00:00');
        assertSameValue(2030, $ano());
    });
    assertSameValue((int) gmdate('Y'), $ano());
});
