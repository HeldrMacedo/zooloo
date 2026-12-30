<?php

declare(strict_types=1);

/** Meio de pagamento na venda e Pix InfinitePay (ADR-003). A InfinitePay é simulada em `InfinitePay::$transporte`. */

/** InfinitePay simulada: registra as chamadas em `->chamadas`; `->links` e `->check` podem ser trocados. */
function px_infinitepay(): object
{
    return new class {
        public array $chamadas = [];
        public $links;
        public $check;
        public function __construct()
        {
            $this->links = fn (array $c) => ['url' => 'https://checkout.infinitepay.io/loja?lenc=' . $c['order_nsu']];
            $this->check = fn (array $c) => ['success' => true, 'paid' => true, 'amount' => 100, 'paid_amount' => 100, 'capture_method' => 'pix'];
        }
        public function __invoke(string $caminho, array $corpo): array
        {
            $this->chamadas[] = [$caminho, $corpo];
            return $caminho === '/links' ? ($this->links)($corpo) : ($this->check)($corpo);
        }
        public function quantas(string $caminho): int
        {
            return count(array_filter($this->chamadas, fn ($c) => $c[0] === $caminho));
        }
    };
}

/** Sorteio aberto, Pix liberado e configurado; devolve bloqueios e ambiente ao que eram. */
function px_com_pix(callable $fn): void
{
    bi_com_sorteio(function (PDO $pdo, int $sorteio) use ($fn) {
        $bloqueios = $pdo->query('SELECT * FROM cfg_meio_pagamento_bloqueio')->fetchAll();
        $pdo->exec('DELETE FROM cfg_meio_pagamento_bloqueio');
        foreach (['HANDLE' => 'loja-teste', 'API_KEY' => 'inchk_teste', 'URL_PUBLICA' => 'https://zooloo.exemplo/'] as $nome => $valor) {
            putenv("INFINITEPAY_{$nome}={$valor}");
        }
        InfinitePay::$transporte = $ip = px_infinitepay();
        try {
            $fn($pdo, $sorteio, $ip);
        } finally {
            InfinitePay::$transporte = null;
            foreach (['HANDLE', 'API_KEY', 'URL_PUBLICA'] as $nome) putenv("INFINITEPAY_{$nome}");
            $pdo->exec("DELETE FROM mov_pix_cobranca WHERE chave_idempotencia LIKE 'teste-%'");
            $pdo->exec('DELETE FROM cfg_meio_pagamento_bloqueio');
            foreach ($bloqueios as $b) {
                $pdo->prepare('INSERT INTO cfg_meio_pagamento_bloqueio (bloqueio_id, meio, area_id, vendedor_id) VALUES (?, ?, ?, ?)')
                    ->execute([$b['bloqueio_id'], $b['meio'], $b['area_id'], $b['vendedor_id']]);
            }
        }
    });
}

function px_vender(PDO $pdo, int $sorteio, string $chave, string $meio = 'PIX', float $valor = 1.00): array
{
    return BilheteRestService::registrar([
        '_auth' => fd_auth(),
        'data'  => [
            'terminal_id'        => bm_terminal($pdo, fx_vendedor($pdo)),
            'chave_idempotencia' => $chave,
            'meio_pagamento'     => $meio,
            'jogos'              => [[
                'sorteio_id' => $sorteio, 'modalidade_id' => fd_modalidade_mb($pdo), 'palpites' => ['1234'],
                'colocacao_inicial' => 1, 'colocacao_final' => 1, 'valor_palpite' => $valor,
            ]],
        ],
    ]);
}

function px_cobranca(PDO $pdo, string $chave): array
{
    $stmt = $pdo->prepare('SELECT * FROM mov_pix_cobranca WHERE chave_idempotencia = ?');
    $stmt->execute([$chave]);
    return $stmt->fetch() ?: [];
}

function px_avisar(PDO $pdo, string $chave): int
{
    return CobrancaPix::receberAviso(['order_nsu' => px_cobranca($pdo, $chave)['order_nsu'], 'transaction_nsu' => 'tx-1', 'invoice_slug' => 'abc']);
}

function px_status(string $chave): array
{
    return PagamentoRestService::status(['_auth' => fd_auth(), 'chave_idempotencia' => $chave]);
}

function px_descartar(string $chave): array
{
    return BilheteRestService::resolverPendencia(['_auth' => fd_auth(), 'chave_idempotencia' => $chave]);
}

test('pix: bilhete só nasce depois do payment_check pago, e o link leva prazo, pagamento único e centavos', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        $chave = bi_chave();
        $r = px_vender($pdo, $sorteio, $chave);
        assertSameValue(true, $r['aguardando_pagamento']);
        assertSameValue('aguardando', $r['cobranca']['situacao']);
        assertSameValue(1.0, $r['cobranca']['valor']);
        assertTrue($r['cobranca']['segundos_restantes'] > 290 && $r['cobranca']['segundos_restantes'] <= 300);
        assertSameValue(0, bi_qtde_com_chave($pdo, $chave), 'sem bilhete antes de pagar');

        [$caminho, $corpo] = $ip->chamadas[0];
        $c = px_cobranca($pdo, $chave);
        assertSameValue('/links', $caminho);
        assertSameValue(100, $corpo['items'][0]['price']);
        assertSameValue($c['order_nsu'], $corpo['order_nsu']);
        assertSameValue(true, $corpo['options']['single_payment']);
        assertSameValue(strtotime($c['expira_em']), strtotime($corpo['options']['valid_until']));
        assertSameValue('https://zooloo.exemplo/pix.php', $corpo['webhook_url']);

        assertSameValue('aguardando', px_status($chave)['situacao']);
        assertSameValue(200, px_avisar($pdo, $chave));
        assertSameValue(200, px_avisar($pdo, $chave), 'aviso repetido');
        assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
        assertSameValue(1, $ip->quantas('/payment_check'), 'pago não consulta de novo');

        $s = px_status($chave);
        assertSameValue('paga', $s['situacao']);
        assertSameValue('PIX', $s['bilhete']['meio_pagamento']);
        assertSameValue((int) px_cobranca($pdo, $chave)['jb_id'], $s['bilhete']['jb_id']);

        // Reenvio do registrar depois de pago devolve o bilhete.
        $reenvio = px_vender($pdo, $sorteio, $chave);
        assertSameValue(true, $reenvio['reenvio']);
        assertSameValue($s['bilhete']['jb_id'], $reenvio['jb_id']);
    });
});

test('pix: repetir o registrar não cria outro link nem outra cobrança', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        $chave = bi_chave();
        $a = px_vender($pdo, $sorteio, $chave);
        $b = px_vender($pdo, $sorteio, $chave);
        assertSameValue($a['cobranca']['url'], $b['cobranca']['url']);
        assertSameValue(1, $ip->quantas('/links'));
        assertThrows(fn () => px_vender($pdo, $sorteio, $chave, 'DINHEIRO'), 'já tem um Pix gerado');
    });
});

test('pix: aviso forjado, malformado ou de cobrança desconhecida não emite', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave);
        foreach ([['success' => false, 'paid' => true], ['success' => true, 'paid' => false], ['success' => 'true', 'paid' => 'true'], []] as $resposta) {
            $ip->check = fn () => $resposta;
            assertSameValue(400, px_avisar($pdo, $chave));
        }
        $consultas = $ip->quantas('/payment_check');
        assertSameValue(400, CobrancaPix::receberAviso(['order_nsu' => 'zoo-nao-existe', 'transaction_nsu' => 'x', 'invoice_slug' => 'y', 'paid' => true]));
        assertSameValue(400, CobrancaPix::receberAviso(['order_nsu' => ['a'], 'transaction_nsu' => 'x', 'slug' => 'y']));
        assertSameValue(400, CobrancaPix::receberAviso([]));
        assertSameValue($consultas, $ip->quantas('/payment_check'), 'sem cobrança não consulta');
        assertSameValue(0, bi_qtde_com_chave($pdo, $chave));

        $ip->check = fn () => throw new RuntimeException('fora do ar');
        assertSameValue(400, px_avisar($pdo, $chave), 'a InfinitePay reenvia');
        assertSameValue('PENDENTE', px_cobranca($pdo, $chave)['status']);
    });
});

test('pix: cartão ou valor menor não emite e fica a estornar', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        foreach ([['credit_card', 120, 'Pago com cartão'], ['pix', 99, 'Pago valor menor que o cobrado']] as [$meio, $pago, $motivo]) {
            $chave = bi_chave();
            px_vender($pdo, $sorteio, $chave);
            $ip->check = fn () => ['success' => true, 'paid' => true, 'amount' => 100, 'paid_amount' => $pago, 'capture_method' => $meio];
            assertSameValue(200, px_avisar($pdo, $chave));
            $s = px_status($chave);
            assertSameValue(['estorno', $motivo, null], [$s['situacao'], $s['motivo'], $s['bilhete']]);
            assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
        }
    });
});

test('pix: confirmação depois dos 5 minutos emite se o sorteio está aberto; depois da hora-limite, estorna', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        [$a, $b] = [bi_chave(), bi_chave()];
        foreach ([$a, $b] as $chave) {
            px_vender($pdo, $sorteio, $chave);
            $pdo->prepare("UPDATE mov_pix_cobranca SET expira_em = criado_em - interval '1 minute' WHERE chave_idempotencia = ?")->execute([$chave]);
            $s = px_status($chave);
            assertSameValue(['expirada', null, 0], [$s['situacao'], $s['url'], $s['segundos_restantes']]);
        }
        assertSameValue(200, px_avisar($pdo, $a));
        assertSameValue('paga', px_status($a)['situacao']);

        $pdo->exec("UPDATE cad_extracao SET hora_limite = '00:00:00' WHERE extracao_id = (SELECT extracao_id FROM mov_sorteio WHERE sorteio_id = {$sorteio})");
        $pdo->exec("UPDATE mov_sorteio SET data_sorteio = '" . fx_hoje() . "' WHERE sorteio_id = {$sorteio}");
        assertSameValue(200, px_avisar($pdo, $b));
        $s = px_status($b);
        assertSameValue('estorno', $s['situacao']);
        assertContainsText('já encerrado', $s['motivo']);
        assertSameValue(0, bi_qtde_com_chave($pdo, $b));
    });
});

test('pix: descartar cancela a cobrança; pago depois disso vai para estorno', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave);
        assertSameValue('descartada', px_descartar($chave)['estado']);
        assertSameValue('cancelada', px_status($chave)['situacao']);
        assertThrows(fn () => px_vender($pdo, $sorteio, $chave), 'descartada');
        assertSameValue(200, px_avisar($pdo, $chave));
        assertSameValue('Pago depois de cancelada', px_status($chave)['motivo']);
        assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
    });
});

test('pix: paga sem bilhete por erro técnico não pode ser descartada e sai no reprocessar', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave);
        $pdo->exec("CREATE FUNCTION tst_pix_falha() RETURNS trigger LANGUAGE plpgsql AS \$f\$ BEGIN RAISE EXCEPTION 'falha tecnica'; END \$f\$");
        $pdo->exec('CREATE TRIGGER tst_pix_falha BEFORE INSERT ON mov_jb FOR EACH ROW EXECUTE FUNCTION tst_pix_falha()');
        try {
            assertSameValue(400, px_avisar($pdo, $chave), 'a InfinitePay reenvia');
            assertSameValue('confirmando', px_status($chave)['situacao'], 'a consulta do app não falha');
            CobrancaPix::reprocessar();
            assertSameValue('CONFIRMANDO', px_cobranca($pdo, $chave)['status']);
            assertThrows(fn () => px_descartar($chave), 'já foi recebido');
            assertThrows(fn () => FechamentoDiaRestService::fechar(['_auth' => fd_auth()]), 'Pix aguardando pagamento');
        } finally {
            $pdo->exec('DROP FUNCTION tst_pix_falha() CASCADE');
        }
        CobrancaPix::reprocessar();
        assertSameValue('PAGA', px_cobranca($pdo, $chave)['status']);
        assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
    });
});

test('pix: vendedor desativado, valor mudado ou meio bloqueado depois da cobrança', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        [$a, $b, $c] = [bi_chave(), bi_chave(), bi_chave()];
        foreach ([$a, $b, $c] as $chave) px_vender($pdo, $sorteio, $chave);
        pv_com_flags(['ativo' => 'N'], fn () => assertSameValue(200, px_avisar($pdo, $a)));
        assertSameValue('Vendedor inativo ou com outro usuário', px_cobranca($pdo, $a)['motivo']);

        $pdo->prepare('UPDATE mov_pix_cobranca SET valor = 1.01 WHERE chave_idempotencia = ?')->execute([$b]);
        $pdo->prepare("UPDATE mov_pix_cobranca SET status = 'CONFIRMANDO' WHERE chave_idempotencia = ?")->execute([$b]);
        assertContainsText('valor da aposta mudou', (string) px_status($b)['motivo']);

        MeioPagamento::bloquear($pdo, 'PIX', null, null);
        assertSameValue(200, px_avisar($pdo, $c));
        assertSameValue('paga', px_status($c)['situacao'], 'bloqueio novo não atinge o que já foi cobrado');
    });
});

test('meios: bloqueio por banca, área e vendedor; o mais restritivo vence e o registrar recusa', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        $v = fx_vendedor($pdo);
        $codigos = fn () => array_column(PagamentoRestService::meios(['_auth' => fd_auth()])['meios'], 'codigo');
        assertSameValue(['DINHEIRO', 'PIX'], $codigos());
        foreach ([[null, null], [$v['area_id'], null], [null, $v['vendedor_id']]] as [$area, $vendedor]) {
            foreach (['PIX' => ['DINHEIRO'], 'DINHEIRO' => ['PIX']] as $meio => $resta) {
                MeioPagamento::bloquear($pdo, $meio, $area, $vendedor);
                MeioPagamento::bloquear($pdo, $meio, $area, $vendedor); // repetido não falha
                assertSameValue($resta, $codigos());
                assertThrows(fn () => px_vender($pdo, $sorteio, bi_chave(), $meio), 'não está liberado');
                MeioPagamento::liberar($pdo, (int) $pdo->query('SELECT bloqueio_id FROM cfg_meio_pagamento_bloqueio')->fetchColumn());
                assertSameValue(['DINHEIRO', 'PIX'], $codigos());
            }
        }
        assertThrows(fn () => MeioPagamento::bloquear($pdo, 'PIX', 1, 1), 'não os dois');
        assertThrows(fn () => MeioPagamento::bloquear($pdo, 'CHEQUE', null, null), 'Escolha o meio');
        putenv('INFINITEPAY_API_KEY');
        assertSameValue(['DINHEIRO', 'PIX'], $codigos(), 'a chave é opcional');
        putenv('INFINITEPAY_HANDLE');
        assertSameValue(['DINHEIRO'], $codigos(), 'sem handle não há Pix');
    });
});

test('registrar: sem meio é dinheiro; meio inválido, sem chave, aposta ruim e abaixo do mínimo são recusados', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        assertSameValue('DINHEIRO', bi_vender($pdo, $sorteio, bi_chave())['meio_pagamento']);
        assertSameValue('DINHEIRO', px_vender($pdo, $sorteio, bi_chave(), 'DINHEIRO')['meio_pagamento']);
        assertThrows(fn () => px_vender($pdo, $sorteio, bi_chave(), 'CHEQUE'), 'Meio de pagamento inválido');
        assertThrows(fn () => px_vender($pdo, $sorteio, ''), 'precisa da chave_idempotencia');
        assertThrows(fn () => px_vender($pdo, $sorteio, bi_chave(), 'PIX', 0.50), 'valor mínimo no Pix');
        assertThrows(fn () => px_vender($pdo, 0, bi_chave()), 'sorteio_id inválido');
        assertThrows(fn () => BilheteRestService::registrar(['data' => ['meio_pagamento' => 'PIX']]), 'não autenticado');
        assertSameValue(0, $ip->quantas('/links'));
    });
});

test('pix: falha ao criar o link cancela a cobrança e só aceita URL da InfinitePay', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        foreach ([fn () => throw new RuntimeException('HTTP 500'), fn () => ['ok' => true], fn () => ['url' => 'https://infinitepay.io.golpe.com/x'],
                  fn () => ['receipt_url' => 'https://recibo.infinitepay.io/x'], fn () => ['url' => ['https://checkout.infinitepay.io/x']]] as $links) {
            $ip->links = $links;
            $chave = bi_chave();
            assertThrows(fn () => px_vender($pdo, $sorteio, $chave), 'Não foi possível gerar o Pix');
            assertSameValue('CANCELADA', px_cobranca($pdo, $chave)['status']);
        }
    });
});

test('pix: não fecha o dia com cobrança em aberto; expirada não impede', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave);
        assertThrows(fn () => FechamentoDiaRestService::fechar(['_auth' => fd_auth()]), 'Pix aguardando pagamento');
        assertSameValue(false, FechamentoDiaRestService::situacao(['_auth' => fd_auth()])['fechado']);

        $pdo->prepare("UPDATE mov_pix_cobranca SET expira_em = criado_em - interval '1 minute' WHERE chave_idempotencia = ?")->execute([$chave]);
        assertSameValue(true, FechamentoDiaRestService::fechar(['_auth' => fd_auth()])['fechado']);
        assertSameValue(200, px_avisar($pdo, $chave));
        assertContainsText('Dia fechado', (string) px_status($chave)['motivo']);
        assertThrows(fn () => px_vender($pdo, $sorteio, bi_chave()), 'Dia fechado');
    });
});

test('pix: não entra no caixa nem no valor a recolher; a comissão vira crédito', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        $v = fx_vendedor($pdo);
        $caixa = fn () => CaixaRestService::resumo(['_auth' => fd_auth()]);
        $coleta = fn () => Dinheiro::de(Coleta::saldos($pdo, [$v['vendedor_id'] => 'x'], date('Y-m-d'))[$v['vendedor_id']]['saldo_atual'] ?? 0);
        [$c0, $s0] = [$caixa(), $coleta()];

        $ip->check = fn () => ['success' => true, 'paid' => true, 'amount' => 1000, 'paid_amount' => 1000, 'capture_method' => 'pix'];
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave, 'PIX', 10.00);
        px_avisar($pdo, $chave);
        $jb = (int) px_cobranca($pdo, $chave)['jb_id'];
        $pdo->exec("UPDATE mov_jb SET comissao_valor = 2 WHERE jb_id = {$jb}");
        $c1 = $caixa();
        $delta = fn (string $campo) => Dinheiro::de($c1[$campo])->subtrair(Dinheiro::de($c0[$campo] ?? 0))->paraBanco();
        assertSameValue(['10.00', '10.00', '0.00', '0.00'], [$delta('total_vendido'), $delta('total_pix'), $delta('total_dinheiro'), $delta('saldo_liquido')]);
        assertSameValue('-2.00', $coleta()->subtrair($s0)->paraBanco());

        // Cancelado: sai do Pix do caixa e entra na lista de estorno.
        pv_com_flags(['pode_cancelar' => 'S', 'pode_cancelar_tempo' => '00:00:00', 'pode_cancelar_qtde' => 0], fn () => bc_cancelar($jb));
        assertSameValue($c0['total_pix'], $caixa()['total_pix']);
        assertSameValue('Bilhete cancelado', px_cobranca($pdo, $chave)['motivo']);
        assertSameValue('ESTORNAR', px_cobranca($pdo, $chave)['status']);
    });
});

test('pix: relatórios financeiros separam dinheiro e Pix', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave);
        px_avisar($pdo, $chave);
        px_vender($pdo, $sorteio, bi_chave(), 'DINHEIRO', 3.00);
        tl_como_master(function () use ($pdo) {
            $area = fx_vendedor($pdo)['area_id'];
            foreach (['GeralCaixaJbList', 'GeralFinanceiroList'] as $classe) {
                \Adianti\Registry\TSession::setValue("{$classe}_filter", ['data_ini' => date('Y-m-d'), 'data_fim' => date('Y-m-d'), 'area_id' => $area]);
                try {
                    eg_saida(function () use ($classe, &$totais) {
                        $page = new $classe();
                        $page->onReload([]);
                        $totais = (fn () => $this->totais)->call($page);
                    });
                } finally {
                    \Adianti\Registry\TSession::setValue("{$classe}_filter", null);
                }
                assertTrue(Dinheiro::de($totais['pix'])->comparar(Dinheiro::de(1)) >= 0, "{$classe} pix");
                assertSameValue(
                    Dinheiro::de($totais['apurado'])->paraBanco(),
                    Dinheiro::de($totais['dinheiro'])->somar(Dinheiro::de($totais['pix']))->paraBanco(),
                    $classe
                );
            }
        });
    });
});

test('painel: bloqueio pela tela, lista de estorno e baixa só por Master e Administrador', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave);
        $ip->check = fn () => ['success' => true, 'paid' => true, 'amount' => 100, 'paid_amount' => 100, 'capture_method' => 'credit_card'];
        px_avisar($pdo, $chave);
        $id = (int) px_cobranca($pdo, $chave)['cobranca_id'];

        eg_com_fixture(function (array $f) use ($pdo, $id, $chave) {
            eg_como($f['admin'], function () use ($pdo, $f) {
                $html = tl_tela('MeioPagamentoList', ['meio' => 'PIX', 'area_id' => (string) $f['areas'][0], 'vendedor_id' => ''], fn ($p) => $p->onSave([]));
                assertContainsText('Área: ', $html);
                $b = $pdo->query('SELECT * FROM cfg_meio_pagamento_bloqueio')->fetch();
                assertSameValue(['PIX', $f['areas'][0]], [$b['meio'], (int) $b['area_id']]);
                eg_saida(fn () => MeioPagamentoList::onConfirmLiberar(['bloqueio_id' => $b['bloqueio_id']]));
                assertSameValue(0, (int) $pdo->query('SELECT COUNT(*) FROM cfg_meio_pagamento_bloqueio')->fetchColumn());
                $_POST = ['meio' => '', 'area_id' => '', 'vendedor_id' => ''];
                assertContainsText('Escolha o meio', eg_saida(fn () => (new MeioPagamentoList())->onSave([])));
                putenv('INFINITEPAY_HANDLE');
                $html = tl_tela('MeioPagamentoList', ['meio' => 'DINHEIRO', 'area_id' => '', 'vendedor_id' => (string) fx_vendedor($pdo)['vendedor_id']], fn ($p) => $p->onSave([]));
                putenv('INFINITEPAY_HANDLE=loja-teste');
                assertContainsText('Pix indisponível', $html);
                assertContainsText('Vendedor: ', $html);
                assertContainsText('Liberar este meio', eg_saida(fn () => MeioPagamentoList::onLiberar(['bloqueio_id' => 1])));

                assertContainsText('Pago com cartão', tl_tela('CobrancaPixList', ['status' => 'ESTORNAR'], fn ($p) => $p->onSearch([])));
                assertTrue(!str_contains(tl_tela('CobrancaPixList', ['status' => 'PAGA'], fn ($p) => $p->onSearch([])), 'Pago com cartão'));
                \Adianti\Registry\TSession::setValue('CobrancaPixList_status', null);
            });
            assertThrows(fn () => eg_como($f['usuarios'][0], fn () => CobrancaPix::marcarEstornada($id)), 'Só Master e Administrador');
            assertContainsText('não devolve o dinheiro', eg_saida(fn () => CobrancaPixList::onEstornar(['cobranca_id' => $id])));
            eg_como($f['admin'], fn () => eg_saida(fn () => CobrancaPixList::onConfirmEstornar(['cobranca_id' => $id])));
            $c = px_cobranca($pdo, $chave);
            assertSameValue(['ESTORNADA', $f['admin']], [$c['status'], (int) $c['estornado_usuario_id']]);
            assertContainsText('não está aguardando', eg_como($f['admin'], fn () => eg_saida(fn () => CobrancaPixList::onConfirmEstornar(['cobranca_id' => $id]))));
        });
    });
});

test('pix: jogo instantâneo só sorteia depois de pago', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidade) {
        px_com_pix(function (PDO $pdo, int $sorteio, object $ip) use ($modalidade) {
            $chave = bi_chave();
            $param = bji_param([bji_item($modalidade)], $chave);
            $param['data']['meio_pagamento'] = 'PIX';
            $sorteios = fn () => (int) $pdo->query('SELECT COUNT(*) FROM mov_sorteio')->fetchColumn();
            $antes = $sorteios();
            assertSameValue(true, BilheteRestService::registrar($param)['aguardando_pagamento']);
            assertSameValue($antes, $sorteios(), 'nada sorteado antes de pagar');
            assertSameValue(200, px_avisar($pdo, $chave));
            $bilhete = px_status($chave)['bilhete'];
            assertSameValue(5, count($bilhete['sorteios'][0]['numeros_sorteados']));
            bji_apagar($pdo, $bilhete['jb_id']);
        });
    });
});

test('pix: chamada HTTP manda a chave no cabeçalho só quando existe e recusa resposta de erro', function () {
    $porta = random_int(20000, 32000); // abaixo das portas de saída: conexão recém-fechada ao banco prenderia a porta
    $dir = sys_get_temp_dir() . '/pix-http-' . $porta;
    mkdir($dir);
    file_put_contents("{$dir}/r.php", <<<'PHP'
        <?php
        $corpo = json_decode(file_get_contents('php://input'), true);
        if ($corpo['order_nsu'] === 'erro') { http_response_code(500); echo '{}'; return; }
        if ($corpo['order_nsu'] === 'html') { echo '<html>'; return; }
        file_put_contents(__DIR__ . '/pedido.json', json_encode([$_SERVER['REQUEST_URI'], $_SERVER['HTTP_X_API_KEY'] ?? null, $corpo]));
        echo json_encode(['url' => 'https://checkout.infinitepay.io/x']);
        PHP);
    $servidor = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$porta}", "{$dir}/r.php"], [2 => ['file', '/dev/null', 'w']], $canos);
    $base = InfinitePay::$base;
    putenv('INFINITEPAY_API_KEY=inchk_teste');
    try {
        for ($i = 0; $i < 50 && !($s = @fsockopen('127.0.0.1', $porta)); $i++) usleep(100000);
        if ($s) fclose($s);
        InfinitePay::$base = "http://127.0.0.1:{$porta}";
        $prazo = date('Y-m-d H:i:s', time() + 300);
        assertSameValue('https://checkout.infinitepay.io/x', InfinitePay::criarLink('ok', Dinheiro::deCentavos(150), $prazo));
        [$uri, $chave, $corpo] = json_decode(file_get_contents("{$dir}/pedido.json"), true);
        assertSameValue(['/links', 'inchk_teste', 150], [$uri, $chave, $corpo['items'][0]['price']]);
        assertTrue(isset($corpo['options']['valid_until']));

        putenv('INFINITEPAY_API_KEY');
        assertSameValue('https://checkout.infinitepay.io/x', InfinitePay::criarLink('ok', Dinheiro::deCentavos(150), $prazo));
        [, $chave, $corpo] = json_decode(file_get_contents("{$dir}/pedido.json"), true);
        assertSameValue([null, false], [$chave, isset($corpo['options'])], 'só com o handle não há cabeçalho nem opções');
        foreach (['erro', 'html'] as $nsu) {
            try {
                InfinitePay::criarLink($nsu, Dinheiro::deCentavos(150), $prazo);
                $msg = '';
            } catch (RuntimeException $e) {
                $msg = $e->getMessage();
            }
            assertTrue(str_starts_with($msg, 'InfinitePay /links: HTTP'), "{$nsu}: {$msg}");
        }
    } finally {
        InfinitePay::$base = $base;
        putenv('INFINITEPAY_API_KEY');
        proc_terminate($servidor);
        proc_close($servidor);
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }
});

test('pix: segundo pagamento do mesmo link vira outra linha a estornar, uma vez só, sem mexer no bilhete', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave);
        assertSameValue(200, px_avisar($pdo, $chave));
        $c = px_cobranca($pdo, $chave);
        $aviso = ['order_nsu' => $c['order_nsu'], 'transaction_nsu' => 'tx-2-' . $chave, 'invoice_slug' => 'abc'];
        $repetidas = function () use ($pdo, $c) {
            $stmt = $pdo->prepare("SELECT * FROM mov_pix_cobranca WHERE motivo LIKE ?");
            $stmt->execute(["Pago de novo (cobrança {$c['cobranca_id']})%"]);
            return $stmt->fetchAll();
        };
        try {
            $ip->check = fn () => ['success' => true, 'paid' => false];
            assertSameValue(400, CobrancaPix::receberAviso($aviso), 'aviso forjado');
            assertSameValue(0, count($repetidas()));

            $ip->check = fn () => ['success' => true, 'paid' => true, 'paid_amount' => 120, 'capture_method' => 'credit_card'];
            assertSameValue([200, 200], [CobrancaPix::receberAviso($aviso), CobrancaPix::receberAviso($aviso)]);
            $r = $repetidas();
            assertSameValue(1, count($r), 'aviso repetido não duplica');
            assertSameValue(['ESTORNAR', '1.20', 'credit_card', $aviso['transaction_nsu'], null],
                [$r[0]['status'], $r[0]['valor_pago'], $r[0]['capture_method'], $r[0]['transaction_nsu'], $r[0]['jb_id']]);
            assertSameValue($c, px_cobranca($pdo, $chave), 'a cobrança paga não muda');
            assertSameValue(1, bi_qtde_com_chave($pdo, $chave));
        } finally {
            $pdo->exec("DELETE FROM mov_pix_cobranca WHERE chave_idempotencia LIKE 'repetido-%'");
        }
    });
});

test('pix: o link leva nome e telefone do vendedor e e-mail da banca; o que falta ou é inválido não vai', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        $v = fx_vendedor($pdo);
        [$nome, $antes] = $pdo->query("SELECT nome, telefone FROM cad_vendedor WHERE vendedor_id = {$v['vendedor_id']}")->fetch(PDO::FETCH_NUM);
        $emails = $pdo->query('SELECT parametros_id, email FROM cfg_parametros')->fetchAll();
        $telefone = $pdo->prepare('UPDATE cad_vendedor SET telefone = ? WHERE vendedor_id = ?');
        $email = $pdo->prepare('UPDATE cfg_parametros SET email = ?');
        $enviado = function () use ($pdo, $sorteio, $ip) {
            px_vender($pdo, $sorteio, bi_chave());
            return end($ip->chamadas)[1]['customer'];
        };
        try {
            $telefone->execute(['84999990000', $v['vendedor_id']]);
            if (!$emails) $pdo->exec("INSERT INTO cfg_parametros (nome_banca) VALUES ('teste-pix')");
            $email->execute(['banca@exemplo.com']);
            assertSameValue(['name' => $nome, 'email' => 'banca@exemplo.com', 'phone_number' => '+5584999990000'], $enviado());
            $telefone->execute([null, $v['vendedor_id']]);
            $email->execute(['sem arroba']);
            assertSameValue(['name' => $nome], $enviado());
        } finally {
            $telefone->execute([$antes, $v['vendedor_id']]);
            $pdo->exec("DELETE FROM cfg_parametros WHERE nome_banca = 'teste-pix'");
            foreach ($emails as $e) $pdo->prepare('UPDATE cfg_parametros SET email = ? WHERE parametros_id = ?')->execute([$e['email'], $e['parametros_id']]);
        }
    });
});

test('pix: cliente que não cabe no bilhete é recusado antes de cobrar', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        foreach (['nome_cliente' => str_repeat('a', 61), 'fone_cliente' => str_repeat('9', 31)] as $campo => $valor) {
            assertThrows(fn () => BilheteRestService::registrar(['_auth' => fd_auth(), 'data' => [
                'terminal_id' => 1, 'chave_idempotencia' => bi_chave(), 'meio_pagamento' => 'PIX', 'jogos' => [[]], $campo => $valor,
            ]]), $campo);
        }
        assertSameValue(0, $ip->quantas('/links'));
    });
});

test('pix: status com outro vendedor esperado responde 409; bilhete cancelado depois de pago vem marcado', function () {
    px_com_pix(function (PDO $pdo, int $sorteio) {
        $chave = bi_chave();
        px_vender($pdo, $sorteio, $chave);
        try {
            $msg = '';
            PagamentoRestService::status(['_auth' => fd_auth(), 'chave_idempotencia' => $chave, 'vendedor_esperado' => 999999]);
        } catch (BusinessException $e) {
            $msg = $e->getCode() . $e->getMessage();
        }
        http_response_code(200);
        assertContainsText('409Seu usuário está ligado a outro vendedor', $msg);

        assertSameValue(200, px_avisar($pdo, $chave));
        $pdo->prepare("UPDATE mov_jb SET cancelado = 'S' WHERE chave_idempotencia = ?")->execute([$chave]);
        assertSameValue('S', px_vender($pdo, $sorteio, $chave)['cancelado'], 'o app não mostra pule de bilhete cancelado');
    });
});

test('pix: palpites que não cabem no bilhete são recusados antes de cobrar; se falharem depois de pagos, estorno', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        $palpites = array_map(fn ($n) => sprintf('%04d', $n), range(1, 401));
        $vender = fn (string $chave, array $palpites) => BilheteRestService::registrar(['_auth' => fd_auth(), 'data' => [
            'terminal_id' => bm_terminal($pdo, fx_vendedor($pdo)), 'chave_idempotencia' => $chave, 'meio_pagamento' => 'PIX',
            'jogos' => [['sorteio_id' => $sorteio, 'modalidade_id' => fd_modalidade_mb($pdo), 'palpites' => $palpites,
                'colocacao_inicial' => 1, 'colocacao_final' => 1, 'valor_palpite' => 1.00]],
        ]]);
        assertThrows(fn () => $vender(bi_chave(), $palpites), 'Palpites demais');
        assertSameValue(0, $ip->quantas('/links'));

        $chave = bi_chave();
        $vender($chave, ['1234']);
        $pdo->prepare("UPDATE mov_pix_cobranca SET pedido = jsonb_set(pedido, '{nome_cliente}', to_jsonb(repeat('a', 61))) WHERE chave_idempotencia = ?")
            ->execute([$chave]);
        assertSameValue(200, px_avisar($pdo, $chave));
        $s = px_status($chave);
        assertSameValue(['estorno', 'Dados da aposta não puderam ser gravados'], [$s['situacao'], $s['motivo']]);
        assertSameValue(0, bi_qtde_com_chave($pdo, $chave));
    });
});

test('pix: pago sem o valor pago na resposta não emite', function () {
    px_com_pix(function (PDO $pdo, int $sorteio, object $ip) {
        foreach ([[], ['paid_amount' => '1000abc']] as $pago) {
            $chave = bi_chave();
            px_vender($pdo, $sorteio, $chave);
            $ip->check = fn () => ['success' => true, 'paid' => true, 'amount' => 100, 'capture_method' => 'pix'] + $pago;
            assertSameValue(200, px_avisar($pdo, $chave));
            assertSameValue('estorno', px_status($chave)['situacao']);
        }
    });
});
