<?php

declare(strict_types=1);

/**
 * B24: com debug desligado, recusa de negócio chega ao app (422 com a mensagem) e falha técnica não (500
 * "Erro interno"). Passa pelo rest.php real, no servidor de seg_com_servidor().
 */

const ER_SEM_VENDEDOR = 987654321;
const ER_SERIAL = 'SERIAL-QUE-NAO-EXISTE';

/** [classe, método, corpo] de cada endpoint migrado, com parâmetros que chegam até o banco. */
function er_endpoints(): array
{
    return [
        ['CaixaRestService', 'resumo', []],
        ['FechamentoDiaRestService', 'situacao', []],
        ['FechamentoDiaRestService', 'fechar', []],
        ['ModalidadeRestService', 'disponiveis', ['sorteio_id' => 999999999]],
        ['PremioRestService', 'situacao', ['bilhete_id' => 1]],
        ['ResultadoRestService', 'recentes', []],
        ['SorteioRestService', 'abertos', []],
        ['SorteioRestService', 'datas', []],
        ['TerminalRestService', 'registrar', ['data' => ['serial' => ER_SERIAL]]],
    ];
}

function er_resposta(callable $pedir, array $endpoint, string $autorizacao): array
{
    [$classe, $metodo, $corpo] = $endpoint;
    $r = $pedir('rest.php', ['class' => $classe, 'method' => $metodo] + $corpo, ["Authorization: {$autorizacao}"]);
    return [$r['http'], json_decode($r['corpo'], true)];
}

function er_bearer(int $usuarioId): string
{
    return 'Bearer ' . seg_access((string) getenv('APP_SEED'), $usuarioId);
}

test('B24: recusa de negócio responde 422 com a mensagem em cada serviço migrado', function () {
    $vendedor = fx_vendedor(fx_pdo())['usuario_id'];
    seg_com_servidor([], function ($pedir) use ($vendedor) {
        foreach (er_endpoints() as $e) {
            [$http, $r] = er_resposta($pedir, $e, er_bearer(ER_SEM_VENDEDOR));
            assertSameValue(422, $http, "{$e[0]}::{$e[1]} sem vendedor");
            assertContainsText('Vendedor não encontrado', $r['data']);

            // rest_key autentica o sistema, não um usuário.
            [$http, $r] = er_resposta($pedir, $e, 'Basic ' . getenv('REST_KEY'));
            assertSameValue([422, 'Usuário não autenticado'], [$http, $r['data']], "{$e[0]}::{$e[1]} sem usuário");
        }
        [$http, $r] = er_resposta($pedir, ['ColetaRestService', 'saldos', []], 'Basic ' . getenv('REST_KEY'));
        assertSameValue([422, 'Usuário não autenticado'], [$http, $r['data']], 'coleta sem usuário');

        $recusas = [
            [['ModalidadeRestService', 'disponiveis', []], 'sorteio_id é obrigatório'],
            [['ModalidadeRestService', 'disponiveis', ['sorteio_id' => 999999999]], 'Sorteio não encontrado ou não está aberto'],
            [['SorteioRestService', 'abertos', ['data' => ['data_sorteio' => fx_hoje(-1)]]], 'Data do sorteio não pode ser anterior a hoje'],
            [['SorteioRestService', 'abertos', ['data' => ['data_sorteio' => '2026-02-30']]], 'data_sorteio inválida'],
            [['SorteioRestService', 'datas', ['filtro_banca' => 9]], 'filtro_banca inválido'],
            [['TerminalRestService', 'registrar', []], 'Serial do dispositivo é obrigatório'],
            [['TerminalRestService', 'registrar', ['data' => ['serial' => ER_SERIAL]]], 'Terminal não cadastrado. Informe o serial ao administrador.'],
        ];
        foreach ($recusas as [$e, $mensagem]) {
            assertSameValue([422, ['status' => 'error', 'data' => $mensagem]], er_resposta($pedir, $e, er_bearer($vendedor)));
        }
    });
});

test('B24: falha de banco responde 500 "Erro interno" em cada serviço migrado', function () {
    seg_com_servidor(['DATABASE_HOST' => 'host-que-nao-existe.invalid'], function ($pedir) {
        foreach (array_merge(er_endpoints(), [['ColetaRestService', 'saldos', []]]) as $e) {
            assertSameValue([500, ['status' => 'error', 'data' => 'Erro interno']], er_resposta($pedir, $e, er_bearer(1)), "{$e[0]}::{$e[1]}");
        }
    });
});

test('B24: PremioRestService::pagar sem vendedor ativo segue 500 (o app mantém a chave do pagamento)', function () {
    seg_com_servidor([], function ($pedir) {
        $e = ['PremioRestService', 'pagar', ['bilhete_id' => 1, 'chave_idempotencia' => 'teste-b24-pagar', 'versao_pagamento' => 'x']];
        assertSameValue([500, ['status' => 'error', 'data' => 'Erro interno']], er_resposta($pedir, $e, er_bearer(ER_SEM_VENDEDOR)));
    });
});
