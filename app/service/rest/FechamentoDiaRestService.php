<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * Fechamento manual do dia do vendedor autenticado.
 *
 * Fechar o dia bloqueia novas vendas (`BilheteRestService::registrar`) até o dia seguinte.
 * A trava é por data (America/Sao_Paulo): não há "reabrir" pela API.
 */
class FechamentoDiaRestService
{
    /**
     * Situação do dia de hoje: `{ data, fechado, fechado_em }`.
     */
    public static function situacao($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new Exception('Usuário não autenticado');

            TTransaction::open('permission');
            $vendedor = self::getVendedor($usuario_id);
            $fechado_em = self::fechadoEm(TTransaction::get(), (int) $vendedor->vendedor_id, date('Y-m-d'));
            TTransaction::close();

            return self::montar(date('Y-m-d'), $fechado_em, false);
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Fecha o dia de hoje (idempotente) e devolve o resumo do dia para o comprovante.
     * `ja_fechado` indica que o dia já estava fechado (o instante original é mantido).
     */
    public static function fechar($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new Exception('Usuário não autenticado');

            $hoje = date('Y-m-d');

            TTransaction::open('permission');
            $vendedor    = self::getVendedor($usuario_id);
            $vendedor_id = (int) $vendedor->vendedor_id;
            $conn        = TTransaction::get();

            $stmt = $conn->prepare(
                "INSERT INTO mov_fechamento_dia (vendedor_id, data_referencia, data_hora)
                 VALUES (:vid, :data, :agora)
                 ON CONFLICT (vendedor_id, data_referencia) DO NOTHING"
            );
            $stmt->execute([':vid' => $vendedor_id, ':data' => $hoje, ':agora' => date('Y-m-d H:i:s')]);
            $ja_fechado = $stmt->rowCount() === 0;

            $fechado_em = self::fechadoEm($conn, $vendedor_id, $hoje);
            TTransaction::close();

            $r = self::montar($hoje, $fechado_em, $ja_fechado);
            $r['resumo'] = CaixaRestService::resumo([
                '_auth'       => $param['_auth'],
                'data_inicio' => $hoje,
                'data_fim'    => $hoje,
            ]);
            return $r;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Usado por `BilheteRestService::registrar` dentro da transação já aberta.
     */
    public static function diaFechado($conn, int $vendedor_id, ?string $data = null): bool
    {
        return self::fechadoEm($conn, $vendedor_id, $data ?? date('Y-m-d')) !== null;
    }

    private static function fechadoEm($conn, int $vendedor_id, string $data): ?string
    {
        $stmt = $conn->prepare(
            "SELECT data_hora FROM mov_fechamento_dia WHERE vendedor_id = :vid AND data_referencia = :data"
        );
        $stmt->execute([':vid' => $vendedor_id, ':data' => $data]);
        $valor = $stmt->fetchColumn();
        return $valor === false ? null : (string) $valor;
    }

    private static function montar(string $data, ?string $fechado_em, bool $ja_fechado): array
    {
        return [
            'data'       => $data,
            'fechado'    => $fechado_em !== null,
            'fechado_em' => $fechado_em,
            'ja_fechado' => $ja_fechado,
        ];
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
