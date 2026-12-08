<?php

declare(strict_types=1);

/** Cria extração, roda $fn($pdo, $extracaoId) e sempre limpa. */
function sa_com_extracao(array $campos, callable $fn): void
{
    $pdo = fx_pdo();
    $id = fx_criar_extracao($pdo, $campos);
    try {
        $fn($pdo, $id);
    } finally {
        fx_limpar_extracao($pdo, $id);
    }
}

function sa_datas(array $abertos): array
{
    return array_column($abertos, 'data_sorteio');
}

const SA_SEG_SEX = ['segunda' => 'S', 'terca' => 'S', 'quarta' => 'S', 'quinta' => 'S', 'sexta' => 'S'];
const SA_TODOS = SA_SEG_SEX + ['sabado' => 'S', 'domingo' => 'S'];

test('sorteios abertos: criar extração só sábado gera 7 sábados seguidos', function () {
    sa_com_extracao(['sabado' => 'S'], function (PDO $pdo, int $id) {
        $datas = sa_datas(fx_abertos($pdo, $id));
        assertSameValue(7, count($datas));
        assertTrue($datas[0] >= fx_hoje(), 'primeiro sorteio não pode ser no passado');
        foreach ($datas as $i => $data) {
            assertSameValue(6, fx_dow($data), "{$data} deveria ser sábado");
            if ($i > 0) {
                $dias = (new DateTime($datas[$i - 1]))->diff(new DateTime($data))->days;
                assertSameValue(7, $dias, 'sábados consecutivos');
            }
        }
    });
});

test('sorteios abertos: criar extração seg–sex gera 7 dias úteis sem pular', function () {
    sa_com_extracao(SA_SEG_SEX, function (PDO $pdo, int $id) {
        $datas = sa_datas(fx_abertos($pdo, $id));
        assertSameValue(7, count($datas));
        assertSameValue(7, count(array_unique($datas)));
        $esperado = [];
        $d = new DateTime($datas[0]);
        while (count($esperado) < 7) {
            if (!in_array((int) $d->format('w'), [0, 6], true)) {
                $esperado[] = $d->format('Y-m-d');
            }
            $d->modify('+1 day');
        }
        assertSameValue($esperado, $datas);
    });
});

test('sorteios abertos: números dos sorteios seguem a ordem das datas', function () {
    sa_com_extracao(SA_TODOS, function (PDO $pdo, int $id) {
        $abertos = fx_abertos($pdo, $id);
        $numeros = array_map('intval', array_column($abertos, 'sorteio_numero'));
        assertSameValue(range(1, 7), $numeros);
        $ultimo = (int) $pdo->query("SELECT ultimo_sorteio_numero FROM cad_extracao WHERE extracao_id = {$id}")->fetchColumn();
        assertSameValue(7, $ultimo);
    });
});

test('sorteios abertos: hora_sorteio igual à hora limite da extração', function () {
    sa_com_extracao(SA_TODOS + ['hora_limite' => '23:58:00'], function (PDO $pdo, int $id) {
        foreach (fx_abertos($pdo, $id) as $s) {
            assertSameValue('23:58:00', $s['hora_sorteio']);
        }
    });
});

test('sorteios abertos: hoje após a hora limite é pulado', function () {
    sa_com_extracao(SA_TODOS + ['hora_limite' => '00:00:01'], function (PDO $pdo, int $id) {
        assertSameValue(fx_hoje(1), fx_abertos($pdo, $id)[0]['data_sorteio']);
    });
    sa_com_extracao(SA_TODOS + ['hora_limite' => '23:59:59'], function (PDO $pdo, int $id) {
        assertSameValue(fx_hoje(), fx_abertos($pdo, $id)[0]['data_sorteio']);
    });
});

test('sorteios abertos: extração instantânea não gera sorteio', function () {
    // Só pode existir uma extração instantânea (uq_cad_extracao_instantanea): a do banco sai do
    // caminho e volta no fim.
    $pdo = fx_pdo();
    $existente = (int) $pdo->query("SELECT MIN(extracao_id) FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchColumn();
    if ($existente) {
        $pdo->exec("UPDATE cad_extracao SET extracao_instantanea = 'N' WHERE extracao_id = {$existente}");
    }
    try {
        sa_com_extracao(SA_TODOS + ['extracao_instantanea' => 'S'], function (PDO $pdo, int $id) {
            assertSameValue(0, count(fx_abertos($pdo, $id)));
        });
    } finally {
        if ($existente) {
            $pdo->exec("UPDATE cad_extracao SET extracao_instantanea = 'S' WHERE extracao_id = {$existente}");
        }
    }
});

test('sorteios abertos: encerrar sorteio gera mais um no próximo dia válido', function () {
    sa_com_extracao(['sabado' => 'S'], function (PDO $pdo, int $id) {
        $antes = sa_datas(fx_abertos($pdo, $id));
        fx_encerrar($pdo, (int) fx_abertos($pdo, $id)[0]['sorteio_id']);
        $depois = sa_datas(fx_abertos($pdo, $id));
        assertSameValue(7, count($depois));
        $proximo = (new DateTime(end($antes)))->modify('+7 day')->format('Y-m-d');
        assertSameValue($proximo, end($depois));
    });
});

test('sorteios abertos: encerrar fora de ordem não duplica', function () {
    sa_com_extracao(SA_TODOS, function (PDO $pdo, int $id) {
        fx_encerrar($pdo, (int) fx_abertos($pdo, $id)[2]['sorteio_id']);
        $datas = sa_datas(fx_abertos($pdo, $id));
        assertSameValue(7, count($datas));
        assertSameValue(7, count(array_unique($datas)));
    });
});

test('sorteios abertos: mudar dias apaga só sorteios sem aposta do dia desmarcado', function () {
    sa_com_extracao(SA_SEG_SEX, function (PDO $pdo, int $id) {
        $pdo->exec("UPDATE cad_extracao SET segunda = 'N' WHERE extracao_id = {$id}");
        $datas = sa_datas(fx_abertos($pdo, $id));
        assertSameValue(7, count($datas));
        foreach ($datas as $data) {
            assertTrue(in_array(fx_dow($data), [2, 3, 4, 5], true), "{$data} deveria ser ter–sex");
        }
    });
});

test('sorteios abertos: mudar dias preserva sorteio com aposta', function () {
    sa_com_extracao(SA_SEG_SEX, function (PDO $pdo, int $id) {
        $segunda = null;
        foreach (fx_abertos($pdo, $id) as $s) {
            if (fx_dow($s['data_sorteio']) === 1) {
                $segunda = $s;
                break;
            }
        }
        assertTrue($segunda !== null, 'deveria haver uma segunda entre os abertos');
        fx_aposta($pdo, (int) $segunda['sorteio_id']);

        $pdo->exec("UPDATE cad_extracao SET segunda = 'N' WHERE extracao_id = {$id}");
        $ids = array_map('intval', array_column(fx_abertos($pdo, $id), 'sorteio_id'));
        assertTrue(in_array((int) $segunda['sorteio_id'], $ids, true), 'segunda com aposta deve continuar aberta');
    });
});

test('sorteios abertos: mudar hora limite atualiza hora dos abertos futuros', function () {
    sa_com_extracao(SA_TODOS, function (PDO $pdo, int $id) {
        $pdo->exec("UPDATE cad_extracao SET hora_limite = '23:30:00' WHERE extracao_id = {$id}");
        $abertos = fx_abertos($pdo, $id);
        assertSameValue(7, count($abertos));
        foreach ($abertos as $s) {
            assertSameValue('23:30:00', $s['hora_sorteio']);
        }
    });
});

test('sorteios abertos: desativar extração apaga abertos sem aposta', function () {
    sa_com_extracao(SA_TODOS, function (PDO $pdo, int $id) {
        $pdo->exec("UPDATE cad_extracao SET ativo = 'N' WHERE extracao_id = {$id}");
        assertSameValue(0, count(fx_abertos($pdo, $id)));
    });
});

test('sorteios abertos: índice impede dois abertos da mesma extração na mesma data', function () {
    sa_com_extracao(SA_TODOS, function (PDO $pdo, int $id) {
        $data = fx_abertos($pdo, $id)[0]['data_sorteio'];
        try {
            $pdo->exec("INSERT INTO mov_sorteio (extracao_id, data_sorteio, hora_sorteio, sorteio_numero, situacao)
                        VALUES ({$id}, '{$data}', '23:59:59', 9000, 'A')");
        } catch (PDOException $e) {
            assertContainsText('uq_mov_sorteio_aberto_extracao_data', $e->getMessage());
            return;
        }
        throw new RuntimeException('INSERT duplicado deveria falhar');
    });
});
