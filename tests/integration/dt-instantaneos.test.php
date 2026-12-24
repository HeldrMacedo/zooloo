<?php

declare(strict_types=1);

/**
 * Decisões de 2026-12-24 (docs/exec-plans/completed/2026-12-22-dt-instantaneos.md): teto por pule
 * mantido (B14), área dos instantâneos (B20) e cancelamento pelo painel (B16).
 * Helpers em jogos-instantaneos-banco, bilhete-instantaneo e escopo-gerente.
 */

test('instantâneo B14: o teto compara a previsão, não o prêmio de 1 ou 5 colocações; saldo do dia segura', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $m) {
        // As 100 dezenas: acerta sempre. Previsão = 60 (uma colocação).
        $pdo->exec("UPDATE cad_modalidade SET qtd_premios = 1 WHERE modalidade_id = {$m}");
        $teto = fn (int $v) => $pdo->exec("UPDATE cad_modalidade SET limite_min_sorteio_colocacao_diario = {$v} WHERE modalidade_id = {$m}");
        $vender = function (int $colFim) use ($pdo, $m) {
            return ji_sorteio_da_venda($pdo, ji_item($pdo, ji_bilhete($pdo), $m, ji_muitos_palpites(39), $colFim));
        };

        $teto(60);
        $uma = $vender(1);
        assertSameValue(60.0, (float) $uma['sorteado_valor'], 'uma colocação paga a previsão');

        $pdo->exec("UPDATE cad_modalidade SET qtd_premios = 5 WHERE modalidade_id = {$m}");
        $cinco = $vender(5);
        assertSameValue(300.0, (float) $cinco['sorteado_valor'], 'cinco colocações pagam 5 vezes o teto por pule');

        // Saldo do dia insuficiente: a soma já passou de 1, então só vale sorteio sem prêmio.
        // Metade das dezenas e uma colocação, para não esgotar as tentativas (lento em banco vazio, B81).
        $pdo->exec("UPDATE cad_modalidade SET limite_min_sorteio_diario = 1, qtd_premios = 1 WHERE modalidade_id = {$m}");
        $semSaldo = ji_sorteio_da_venda($pdo, ji_item($pdo, ji_bilhete($pdo), $m, ji_numeros(2, 50)));
        assertSameValue('N', $semSaldo['sorteado']);
    });
});

/** Desliga a extração instantânea só na área do vendedor (outra área continua ligada) durante $fn. */
function dti_sem_vinculo(PDO $pdo, int $extracaoId, callable $fn): void
{
    $area = (int) fx_vendedor($pdo)['area_id'];
    $outra = eg_id('cad_area', 'area_id');
    $pdo->exec("INSERT INTO cad_area (area_id, descricao, ativo) VALUES ({$outra}, 'TESTE-DTI', 'S')");
    $pdo->exec("INSERT INTO cfg_area_extracao (area_id, extracao_id, ativo) VALUES ({$outra}, {$extracaoId}, true)");
    $alternar = fn (string $v) => $pdo->exec("UPDATE cfg_area_extracao SET ativo = {$v} WHERE area_id = {$area} AND extracao_id = {$extracaoId}");
    $alternar('false');
    try {
        $fn();
    } finally {
        $alternar('true');
        $pdo->exec("DELETE FROM cfg_area_extracao WHERE area_id = {$outra}");
        $pdo->exec("DELETE FROM cad_area WHERE area_id = {$outra}");
    }
}

test('instantâneo B20: área sem a extração não vê o jogo, não vende nem vê o resultado', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $m, int $extracaoId) {
        bd_com_parametros(['ativo_instantaneo' => 'S'], function () use ($pdo, $m, $extracaoId) {
            $auth = ['id' => fx_vendedor($pdo)['usuario_id']];
            $siglas = fn () => array_column(ModalidadeRestService::jogos(['_auth' => $auth]), 'sigla');
            $resultados = fn () => array_column(
                ResultadoRestService::recentes(['_auth' => $auth, 'extracao_id' => $extracaoId])['resultados'], 'sorteio_id'
            );

            $sorteio = (int) bji_registrar([bji_item($m)])['sorteios'][0]['sorteio_id'];
            assertTrue(in_array('INST', $siglas(), true), 'área ligada vê o jogo');
            assertTrue(in_array($sorteio, $resultados(), true), 'área ligada vê o resultado');

            dti_sem_vinculo($pdo, $extracaoId, function () use ($m, $siglas, $resultados, $sorteio) {
                assertTrue(!in_array('INST', $siglas(), true), 'área desligada não vê o jogo');
                assertTrue(!in_array($sorteio, $resultados(), true), 'área desligada não vê o resultado');
                assertThrows(fn () => bji_registrar([bji_item($m)]), 'não está liberado para a sua área');
                $v = BilheteRestService::validar(bji_param([bji_item($m)], false));
                assertSameValue(false, $v['valido']);
            });
        });
    });
});

/** Bilhete de Dezena instantânea; $premiado força (ou impede) o prêmio. */
function dti_bilhete(PDO $pdo, int $m, bool $premiado): int
{
    $pdo->exec("UPDATE cad_modalidade SET limite_min_sorteio_diario = " . ($premiado ? 1000000 : 0) . " WHERE modalidade_id = {$m}");
    $jb = ji_bilhete($pdo);
    ji_item($pdo, $jb, $m, $premiado ? ji_muitos_palpites(39) : ji_numeros(2, 1), 5);
    return $jb;
}

test('instantâneo B16: Master e Administrador cancelam; Gerente não, nem em chamada direta', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $m) {
        eg_com_fixture(function (array $f) use ($pdo, $m) {
            $cancelar = fn (int $uid, int $jb) => eg_como($uid, fn () => CancelamentoPainel::cancelar($jb, 'venda errada'));
            $cancelado = fn (int $jb) => $pdo->query("SELECT cancelado FROM mov_jb WHERE jb_id = {$jb}")->fetchColumn();

            foreach (['admin', 'master'] as $perfil) {
                $jb = dti_bilhete($pdo, $m, false);
                assertThrows(fn () => $cancelar($f['usuarios'][0], $jb), 'Só Master e Administrador');
                assertSameValue('N', $cancelado($jb));
                $cancelar($f[$perfil], $jb);
                assertSameValue('S', $cancelado($jb));
                assertThrows(fn () => $cancelar($f[$perfil], $jb), 'já está cancelado');
            }
        });
    });
});

test('instantâneo B16: recusa premiado, prêmio pago, dia fechado, motivo curto e bilhete comum', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $m) {
        eg_com_fixture(function (array $f) use ($pdo, $m) {
            $cancelar = fn (int $jb, string $motivo = 'venda errada') =>
                eg_como($f['admin'], fn () => CancelamentoPainel::cancelar($jb, $motivo));

            $premiado = dti_bilhete($pdo, $m, true);
            assertThrows(fn () => $cancelar($premiado), 'premiado não pode ser cancelado');
            $pdo->exec("UPDATE mov_jb_sorteio SET sorteado_pago = 'S' WHERE jb_id = {$premiado}");
            assertThrows(fn () => $cancelar($premiado), 'premiado não pode ser cancelado');

            $jb = dti_bilhete($pdo, $m, false);
            assertThrows(fn () => $cancelar($jb, 'x'), 'Informe o motivo');
            $vendedor = fx_vendedor($pdo)['vendedor_id'];
            $pdo->exec("INSERT INTO mov_fechamento_dia (vendedor_id, data_referencia, data_hora)
                        SELECT vendedor_id, data_hora::date, data_hora FROM mov_jb WHERE jb_id = {$jb}");
            try {
                assertThrows(fn () => $cancelar($jb), 'Dia já fechado');
            } finally {
                $pdo->exec("DELETE FROM mov_fechamento_dia WHERE vendedor_id = {$vendedor}
                            AND data_referencia = (SELECT data_hora::date FROM mov_jb WHERE jb_id = {$jb})");
            }
            $cancelar($jb);
        });
    });

    bi_com_sorteio(function (PDO $pdo, int $sorteio) {
        eg_com_fixture(function (array $f) use ($pdo, $sorteio) {
            $mod = bm_garantir_modalidades($pdo, ['M']);
            $jb = 0;
            try {
                $jb = br_registrar($pdo, [bm_jogo($sorteio, $mod['mapa']['M'], ['1234'], 1, 1, 1.00, true)])['jb_id'];
                assertThrows(fn () => eg_como($f['admin'], fn () => CancelamentoPainel::cancelar($jb, 'venda errada')), 'Só bilhete instantâneo');
            } finally {
                $pdo->exec("DELETE FROM mov_jb WHERE jb_id = " . (int) $jb);
                bm_remover_modalidades($pdo, $mod['criadas']);
            }
        });
    });
});

test('instantâneo B16: cancelamento pelo painel não gasta a cota diária do vendedor no app', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $m) {
        eg_com_fixture(function (array $f) use ($pdo, $m) {
            bc_com_bilhete(function (PDO $pdo, int $sorteio, int $comum) use ($f, $m) {
                pv_com_flags(['pode_cancelar_qtde' => 1], function () use ($pdo, $f, $m, $comum) {
                    $inst = dti_bilhete($pdo, $m, false);
                    eg_como($f['admin'], fn () => CancelamentoPainel::cancelar($inst, 'venda errada'));
                    assertSameValue(true, bc_cancelar($comum)['cancelado']);
                });
            });
        });
    });
});

test('instantâneo B16: confirmação do painel sem o diálogo (GET ou token errado) não cancela', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $m) {
        eg_com_fixture(function (array $f) use ($pdo, $m) {
            $jb = dti_bilhete($pdo, $m, false);
            $antes = $_SERVER['REQUEST_METHOD'] ?? null;
            try {
                eg_saida(fn () => ConsultaVendasList::onCancelar(['nsu' => $jb]));
                $token = TSession::getValue('ConsultaVendasList_token_cancelar');
                foreach ([['GET', $token, 'N'], ['POST', null, 'N'], ['POST', 'forjado', 'N'], ['POST', $token, 'S']] as [$metodo, $enviado, $esperado]) {
                    $_SERVER['REQUEST_METHOD'] = $metodo;
                    eg_como($f['admin'], fn () => eg_saida(fn () => ConsultaVendasList::onConfirmarCancelamento(
                        ['nsu' => $jb, 'motivo' => 'venda errada', 'token' => $enviado]
                    )));
                    assertSameValue($esperado, $pdo->query("SELECT cancelado FROM mov_jb WHERE jb_id = {$jb}")->fetchColumn(), "{$metodo} {$enviado}");
                }
            } finally {
                $_SERVER['REQUEST_METHOD'] = $antes;
            }
        });
    });
});

test('instantâneo B18: fora da janela da área não vende; o reenvio ainda devolve o bilhete', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $m) {
        bd_com_parametros(['ativo_instantaneo' => 'S'], function () use ($pdo, $m) {
            $area = (int) fx_vendedor($pdo)['area_id'];
            $janela = fn (string $ini, string $fim) => $pdo->exec(
                "UPDATE cad_area SET instantaneo_hora_inicial = {$ini}, instantaneo_hora_final = {$fim} WHERE area_id = {$area}"
            );
            // Janela que com certeza não contém o instante: a outra metade do dia.
            $hora = (int) (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('H');
            $fora = $hora < 12 ? ["'14:00'", "'15:00'"] : ["'01:00'", "'02:00'"];
            $antes = $pdo->query("SELECT instantaneo_hora_inicial, instantaneo_hora_final FROM cad_area WHERE area_id = {$area}")
                ->fetch(PDO::FETCH_ASSOC);
            try {
                $janela("'00:00'", "'24:00'");
                $chave = 'inst-janela-' . bin2hex(random_bytes(6));
                $vendido = bji_registrar([bji_item($m)], $chave);

                $janela(...$fora);
                assertThrows(fn () => bji_registrar([bji_item($m)]), 'Fora do horário de venda');
                $v = BilheteRestService::validar(bji_param([bji_item($m)], false));
                assertSameValue(false, $v['valido']);
                assertSameValue($vendido['jb_id'], bji_registrar([bji_item($m)], $chave)['jb_id']);

                $janela('NULL', 'NULL');
                assertTrue(bji_registrar([bji_item($m)])['jb_id'] > 0);
                assertThrows(fn () => $janela("'10:00'", 'NULL'), 'cad_area_janela_instantaneo');
            } finally {
                $janela(...array_map(fn ($h) => $h === null ? 'NULL' : "'{$h}'", array_values($antes)));
            }
        });
    });
});

test('instantâneo B81: venda não paga o terno e o duque de dezena quando ninguém apostou neles', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $m) {
        // Tabelas sem linha viva, com páginas e analisadas (venda desfeita): o planejador estima
        // 1 linha e a apuração do terno levava 33 s.
        assertSameValue(0, (int) $pdo->query('SELECT COUNT(*) FROM mov_jb_sort_palpite')->fetchColumn(), 'tabela com sobras');
        $vender = function () use ($pdo, $m): array {
            return ji_sorteio_da_venda($pdo, ji_item($pdo, ji_bilhete($pdo), $m, ji_muitos_palpites(39)));
        };
        $desfazendo = function (callable $fn) use ($pdo): void {
            $pdo->beginTransaction();
            try {
                $fn();
            } finally {
                $pdo->rollBack();
            }
        };
        $desfazendo($vender);
        $pdo->exec('ANALYZE mov_jb, mov_jb_sorteio, mov_jb_sort_palpite');
        $desfazendo(function () use ($pdo, $vender) {
            $pdo->exec("SET LOCAL statement_timeout = '15s'");
            assertSameValue('S', $vender()['sorteado']);
        });
    });
});

test('apuração B81: terno e duque de dezena seguem premiando com a guarda', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $palpites = ['DD3Li' => '12x34', 'DD3L' => '12x34', 'DD3La' => '12x34',
                 'TD3Li' => '12x23x34', 'TD3L' => '00x12x34', 'TD3La' => '12x34x56'];
    // Um sorteio por modalidade: cada sigla precisa passar sozinha pela guarda.
    foreach ($palpites as $sigla => $palpite) {
        $mods = ['mapa' => [], 'criadas' => []];
        $extracaoId = 0;
        try {
            $mods = bm_garantir_modalidades($pdo, [$sigla]);
            [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, $vendedor);
            BilheteRestService::registrar([
                '_auth' => ['id' => $vendedor['usuario_id']],
                'data'  => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => [
                    bm_jogo($sorteioId, $mods['mapa'][$sigla], [$palpite], 1, 5, 1.00, false),
                ]],
            ]);

            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '1234,1200,0034,0560,0012' WHERE sorteio_id = {$sorteioId}");

            $item = $pdo->query("SELECT sorteado, sorteado_valor FROM mov_jb_sorteio WHERE sorteio_id = {$sorteioId}")
                ->fetch(PDO::FETCH_ASSOC);
            // Aposta de 1,00 paga o multiplicador, como a função sem a guarda pagava.
            $multiplicador = (float) $pdo->query("SELECT multiplicador FROM cad_modalidade WHERE modalidade_id = {$mods['mapa'][$sigla]}")->fetchColumn();
            assertSameValue('S', $item['sorteado'], "{$sigla} sem prêmio");
            assertSameValue($multiplicador, (float) $item['sorteado_valor'], "{$sigla}: prêmio");
        } finally {
            if ($extracaoId) {
                fx_limpar_extracao($pdo, $extracaoId);
            }
            bm_remover_modalidades($pdo, $mods['criadas']);
        }
    }
});

test('apuração B81: com aposta de terno e estatística vazia o resultado não demora minutos', function () {
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $mods = ['mapa' => [], 'criadas' => []];
    $extracaoId = 0;
    try {
        $mods = bm_garantir_modalidades($pdo, ['TD3L']);
        [$extracaoId, $sorteioId] = bm_abrir_sorteio($pdo, $vendedor);
        $pdo->exec("UPDATE cad_extracao SET premiacao_maxima = 10 WHERE extracao_id = {$extracaoId}");

        // Tabelas analisadas sem linha viva, com páginas (linhas desfeitas): o planejador estima 1 linha.
        assertSameValue(0, (int) $pdo->query('SELECT COUNT(*) FROM mov_jb_sort_palpite')->fetchColumn(), 'tabela com sobras');
        $premios = implode(',', array_map(fn ($i) => sprintf('premio_colocacao_%02d', $i), range(1, 10)));
        $pdo->beginTransaction();
        try {
            $pdo->exec('ALTER TABLE mov_jb_sort_palpite DISABLE TRIGGER ALL');
            $pdo->exec("INSERT INTO mov_jb_sort_palpite (jb_id, jb_sorteio_id, sorteio_id, modalidade_id, palpite, {$premios})
                        SELECT 0, 0, 0, 0, '0', 0,0,0,0,0,0,0,0,0,0 FROM generate_series(1, 200)");
        } finally {
            $pdo->rollBack();
        }
        $pdo->exec('ANALYZE mov_jb, mov_jb_sorteio, mov_jb_sort_palpite');

        $palpites = array_map(fn ($i) => sprintf('%02dx%02dx%02d', $i % 100, ($i + 7 + 10 * intdiv($i, 100)) % 100, ($i + 55) % 100), range(0, 199));
        foreach ([1, 2] as $bilhete) {
            BilheteRestService::registrar([
                '_auth' => ['id' => $vendedor['usuario_id']],
                'data'  => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => [
                    bm_jogo($sorteioId, $mods['mapa']['TD3L'], $palpites, 1, 5, 0.10, false),
                ]],
            ]);
        }

        $pdo->beginTransaction();
        try {
            $pdo->exec("SET LOCAL statement_timeout = '20s'");
            $pdo->exec("UPDATE mov_sorteio SET numeros_sorteados = '1234,1200,0034,0560,0012,1111,2222,3333,4444,5555' WHERE sorteio_id = {$sorteioId}");
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    } finally {
        if ($extracaoId) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
        bm_remover_modalidades($pdo, $mods['criadas']);
    }
});
