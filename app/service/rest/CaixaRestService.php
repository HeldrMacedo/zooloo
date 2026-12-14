<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

class CaixaRestService
{
    /**
     * Retorna o resumo financeiro do vendedor autenticado para o período informado
     * (`data_inicio`/`data_fim`, `data` ou `dias`; padrão: hoje). Regras do período e fórmulas
     * dos totais em `CaixaResumo`. `total_comissao` é `null` quando o vendedor tem
     * `exibe_comissao <> 'S'`.
     */
    public static function resumo($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;

            if (!$usuario_id) throw new Exception('Usuário não autenticado');

            [$data_inicio, $data_fim] = CaixaResumo::periodo($param);

            TTransaction::open('permission');
            $vendedor = self::getVendedor($usuario_id);
            $resumo   = CaixaResumo::calcular(TTransaction::get(), $vendedor, $data_inicio, $data_fim);
            TTransaction::close();

            // Quem não vê a comissão não a recebe (o fechamento do dia grava de qualquer forma).
            if ($vendedor->exibe_comissao !== 'S') $resumo['total_comissao'] = null;

            return $resumo;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    private static function getVendedor($usuario_id)
    {
        $repo = new TRepository('Vendedor');
        $criteria = new TCriteria;
        $criteria->add(new TFilter('usuario_id', '=', $usuario_id));
        $criteria->add(new TFilter('ativo', '=', 'S'));
        $lista = $repo->load($criteria);

        if (empty($lista)) throw new Exception('Vendedor não encontrado');
        return $lista[0];
    }
}
