<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * Pagamento de bilhete premiado pelo app. Só o vendedor que vendeu consulta e paga. Regra em
 * app/service/jb/PagamentoPremio.php (a mesma do painel, PremiacaoList).
 */
class PremioRestService
{
    /** Body: `{ bilhete_id }`. Itens premiados, total a pagar, `versao_pagamento` e, se não pode pagar, o motivo. */
    public static function situacao($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');
            $jb_id = (int) ($param['bilhete_id'] ?? 0);
            if (!$jb_id) throw new BusinessException('bilhete_id é obrigatório');

            TTransaction::open('permission');
            $vendedor = self::getVendedor($usuario_id);
            $situacao = PagamentoPremio::situacao(
                TTransaction::get(), $jb_id, (int) $vendedor->vendedor_id, self::agora()->format('Y-m-d'),
                self::podePagar($vendedor)
            );
            TTransaction::close();
            return $situacao;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Body: `{ bilhete_id, chave_idempotencia, versao_pagamento }`. Paga todos os itens premiados,
     * não pagos e no prazo, se `versao_pagamento` (da `situacao`) ainda for a atual. Reenvio com a
     * mesma chave devolve o mesmo comprovante com `reenvio: true`.
     */
    public static function pagar($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');
            $jb_id = (int) ($param['bilhete_id'] ?? 0);
            if (!$jb_id) throw new BusinessException('bilhete_id é obrigatório');
            $chave = PagamentoPremio::validarChave($param['chave_idempotencia'] ?? null);

            TTransaction::open('permission');
            // Exception (500), não BusinessException: no reenvio o prêmio pode já estar pago, e um 422
            // faria o app trocar a chave e perder o comprovante.
            $vendedor = self::getVendedor($usuario_id, Exception::class);
            $comprovante = PagamentoPremio::pagar(
                TTransaction::get(), $jb_id, (int) $vendedor->vendedor_id, (int) $usuario_id, $chave,
                self::agora()->format('Y-m-d H:i:s'), true,
                $param['versao_pagamento'] ?? null
            );
            TTransaction::close();
            return $comprovante;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /** `pode_pagar` NULL = 'N', como no login. `pode_pagar_outro` não se aplica: só paga os próprios. */
    private static function podePagar($vendedor): bool
    {
        return ($vendedor->pode_pagar ?? 'N') === 'S';
    }

    private static function agora(): DateTime
    {
        return new DateTime('now', new DateTimeZone('America/Sao_Paulo'));
    }

    private static function getVendedor($usuario_id, string $erro = BusinessException::class)
    {
        $repo = new TRepository('Vendedor');
        $criteria = new TCriteria;
        $criteria->add(new TFilter('usuario_id', '=', $usuario_id));
        $criteria->add(new TFilter('ativo', '=', 'S'));
        $lista = $repo->load($criteria);

        if (empty($lista)) throw new $erro('Vendedor não encontrado');
        return $lista[0];
    }
}
