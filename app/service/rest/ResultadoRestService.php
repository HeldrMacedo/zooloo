<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

class ResultadoRestService
{
    /**
     * Resultados dos sorteios encerrados de um dia, nas extrações da área do vendedor.
     * Parâmetros opcionais: `data` (AAAA-MM-DD, padrão hoje em America/Sao_Paulo, até
     * ResultadoSorteio::DIAS_CONSULTA dias atrás), `filtro_banca` (1 = JB, padrão; 2 = Quininha,
     * 3 = Seninha, 4 = Lotinha) e `extracao_id`.
     * Devolve `{ data, hoje, data_minima, resultados[] }`.
     */
    public static function recentes($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

            $hoje         = (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
            $data         = ResultadoSorteio::validarData($param['data'] ?? null, $hoje);
            $filtro_banca = filter_var($param['filtro_banca'] ?? 1, FILTER_VALIDATE_INT);
            $extracao_id  = filter_var($param['extracao_id'] ?? 0, FILTER_VALIDATE_INT);

            if ($filtro_banca === false || $filtro_banca < 1 || $filtro_banca > 4)
            {
                throw new BusinessException('filtro_banca inválido');
            }
            if ($extracao_id === false || $extracao_id < 0)
            {
                throw new BusinessException('extracao_id inválido');
            }

            TTransaction::open('permission');
            $vendedor   = self::getVendedor($usuario_id);
            $resultados = ResultadoSorteio::listar(
                TTransaction::get(), (int) $vendedor->area_id, $data, $filtro_banca, $extracao_id
            );
            TTransaction::close();

            return [
                'data'        => $data,
                'hoje'        => $hoje,
                'data_minima' => ResultadoSorteio::dataMinima($hoje),
                'resultados'  => $resultados,
            ];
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

        if (empty($lista)) throw new BusinessException('Vendedor não encontrado');
        return $lista[0];
    }
}
