<?php

declare(strict_types=1);

/**
 * Palpite Cotado pelo tamanho do jogo. A trigger func_trg_mv_jb_sorteio_atualiza_palpites compara
 * mov_jb_sort_palpite.palpite com cfg_palpite_cotado.palpite como texto, na modalidade do palpite:
 * milhar 4 dígitos, centena 3, dezena e grupo 2 (grupo de 01 a 25).
 * Plano: docs/exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md (tarefa 2)
 */

/** Roda $fn com as modalidades M, C, D, G e DG1/5 (criadas se faltarem) e limpa tudo depois. */
function pc_com_modalidades(callable $fn): void
{
    $pdo = fx_pdo();
    $mods = bm_garantir_modalidades($pdo, ['M', 'C', 'D', 'G', 'DG1/5', 'MI']);
    $ids = implode(',', array_values($mods['mapa']));
    try {
        $fn($pdo, $mods['mapa']);
    } finally {
        $pdo->exec("DELETE FROM cfg_palpite_cotado WHERE modalidade_id IN ({$ids})");
        if ($mods['criadas']) {
            $pdo->exec('DELETE FROM cad_modalidade WHERE modalidade_id IN (' . implode(',', $mods['criadas']) . ')');
        }
    }
}

function pc_salvar(int $modalidade, string $palpite): string
{
    return eg_post('PalpiteCotadoForm', [
        'palpite_cotado_id' => '', 'modalidade_id' => $modalidade, 'palpite' => $palpite, 'cotacao' => '50,00', 'ativo' => 'S',
    ]);
}

function pc_gravado(PDO $pdo, int $modalidade, string $palpite): bool
{
    $st = $pdo->prepare('SELECT count(*) FROM cfg_palpite_cotado WHERE modalidade_id = ? AND palpite = ?');
    $st->execute([$modalidade, $palpite]);
    return (int) $st->fetchColumn() === 1;
}

test('palpite cotado: aceita o tamanho do jogo da modalidade', function () {
    pc_com_modalidades(function (PDO $pdo, array $m) {
        foreach ([['M', '1234'], ['C', '123'], ['D', '07'], ['G', '05'], ['G', '25']] as [$jogo, $palpite]) {
            $saida = pc_salvar($m[$jogo], $palpite);
            assertContainsText('Registro salvo', $saida, "{$jogo} {$palpite}: " . strip_tags($saida));
            assertTrue(pc_gravado($pdo, $m[$jogo], $palpite), "{$jogo} {$palpite} gravado como texto");
        }
    });
});

test('palpite cotado: recusa tamanho errado e grupo fora de 01 a 25', function () {
    pc_com_modalidades(function (PDO $pdo, array $m) {
        assertContainsText('Palpite de CENTENA tem 3 dígitos', pc_salvar($m['C'], '1234'));
        assertContainsText('Palpite de DEZENA tem 2 dígitos', pc_salvar($m['D'], '7'));
        assertContainsText('Palpite de MILHAR tem 4 dígitos', pc_salvar($m['M'], '123'));
        assertContainsText('Grupo vai de 01 a 25', pc_salvar($m['G'], '26'));
        assertContainsText('Grupo vai de 01 a 25', pc_salvar($m['G'], '00'));
        assertContainsText('tem 3 dígitos', pc_salvar($m['C'], '12a'));
        $total = (int) $pdo->query('SELECT count(*) FROM cfg_palpite_cotado WHERE modalidade_id IN (' . implode(',', $m) . ')')->fetchColumn();
        assertSameValue(0, $total);
    });
});

test('palpite cotado: lista mostra o palpite como gravado, sem completar com zeros', function () {
    pc_com_modalidades(function (PDO $pdo, array $m) {
        pc_salvar($m['C'], '123');
        pc_salvar($m['G'], '05');
        TSession::setValue('PalpiteCotadoList_filter_data', null);
        TSession::setValue('PalpiteCotadoList_limit', 1000);
        $page = new PalpiteCotadoList();
        $saida = eg_saida(function () use ($page) {
            $page->onReload([]);
            $page->show();
        });
        assertContainsText('>123<', $saida);
        assertTrue(strpos($saida, '0123') === false, 'centena sem zero à esquerda');
        assertTrue(strpos($saida, '0005') === false, 'grupo sem zeros à esquerda');
    });
});

test('palpite cotado: lista ativa e desativa o registro', function () {
    pc_com_modalidades(function (PDO $pdo, array $m) {
        pc_salvar($m['C'], '123');
        $linha = $pdo->prepare('SELECT palpite_cotado_id, ativo FROM cfg_palpite_cotado WHERE modalidade_id = ? AND palpite = ?');
        $ler = function () use ($linha, $m): array {
            $linha->execute([$m['C'], '123']);
            return $linha->fetch(PDO::FETCH_ASSOC);
        };
        $id = $ler()['palpite_cotado_id'];
        foreach (['N', 'S'] as $esperado) {
            $saida = eg_saida(fn () => (new PalpiteCotadoList())->onTurnOnOff(['palpite_cotado_id' => $id, 'key' => $id]));
            assertSameValue($esperado, $ler()['ativo'], strip_tags($saida));
        }
    });
});

test('palpite cotado: combo só tem modalidades de JB de palpite simples', function () {
    pc_com_modalidades(function (PDO $pdo, array $m) {
        $page = new PalpiteCotadoForm();
        $form = (new ReflectionProperty(PalpiteCotadoForm::class, 'form'))->getValue($page);
        $itens = array_map('intval', array_keys($form->getField('modalidade_id')->getItems()));
        foreach (['M', 'C', 'D', 'G'] as $jogo) {
            assertTrue(in_array($m[$jogo], $itens, true), "{$jogo} no combo");
        }
        assertTrue(!in_array($m['DG1/5'], $itens, true), 'duque fora do combo');
        assertTrue(!in_array($m['MI'], $itens, true), 'milhar invertida grava na modalidade Milhar: fora do combo');
        $quininha = $pdo->query("SELECT m.modalidade_id FROM cad_modalidade m JOIN int_jogo j USING (jogo_id) WHERE j.filtro_banca = 2")->fetchAll(PDO::FETCH_COLUMN);
        assertSameValue([], array_values(array_intersect($itens, array_map('intval', $quininha))), 'Quininha fora do combo');
        assertContainsText('não aceita Palpite Cotado', pc_salvar($m['DG1/5'], '01x02'), 'modalidade forjada no POST');
    });
});
