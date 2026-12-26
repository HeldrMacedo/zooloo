<?php

use Adianti\Database\TTransaction;

/** Meios de pagamento da venda e acompanhamento do Pix. A cobrança nasce em `BilheteRestService::registrar`. */
class PagamentoRestService
{
    /** Meios liberados para o vendedor autenticado: `{ meios: [{ codigo, descricao, valor_minimo }] }`. */
    public static function meios($param)
    {
        [$meios] = self::comVendedor($param, fn (PDO $conn, $vendedor) => [MeioPagamento::disponiveis($conn, $vendedor)]);
        return ['meios' => array_map(fn (string $meio) => [
            'codigo'       => $meio,
            'descricao'    => MeioPagamento::NOMES[$meio],
            'valor_minimo' => $meio === MeioPagamento::PIX ? Dinheiro::de(CobrancaPix::VALOR_MINIMO)->paraFloat() : null,
        ], $meios)];
    }

    /**
     * Situação da cobrança (`CobrancaPix::resposta`) e, quando paga, o `bilhete` no formato de `detalhe`.
     * Body: `{ chave_idempotencia, vendedor_esperado? }`.
     */
    public static function status($param)
    {
        $chave = $param['chave_idempotencia'] ?? null;
        if (!is_string($chave) || $chave === '') throw new BusinessException('chave_idempotencia é obrigatória');

        $esperado = BilheteRestService::lerVendedorEsperado($param['vendedor_esperado'] ?? null);
        $buscar = fn () => self::comVendedor($param, fn (PDO $conn, $vendedor) => CobrancaPix::porChave($conn, (int) $vendedor->vendedor_id, $chave), $esperado);
        $cobranca = $buscar();
        if (!$cobranca) throw new BusinessException('Cobrança Pix não encontrada.');

        if ($cobranca['status'] === 'CONFIRMANDO')
        {
            try
            {
                CobrancaPix::emitir((int) $cobranca['cobranca_id']);
            }
            catch (Throwable $e)
            {
                error_log('[pix] status: ' . $e->getMessage()); // segue "confirmando"; a próxima consulta tenta de novo
            }
            $cobranca = $buscar();
        }
        return CobrancaPix::resposta($cobranca)
            + ['bilhete' => $cobranca['status'] === 'PAGA' ? BilheteRestService::porChave($param) : null];
    }

    private static function comVendedor($param, callable $fn, ?int $esperado = null)
    {
        $usuario_id = $param['_auth']['id'] ?? null;
        if (!$usuario_id) throw new BusinessException('Usuário não autenticado');
        TTransaction::open('permission');
        try
        {
            $r = $fn(TTransaction::get(), BilheteRestService::vendedorConferido($usuario_id, $esperado));
            TTransaction::close();
            return $r;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }
}
