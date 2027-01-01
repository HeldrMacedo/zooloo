<?php

declare(strict_types=1);

/** Brinde na aposta do site: uso, validade, cancelamento, prêmio, aviso e conferência. Usa sv_*, sr_*, sj_* e sw_*. */

/** Brinde direto na mão da pessoa, com a semana do ranking que o justifica. */
function sb_brinde(string $login, string $tipo = 'milhar', int $centavos = 100, ?DateTimeImmutable $agora = null, int $semanas = 3): int
{
    $semana = (new DateTimeImmutable(Ranking::semana(new DateTimeImmutable())))->modify("-{$semanas} weeks")->format('Y-m-d');
    return SiteBanco::transacao(function (PDO $c) use ($login, $tipo, $centavos, $agora, $semana): int {
        SiteBanco::rodar($c, 'INSERT INTO ranking_fechamento (semana, fechado_em, premios) VALUES (?, now(), to_jsonb(ARRAY[]::text[])) ON CONFLICT DO NOTHING', [$semana]);
        $ranking = (int) SiteBanco::rodar(
            $c,
            "INSERT INTO ranking_semana (semana, usuario_id, posicao, pontos, milhares, centenas, premio_tipo, premio_centavos, situacao) VALUES (?, ?, 1, 10, 1, 0, ?, ?, 'premiado') RETURNING ranking_id",
            [$semana, sc_id($login), $tipo, $centavos]
        )->fetchColumn();
        Brinde::conceder($c, $ranking, sc_id($login), $tipo, $centavos, $agora ?? new DateTimeImmutable());
        return (int) $c->query("SELECT brinde_id FROM brinde WHERE ranking_id = {$ranking}")->fetchColumn();
    });
}

function sb_usar(int $id, int $sorteio, string $palpite = '4827', ?string $chave = null): array
{
    return SB + ['id' => $id, 'sorteio_id' => $sorteio, 'palpite' => $palpite, 'chave' => $chave ?? bin2hex(random_bytes(16))];
}

test('brinde: aposta sem custo no 1º prêmio, paga pela apuração normal; correção e conferência fecham', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sj_conta('sv_b1', 0);
        $sorteio = $s->sorteio();
        fx_pdo()->exec("INSERT INTO cfg_area_cotacao (area_id, modalidade_id, multiplicador) SELECT {$s->area}, m.modalidade_id, 50 FROM cad_modalidade m JOIN int_jogo j USING (jogo_id) WHERE trim(j.abreviacao) = 'C'");
        $id = sb_brinde('sv_b1', 'centena', 200);
        sp_parametro('comunidade_ativa', 'N'); // fechar a comunidade não tira o brinde de quem já tem
        $chave = bin2hex(random_bytes(16));
        $a = $n->ok('usar', sb_usar($id, $sorteio, '827', $chave));
        assertSameValue([true, 0, 'aberta', true], [$a['brinde'], $a['total_centavos'], $a['situacao'], $a['pode_cancelar']]);
        $item = $a['itens'][0];
        assertSameValue([true, ['827'], 1, 1, 0, 10000], [$item['brinde'], $item['palpites'], $item['colocacao_inicial'], $item['colocacao_final'], $item['total_centavos'], $item['previsao_centavos']]);
        assertSameValue($a['id'], $n->ok('usar', sb_usar($id, $sorteio, '827', $chave))['id'], 'reenvio depois de resposta perdida');
        $n->recusa(422, 'outros dados', 'usar', sb_usar($id, $sorteio, '111', $chave));
        $n->recusa(422, 'já foi usado', 'usar', sb_usar($id, $sorteio, '827'));
        assertSameValue(['usado', $a['id']], [$n->ok('lista', SB)[0]['situacao'], $n->ok('lista', SB)[0]['aposta_id']]);
        $n->recusa(422, 'não encontrada', 'repetir', SJ + ['id' => $a['id']]);

        $s->lancar($sorteio, SJ_CINCO);
        SiteApuracao::rodar();
        assertSameValue([10000, 0], sw_saldo('sv_b1'), 'R$ 2,00 x 50');
        assertSameValue('premiada', $n->ok('lista', SJ)['itens'][0]['situacao']);
        $s->lancar($sorteio, '0000,0000,0000,0000,0000');
        SiteApuracao::rodar();
        assertSameValue([0, 0], sw_saldo('sv_b1'));
        assertSameValue([], CarteiraConferencia::conferir()['diferencas']);
    });
});

test('brinde: vencido, usado, de outra pessoa, número ou extração errada e conta em pausa são recusados sem gravar', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sj_conta('sv_b2', 0);
        $outro = sj_conta('sv_b2x', 0);
        $sorteio = $s->sorteio();
        $limite = sv_limite($sorteio);
        // Validade contada até a hora limite da extração: no segundo exato serve; um a menos, não.
        $justo = sb_brinde('sv_b2', 'milhar', 100, $limite->modify('-6 days'));
        $curto = sb_brinde('sv_b2', 'milhar', 100, $limite->modify('-6 days -1 second'), 4);
        $n->recusa(422, 'vale para extrações até', 'usar', sb_usar($curto, $sorteio));
        $n->recusa(422, 'vale para extrações até', 'usar', sb_usar($justo, $s->sorteio(1, 1)));
        $outro->recusa(422, 'não encontrado', 'usar', sb_usar($justo, $sorteio));
        $n->recusa(422, '4 dígitos', 'usar', sb_usar($justo, $sorteio, '123'));
        $n->recusa(422, 'não é deste jogo', 'usar', sb_usar($justo, $s->sorteio(2)));
        $n->recusa(422, 'Escolha o brinde', 'usar', ['id' => (string) $justo] + sb_usar($justo, $sorteio));
        sc_sql('sv_b2', "pausado_ate = now() + interval '1 day'");
        $n->recusa(422, 'em pausa', 'usar', sb_usar($justo, $sorteio));
        sc_sql('sv_b2', 'pausado_ate = NULL');
        // Fora do ambiente de teste, o Jogo do Bicho do site não aceita aposta, nem de brinde.
        putenv('APP_ENV=development');
        try {
            $n->recusa(422, 'não está disponível no site', 'usar', sb_usar($justo, $sorteio));
        } finally {
            putenv('APP_ENV=test');
        }
        assertSameValue([0, []], [sj_apostas('sv_b2'), $outro->ok('lista', SB)]);
        $n->ok('usar', sb_usar($justo, $sorteio));
        $vencido = sb_brinde('sv_b2', 'dezena', 100, new DateTimeImmutable('-7 days'), 5);
        assertSameValue('vencido', $n->ok('lista', SB)[0]['situacao']);
        $n->recusa(422, 'vale para extrações até', 'usar', sb_usar($vencido, $s->sorteio(), '27'));
    });
});

test('brinde: cancelar a aposta devolve com o vencimento original, e seis usos simultâneos gravam uma aposta', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sj_conta('sv_b3', 500);
        $id = sb_brinde('sv_b3');
        $vence = $n->ok('lista', SB)[0]['vence_em'];
        $a = $n->ok('usar', sb_usar($id, $s->sorteio()));
        assertSameValue('cancelada', $n->ok('cancelar', SJ + ['id' => $a['id']])['situacao']);
        $n->ok('cancelar', SJ + ['id' => $a['id']]);
        $b = $n->ok('lista', SB)[0];
        assertSameValue(['disponivel', $vence, null], [$b['situacao'], $b['vence_em'], $b['aposta_id']]);
        assertSameValue([500, 0], sw_saldo('sv_b3'));
        assertSameValue([], CarteiraConferencia::conferir()['diferencas']);
        seg_com_servidor(sj_ambiente($s->senha), function ($pedir, $porta) use ($n, $s, $id) {
            $r = sj_http($porta, $n, array_map(fn () => ['method' => 'usar'] + sb_usar($id, $s->sorteio()), range(1, 6)));
            assertSameValue([200 => 1, 422 => 5], array_replace([200 => 0, 422 => 0], array_count_values(array_column($r, 0))), json_encode($r, JSON_UNESCAPED_UNICODE));
        });
        $nova = $n->ok('lista', SB)[0]['aposta_id'];
        $n->ok('cancelar', SJ + ['id' => $a['id']]);
        assertSameValue($nova, $n->ok('lista', SB)[0]['aposta_id'], 'cancelar de novo a antiga não solta a nova');
    });
});

test('brinde: aviso de vencimento sai uma vez, um dia antes', function () {
    sv_com_comunidade(function () {
        $n = sj_conta('sv_b4', 0);
        $agora = new DateTimeImmutable();
        sb_brinde('sv_b4', 'milhar', 100, $agora);
        assertSameValue(0, Brinde::avisar($agora->modify('+5 days -1 second')));
        assertSameValue(1, Brinde::avisar($agora->modify('+5 days')));
        assertSameValue(0, Brinde::avisar($agora->modify('+5 days +1 hour')));
        $aviso = $n->ok('lista', SN)[0];
        assertSameValue(['brinde', '/palpites/brindes'], [$aviso['tipo'], $aviso['destino']]);
    });
});

test('comunidade de ponta a ponta: publicar, sair o resultado, pontuar, premiar e usar o brinde', function () {
    sv_com_comunidade(function (SjCenario $s) {
        $n = sv_palpiteiro('sv_ponta');
        [$semana, $a] = sr_semana($s, [['sv_ponta', 0, ['4827', '1111', '2222', '3333', '4444'], '10.0.0.1']]);
        sr_premios([1 => ['milhar', 100]]);
        $s->lancar($a, SJ_CINCO);
        Pontuacao::rodar();
        assertSameValue([$semana], Ranking::fechar()['fechadas']);
        $brinde = $n->ok('lista', SB)[0];
        assertSameValue(['milhar', 100, 'disponivel'], [$brinde['tipo'], $brinde['valor_centavos'], $brinde['situacao']]);
        $sorteio = $s->sorteio(1, 1); // o 0 é o que ficou na semana passada, ainda aberto
        $n->ok('usar', sb_usar($brinde['id'], $sorteio, '9050'));
        $s->lancar($sorteio, '9050,1364,4827,7788,0241');
        SiteApuracao::rodar();
        assertTrue(sw_saldo('sv_ponta')[0] > 0, 'o prêmio entrou no saldo');
        assertSameValue('premiada', $n->ok('lista', SJ)['itens'][0]['situacao']);
    });
});
