<?php

declare(strict_types=1);

function sr_auth(): array
{
    return ['id' => fx_vendedor(fx_pdo())['usuario_id']];
}

function sr_abertos(?string $data): array
{
    $param = ['_auth' => sr_auth(), 'data' => []];
    if ($data !== null) {
        $param['data']['data_sorteio'] = $data;
    }
    return SorteioRestService::abertos($param);
}

test('rest sorteio: abertos com data passada é recusado', function () {
    assertThrows(fn () => sr_abertos(fx_hoje(-1)), 'Data do sorteio não pode ser anterior a hoje');
});

test('rest sorteio: abertos com data inválida é recusado', function () {
    assertThrows(fn () => sr_abertos('15/11/2026'), 'data_sorteio inválida');
    assertThrows(fn () => sr_abertos('2026-02-30'), 'data_sorteio inválida');
});

test('rest sorteio: abertos sem data usa hoje em São Paulo', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $ids = array_column(sr_abertos(null), 'sorteio_id');
        assertTrue(in_array(sd_sorteio_na_data($pdo, $id, fx_hoje()), $ids, true), 'sorteio de hoje da extração de teste');
    });
});

test('rest sorteio: abertos de amanhã devolve sorteio da extração de teste', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje(1));
        $linha = array_values(array_filter(sr_abertos(fx_hoje(1)), fn ($s) => $s['sorteio_id'] === $sid))[0] ?? null;
        assertTrue($linha !== null, 'sorteio de amanhã deveria estar em abertos');
        assertSameValue($id, $linha['extracao_id']);
        assertSameValue(fx_hoje(1), $linha['data_sorteio']);
        assertTrue($linha['minutos_restantes'] > 0, 'minutos_restantes > 0');
        assertSameValue(false, $linha['urgente']);
    });
});

test('rest sorteio: abertos marca urgente quando faltam 30 minutos ou menos', function () {
    $limite = (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->modify('+10 minutes');
    if ($limite->format('Y-m-d') !== fx_hoje()) {
        return; // perto da meia-noite o limite cairia amanhã; o caso é coberto nos demais dias
    }
    sd_com_extracao(['hora_limite' => $limite->format('H:i:s')], function (PDO $pdo, int $id) {
        $sid = sd_sorteio_na_data($pdo, $id, fx_hoje());
        $linha = array_values(array_filter(sr_abertos(fx_hoje()), fn ($s) => $s['sorteio_id'] === $sid))[0];
        assertTrue($linha['minutos_restantes'] <= 30, 'minutos_restantes <= 30');
        assertSameValue(true, $linha['urgente']);
    });
});

test('rest sorteio: datas inclui as datas da extração de teste em ordem', function () {
    sd_com_extracao([], function (PDO $pdo, int $id) {
        $datas = SorteioRestService::datas(['_auth' => sr_auth()]);
        foreach (array_column(fx_abertos($pdo, $id), 'data_sorteio') as $data) {
            assertTrue(in_array($data, $datas, true), "{$data} deveria estar em datas");
        }
        $ordenadas = $datas;
        sort($ordenadas);
        assertSameValue($ordenadas, $datas);
    });
});

test('rest sorteio: vendedor inexistente é recusado', function () {
    assertThrows(fn () => SorteioRestService::datas(['_auth' => ['id' => 987654321]]), 'Vendedor não encontrado');
    assertThrows(
        fn () => SorteioRestService::abertos(['_auth' => ['id' => 987654321], 'data' => []]),
        'Vendedor não encontrado'
    );
});
