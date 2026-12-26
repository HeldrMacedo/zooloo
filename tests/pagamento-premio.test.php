<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/lib/util/Dinheiro.php';
require_once __DIR__ . '/../app/service/jb/PagamentoPremio.php';

function pp_item(array $over = []): array
{
    return array_merge(
        ['pago' => 'N', 'pago_em' => null, 'prazo_ate' => '2027-03-04', 'expirado' => false],
        $over
    );
}

test('PagamentoPremio: validarChave aceita UUID e recusa vazio ou formato inválido', function () {
    assertSameValue('p-abc12345', PagamentoPremio::validarChave(' p-abc12345 '));
    assertThrows(fn () => PagamentoPremio::validarChave(null), 'chave_idempotencia é obrigatória');
    assertThrows(fn () => PagamentoPremio::validarChave(''), 'chave_idempotencia é obrigatória');
    assertThrows(fn () => PagamentoPremio::validarChave('curta'), 'chave_idempotencia inválida');
    assertThrows(fn () => PagamentoPremio::validarChave('tem espaço no meio'), 'chave_idempotencia inválida');
    assertThrows(fn () => PagamentoPremio::validarChave(str_repeat('a', 65)), 'chave_idempotencia inválida');
});

test('PagamentoPremio: prazoAte soma os dias à data do sorteio', function () {
    assertSameValue('2026-12-10', PagamentoPremio::prazoAte('2026-12-04', 6));
    assertSameValue('2026-12-05', PagamentoPremio::prazoAte('2026-12-04', 1));
});

test('PagamentoPremio: motivo null quando há item a pagar, mesmo com outros pagos ou vencidos', function () {
    assertSameValue(null, PagamentoPremio::motivo('N', [pp_item()]));
    assertSameValue(null, PagamentoPremio::motivo('N', [
        pp_item(['pago' => 'S', 'pago_em' => '2026-12-04 10:00:00']),
        pp_item(['expirado' => true]),
        pp_item(),
    ]));
});

test('PagamentoPremio: motivo na ordem cancelado, não premiado, vencido, já pago', function () {
    assertSameValue('Bilhete cancelado', PagamentoPremio::motivo('S', [pp_item()]));
    assertSameValue('Bilhete não premiado', PagamentoPremio::motivo('N', []));
    assertSameValue(
        'Prazo de pagamento expirado em 04/03/2027',
        PagamentoPremio::motivo('N', [pp_item(['expirado' => true])])
    );
    assertSameValue(
        'Prêmio já pago em 04/12/2026 10:05',
        PagamentoPremio::motivo('N', [
            pp_item(['pago' => 'S', 'pago_em' => '2026-12-03 09:00:00']),
            pp_item(['pago' => 'S', 'pago_em' => '2026-12-04 10:05:33']),
        ])
    );
});

test('PagamentoPremio: pago pelo painel antes da migration (sem pago_em) diz só "já pago"', function () {
    assertSameValue('Prêmio já pago', PagamentoPremio::motivo('N', [pp_item(['pago' => 'S'])]));
});

test('PagamentoPremio: sem permissão de pagar vem antes de qualquer outro motivo', function () {
    assertSameValue('Vendedor sem permissão para pagar prêmios', PagamentoPremio::motivo('N', [pp_item()], false));
    assertSameValue('Vendedor sem permissão para pagar prêmios', PagamentoPremio::motivo('S', [], false));
    assertSameValue(null, PagamentoPremio::motivo('N', [pp_item()], true));
});

test('pagamento de prêmio: item de sorteio aberto não é pagável e dá motivo próprio', function () {
    $aguarda = pp_item(['aguarda_encerramento' => true]);
    assertSameValue(PagamentoPremio::AGUARDA_ENCERRAMENTO, PagamentoPremio::motivo('N', [$aguarda]));
    assertSameValue(PagamentoPremio::AGUARDA_ENCERRAMENTO, PagamentoPremio::motivo('N', [$aguarda, pp_item(['pago' => 'S']), pp_item(['expirado' => true])]));
    assertSameValue(null, PagamentoPremio::motivo('N', [$aguarda, pp_item()]));
});
