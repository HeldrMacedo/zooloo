<?php

declare(strict_types=1);

namespace Adianti\Database {
    if (!class_exists(__NAMESPACE__ . '\\TTransaction', false)) {
    class TTransaction
    {
        public static function open($database): void
        {
        }

        public static function close(): void
        {
        }

        public static function rollback(): void
        {
        }

        public static function get()
        {
            return null;
        }
    }
    }
}

namespace {
require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/lib/util/Dinheiro.php';
require_once __DIR__ . '/../app/service/jb/CaixaResumo.php';
require_once __DIR__ . '/../app/service/jb/FechamentoDia.php';
require_once __DIR__ . '/../app/service/jb/MeioPagamento.php';
require_once __DIR__ . '/../app/service/jb/PagamentoPremio.php';
require_once __DIR__ . '/../app/service/jb/ResultadoSorteio.php';
require_once __DIR__ . '/../app/service/rest/BilheteRestService.php';
require_once __DIR__ . '/../app/service/rest/CaixaRestService.php';
require_once __DIR__ . '/../app/service/rest/FechamentoDiaRestService.php';
require_once __DIR__ . '/../app/service/rest/ModalidadeRestService.php';
require_once __DIR__ . '/../app/service/rest/PremioRestService.php';
require_once __DIR__ . '/../app/service/rest/ResultadoRestService.php';
require_once __DIR__ . '/../app/service/rest/SorteioRestService.php';
require_once __DIR__ . '/../app/service/rest/TerminalRestService.php';
require_once __DIR__ . '/../app/service/rest/VendedorRestService.php';

test('bilhete.registrar exige autenticação', function () {
    assertThrows(fn () => BilheteRestService::registrar([]), 'Usuário não autenticado');
});

test('bilhete.registrar exige terminal_id', function () {
    assertThrows(
        fn () => BilheteRestService::registrar(['_auth' => ['id' => 1], 'data' => []]),
        'terminal_id é obrigatório'
    );
});

test('bilhete.registrar recusa chave_idempotencia fora do formato', function () {
    $data = ['terminal_id' => 1, 'jogos' => [['sorteio_id' => 1]]];
    foreach (['curta', str_repeat('a', 65), 'com espaço 123', "a'; DROP TABLE x;--"] as $chave) {
        assertThrows(
            fn () => BilheteRestService::registrar(['_auth' => ['id' => 1], 'data' => $data + ['chave_idempotencia' => $chave]]),
            'chave_idempotencia inválida'
        );
    }
});

test('bilhete.repetir exige autenticação e bilhete', function () {
    assertThrows(fn () => BilheteRestService::repetir([]), 'Usuário não autenticado');
    assertThrows(fn () => BilheteRestService::repetir(['_auth' => ['id' => 1]]), 'bilhete_id é obrigatório');
});

test('bilhete.validar exige autenticação, terminal e jogos', function () {
    assertThrows(fn () => BilheteRestService::validar([]), 'Usuário não autenticado');
    assertThrows(fn () => BilheteRestService::validar(['_auth' => ['id' => 1], 'data' => []]), 'terminal_id é obrigatório');
    assertThrows(
        fn () => BilheteRestService::validar(['_auth' => ['id' => 1], 'data' => ['terminal_id' => 1]]),
        'Nenhum jogo informado'
    );
});

test('bilhete.porChave exige autenticação e chave', function () {
    assertThrows(fn () => BilheteRestService::porChave([]), 'Usuário não autenticado');
    assertThrows(fn () => BilheteRestService::porChave(['_auth' => ['id' => 1]]), 'chave_idempotencia é obrigatória');
    assertThrows(
        fn () => BilheteRestService::porChave(['_auth' => ['id' => 1], 'chave_idempotencia' => 'x y']),
        'chave_idempotencia inválida'
    );
});

test('bilhete.porAutorizacao exige autenticação e código válido', function () {
    assertThrows(fn () => BilheteRestService::porAutorizacao([]), 'Usuário não autenticado');
    assertThrows(fn () => BilheteRestService::porAutorizacao(['_auth' => ['id' => 1]]), 'Informe o código do bilhete');
    foreach (['abc', str_repeat('A', 61), 'ABC 123', "1'; DROP TABLE x;--"] as $codigo) {
        assertThrows(
            fn () => BilheteRestService::porAutorizacao(['_auth' => ['id' => 1], 'autorizacao' => $codigo]),
            'Código do bilhete inválido'
        );
    }
});

test('bilhete.cancelar exige bilhete_id', function () {
    assertThrows(
        fn () => BilheteRestService::cancelar(['_auth' => ['id' => 1]]),
        'bilhete_id é obrigatório'
    );
});

test('bilhete.detalhe exige bilhete_id', function () {
    assertThrows(
        fn () => BilheteRestService::detalhe(['_auth' => ['id' => 1]]),
        'bilhete_id é obrigatório'
    );
});

test('caixa.resumo exige autenticação', function () {
    assertThrows(fn () => CaixaRestService::resumo([]), 'Usuário não autenticado');
});

test('caixa.resumo recusa data_inicio inválida', function () {
    assertThrows(
        fn () => CaixaRestService::resumo(['_auth' => ['id' => 1], 'data_inicio' => '26/11/2026']),
        'data_inicio inválida'
    );
});

test('caixa.resumo recusa data_fim inválida', function () {
    assertThrows(
        fn () => CaixaRestService::resumo(['_auth' => ['id' => 1], 'data_fim' => '2026-02-30']),
        'data_fim inválida'
    );
});

test('caixa.resumo recusa período invertido', function () {
    assertThrows(
        fn () => CaixaRestService::resumo(['_auth' => ['id' => 1], 'data_inicio' => '2026-11-10', 'data_fim' => '2026-11-01']),
        'data_inicio não pode ser posterior a data_fim'
    );
});

test('caixa.resumo recusa período maior que 93 dias', function () {
    assertThrows(
        fn () => CaixaRestService::resumo(['_auth' => ['id' => 1], 'data_inicio' => '2026-01-01', 'data_fim' => '2026-11-01']),
        'Período máximo de 93 dias'
    );
});

test('caixa.periodo: sem parâmetros usa hoje; `data` legado vale para os dois extremos', function () {
    assertSameValue([date('Y-m-d'), date('Y-m-d')], CaixaResumo::periodo([]));
    assertSameValue(['2026-11-20', '2026-11-20'], CaixaResumo::periodo(['data' => '2026-11-20']));
    assertSameValue(['2026-11-01', '2026-11-20'], CaixaResumo::periodo(['data_inicio' => '2026-11-01', 'data_fim' => '2026-11-20']));
    assertSameValue(['2026-11-05', '2026-11-05'], CaixaResumo::periodo(['data_inicio' => '2026-11-05']));
});

test('caixa.periodo: `dias` conta os últimos N dias terminando hoje no servidor', function () {
    $hoje = date('Y-m-d');
    assertSameValue([$hoje, $hoje], CaixaResumo::periodo(['dias' => 1]));
    assertSameValue([date('Y-m-d', strtotime('-6 day')), $hoje], CaixaResumo::periodo(['dias' => '7']));
    assertSameValue([date('Y-m-d', strtotime('-92 day')), $hoje], CaixaResumo::periodo(['dias' => 93]));
    // data_inicio explícita tem prioridade sobre dias
    assertSameValue(['2026-11-05', '2026-11-05'], CaixaResumo::periodo(['data_inicio' => '2026-11-05', 'dias' => 7]));
});

test('caixa.periodo: `dias` fora de 1..93 é recusado como regra de negócio', function () {
    foreach ([0, 94, 'x', -3] as $dias) {
        $e = null;
        try {
            CaixaResumo::periodo(['dias' => $dias]);
        } catch (Throwable $t) {
            $e = $t;
        }
        assertTrue($e instanceof BusinessException, 'dias=' . var_export($dias, true) . ' deveria falhar');
        assertTrue(strpos($e->getMessage(), 'dias deve estar entre 1 e 93') !== false, $e->getMessage());
    }
});

test('caixa.periodo: erros de período são BusinessException (mensagem chega ao app)', function () {
    $e = null;
    try {
        CaixaResumo::periodo(['data_inicio' => '2026-11-10', 'data_fim' => '2026-11-01']);
    } catch (Throwable $t) {
        $e = $t;
    }
    assertTrue($e instanceof BusinessException, 'período invertido deveria ser BusinessException');
});

test('fechamentoDia.fechar recusa `data` diferente de hoje (tela aberta desde ontem)', function () {
    assertThrows(
        fn () => FechamentoDiaRestService::fechar(['_auth' => ['id' => 1], 'data' => '2000-01-01']),
        'O dia mudou'
    );
});

test('fechamentoDia.situacao exige autenticação', function () {
    assertThrows(fn () => FechamentoDiaRestService::situacao([]), 'Usuário não autenticado');
});

test('fechamentoDia.fechar exige autenticação', function () {
    assertThrows(fn () => FechamentoDiaRestService::fechar([]), 'Usuário não autenticado');
});

test('modalidade.disponiveis exige sorteio_id', function () {
    assertThrows(
        fn () => ModalidadeRestService::disponiveis(['_auth' => ['id' => 1]]),
        'sorteio_id é obrigatório'
    );
});

test('resultado.recentes exige autenticação', function () {
    assertThrows(fn () => ResultadoRestService::recentes([]), 'Usuário não autenticado');
});

test('resultado.recentes valida data, filtro_banca e extracao_id', function () {
    $auth = ['_auth' => ['id' => 1]];
    assertThrows(fn () => ResultadoRestService::recentes($auth + ['data' => '2026/12/01']), 'data inválida. Use AAAA-MM-DD');
    assertThrows(fn () => ResultadoRestService::recentes($auth + ['data' => '2999-01-01']), 'Data não pode ser posterior a hoje');
    assertThrows(fn () => ResultadoRestService::recentes($auth + ['filtro_banca' => 5]), 'filtro_banca inválido');
    assertThrows(fn () => ResultadoRestService::recentes($auth + ['filtro_banca' => 'x']), 'filtro_banca inválido');
    assertThrows(fn () => ResultadoRestService::recentes($auth + ['extracao_id' => -1]), 'extracao_id inválido');
});

test('premio.situacao e premio.pagar exigem autenticação', function () {
    assertThrows(fn () => PremioRestService::situacao([]), 'Usuário não autenticado');
    assertThrows(fn () => PremioRestService::pagar([]), 'Usuário não autenticado');
});

test('premio.situacao e premio.pagar validam bilhete_id e chave antes do banco', function () {
    $auth = ['_auth' => ['id' => 1]];
    assertThrows(fn () => PremioRestService::situacao($auth), 'bilhete_id é obrigatório');
    assertThrows(fn () => PremioRestService::pagar($auth + ['chave_idempotencia' => 'p-12345678']), 'bilhete_id é obrigatório');
    assertThrows(fn () => PremioRestService::pagar($auth + ['bilhete_id' => 10]), 'chave_idempotencia é obrigatória');
    assertThrows(fn () => PremioRestService::pagar($auth + ['bilhete_id' => 10, 'chave_idempotencia' => 'x y']), 'chave_idempotencia inválida');
});

test('sorteio.abertos exige autenticação', function () {
    assertThrows(fn () => SorteioRestService::abertos([]), 'Usuário não autenticado');
});

test('sorteio.datas exige autenticação', function () {
    assertThrows(fn () => SorteioRestService::datas([]), 'Usuário não autenticado');
});

test('terminal.registrar exige serial', function () {
    assertThrows(
        fn () => TerminalRestService::registrar(['_auth' => ['id' => 1], 'data' => []]),
        'Serial do dispositivo é obrigatório'
    );
});

test('vendedor.me exige autenticação', function () {
    assertThrows(fn () => VendedorRestService::me([]), 'Usuário não autenticado');
});

test('BilheteRestService: limite de venda compara em centavos, sem erro de float', function () {
    $m = new ReflectionMethod('BilheteRestService', 'validarLimiteVenda');
    $m->setAccessible(true);
    $vendedor = (object) ['limite_venda' => '0.30'];

    // 0.1 + 0.2 em float é 0.30000000000000004: não pode exceder o limite de 0.30
    $m->invoke(null, $vendedor, Dinheiro::de('0.10')->somar(Dinheiro::de('0.20')));

    assertThrows(
        fn () => $m->invoke(null, $vendedor, Dinheiro::de('0.31')),
        'Total do bilhete R$ 0,31 excede o limite de venda do vendedor'
    );

    // limite 0 = sem limite
    $m->invoke(null, (object) ['limite_venda' => '0.00'], Dinheiro::de('9999.99'));
});
}
