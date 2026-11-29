<?php

use Adianti\Database\TTransaction;

/**
 * Coleta: saldo e lançamentos do coletor/gerente (`cad_coletor`) sobre os pontos (vendedores) da
 * sua carteira. Só o coletor autenticado acessa (`BusinessException` para os demais). Regras e
 * fórmulas em `Coleta`. O `vendedor_id` informado é sempre conferido contra a carteira.
 */
class ColetaRestService
{
    /**
     * Saldos dos pontos na `data` (`Y-m-d`, padrão hoje):
     * `{ data, saldo_desde, pontos[], totais }` — ver `docs/references/api-contract.md`.
     */
    public static function saldos($param)
    {
        try
        {
            [$data] = CaixaResumo::periodo(isset($param['data']) ? ['data' => $param['data']] : []);

            TTransaction::open('permission');
            $conn    = TTransaction::get();
            $coletor = Coleta::resolverColetor($conn, $param['_auth']['id'] ?? null);
            $inicio  = Coleta::dataInicio($conn);
            $pontos  = array_values(Coleta::saldos($conn, Coleta::pontos($conn, $coletor), $data, $inicio));
            TTransaction::close();

            return ['data' => $data, 'saldo_desde' => $inicio, 'pontos' => $pontos, 'totais' => Coleta::totaisSaldos($pontos)];
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /** Lançamentos da carteira na `data` (padrão hoje): `{ data, lancamentos[], totais }`. */
    public static function lancamentos($param)
    {
        try
        {
            [$data] = CaixaResumo::periodo(isset($param['data']) ? ['data' => $param['data']] : []);

            TTransaction::open('permission');
            $conn    = TTransaction::get();
            $coletor = Coleta::resolverColetor($conn, $param['_auth']['id'] ?? null);
            $lista   = Coleta::lancamentos($conn, $coletor, Coleta::pontos($conn, $coletor), $data, date('Y-m-d'));
            TTransaction::close();

            return ['data' => $data, 'lancamentos' => $lista, 'totais' => Coleta::totaisLancamentos($lista)];
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Grava um lote (1 item = lançamento individual) em uma transação. Cada item:
     * `chave` (id gerado pelo app, idempotência), `vendedor_id`, `tipo` (`coleta`|`pagamento`),
     * `valor`, `observacao?`. Devolve `{ lancamentos[] }` com os recibos; `repetido` = a chave já
     * existia e nada foi gravado de novo.
     */
    public static function lancar($param)
    {
        try
        {
            $itens = Coleta::validarLote($param['lancamentos'] ?? null);

            TTransaction::open('permission');
            $conn    = TTransaction::get();
            $coletor = Coleta::resolverColetor($conn, $param['_auth']['id'] ?? null);
            $recibos = Coleta::lancar($conn, $coletor, Coleta::pontos($conn, $coletor), $itens, date('Y-m-d H:i:s'));
            TTransaction::close();

            return ['lancamentos' => $recibos];
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /** Exclui um lançamento do próprio coletor feito hoje: `{ excluido, lancamento_id }`. */
    public static function excluir($param)
    {
        try
        {
            $id = filter_var($param['lancamento_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id <= 0) throw new BusinessException('lancamento_id inválido');

            TTransaction::open('permission');
            $conn    = TTransaction::get();
            $coletor = Coleta::resolverColetor($conn, $param['_auth']['id'] ?? null);
            Coleta::excluir($conn, $coletor, $id, date('Y-m-d'));
            TTransaction::close();

            return ['excluido' => true, 'lancamento_id' => $id];
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }
}
