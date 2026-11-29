<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

class CaixaRestService
{
    private const PERIODO_MAX_DIAS = 93;

    /**
     * Resolve o período do relatório. Aceita `data_inicio`/`data_fim`; `data` (contrato antigo)
     * vale para os dois extremos; sem nada, hoje. `data_fim` ausente = `data_inicio`.
     *
     * @return array{0:string,1:string} [inicio, fim] em `Y-m-d`
     */
    public static function resolverPeriodo(array $param): array
    {
        $hoje   = date('Y-m-d');
        $inicio = $param['data_inicio'] ?? $param['data'] ?? $hoje;
        $fim    = $param['data_fim'] ?? $inicio;

        foreach (['data_inicio' => $inicio, 'data_fim' => $fim] as $nome => $valor)
        {
            $d = is_string($valor) ? DateTime::createFromFormat('Y-m-d', $valor) : false;
            if (!$d || $d->format('Y-m-d') !== $valor)
            {
                throw new Exception("{$nome} inválida. Use YYYY-MM-DD");
            }
        }

        if ($inicio > $fim)
        {
            throw new Exception('data_inicio não pode ser posterior a data_fim');
        }

        $dias = (new DateTime($inicio))->diff(new DateTime($fim))->days + 1;
        if ($dias > self::PERIODO_MAX_DIAS)
        {
            throw new Exception('Período máximo de ' . self::PERIODO_MAX_DIAS . ' dias');
        }

        return [$inicio, $fim];
    }

    /**
     * Retorna o resumo financeiro do vendedor autenticado para o período informado
     * (`data_inicio`/`data_fim`, ou `data`; padrão: hoje).
     *
     * `total_comissao` ignora bilhetes cancelados. `total_premios_pagos` considera os bilhetes
     * do período (data da venda), não a data do pagamento. `por_extracao` e `por_modalidade`
     * só contam bilhetes ativos.
     */
    public static function resumo($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;

            if (!$usuario_id) throw new Exception('Usuário não autenticado');

            [$data_inicio, $data_fim] = self::resolverPeriodo($param);
            $data_limite = (new DateTime($data_fim))->modify('+1 day')->format('Y-m-d');

            TTransaction::open('permission');

            $vendedor    = self::getVendedor($usuario_id);
            $vendedor_id = $vendedor->vendedor_id;
            $conn        = TTransaction::get();

            // Totais de venda e comissão do dia
            $stmtVendas = $conn->prepare(
                "SELECT
                    COUNT(*)                                   AS qtde_bilhetes,
                    COALESCE(SUM(total_bilhete), 0)            AS total_vendido,
                    COALESCE(SUM(comissao_valor) FILTER (WHERE cancelado = 'N'), 0) AS total_comissao,
                    COUNT(*) FILTER (WHERE cancelado = 'S')    AS qtde_cancelados,
                    COALESCE(SUM(total_bilhete) FILTER (WHERE cancelado = 'S'), 0) AS total_cancelado
                 FROM mov_jb
                 WHERE vendedor_id = :vid AND data_hora >= :di AND data_hora < :df"
            );
            $stmtVendas->execute([':vid' => $vendedor_id, ':di' => $data_inicio, ':df' => $data_limite]);
            $vendas = $stmtVendas->fetch(\PDO::FETCH_ASSOC);

            // Total de prêmios pagos no dia
            $stmtPremios = $conn->prepare(
                "SELECT COALESCE(SUM(jsp.sorteado_valor_pago), 0) AS total_premios_pagos
                 FROM mov_jb_sorteio jsp
                 JOIN mov_jb jb ON jb.jb_id = jsp.jb_id
                 WHERE jb.vendedor_id = :vid
                   AND jb.data_hora >= :di AND jb.data_hora < :df
                   AND jsp.sorteado_pago = 'S'"
            );
            $stmtPremios->execute([':vid' => $vendedor_id, ':di' => $data_inicio, ':df' => $data_limite]);
            $premios = $stmtPremios->fetch(\PDO::FETCH_ASSOC);

            // Totais por extração
            $stmtExtracoes = $conn->prepare(
                "SELECT
                    COALESCE(e.descricao_mobile, e.descricao) AS extracao_descricao,
                    COUNT(DISTINCT jb.jb_id)                  AS qtde_bilhetes,
                    COALESCE(SUM(js.total_sorteio), 0)        AS total_vendido
                 FROM mov_jb_sorteio js
                 JOIN mov_jb jb ON jb.jb_id = js.jb_id
                 JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
                 JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
                 WHERE jb.vendedor_id = :vid
                   AND jb.data_hora >= :di AND jb.data_hora < :df
                   AND jb.cancelado = 'N'
                 GROUP BY e.extracao_id, e.descricao, e.descricao_mobile, e.hora_limite
                 ORDER BY e.hora_limite"
            );
            $stmtExtracoes->execute([':vid' => $vendedor_id, ':di' => $data_inicio, ':df' => $data_limite]);
            $extracoes = $stmtExtracoes->fetchAll(\PDO::FETCH_ASSOC);

            // Totais por modalidade (bilhetes ativos)
            $stmtModalidades = $conn->prepare(
                "SELECT
                    m.apresentacao                           AS modalidade,
                    TRIM(j.abreviacao)                       AS sigla,
                    COUNT(DISTINCT jb.jb_id)                 AS qtde_bilhetes,
                    COALESCE(SUM(js.total_sorteio), 0)       AS total_vendido
                 FROM mov_jb_sorteio js
                 JOIN mov_jb jb ON jb.jb_id = js.jb_id
                 JOIN cad_modalidade m ON m.modalidade_id = js.modalidade_id
                 JOIN int_jogo j ON j.jogo_id = m.jogo_id
                 WHERE jb.vendedor_id = :vid
                   AND jb.data_hora >= :di AND jb.data_hora < :df
                   AND jb.cancelado = 'N'
                 GROUP BY m.modalidade_id, m.apresentacao, j.abreviacao
                 ORDER BY m.apresentacao"
            );
            $stmtModalidades->execute([':vid' => $vendedor_id, ':di' => $data_inicio, ':df' => $data_limite]);
            $modalidades = $stmtModalidades->fetchAll(\PDO::FETCH_ASSOC);

            TTransaction::close();

            $total_vendido  = (float) $vendas['total_vendido'];
            $total_cancelado = (float) $vendas['total_cancelado'];
            $total_comissao = (float) $vendas['total_comissao'];
            $total_premios  = (float) $premios['total_premios_pagos'];
            $saldo_liquido  = $total_vendido - $total_cancelado - $total_premios;

            return [
                'data'              => $data_inicio,
                'data_inicio'       => $data_inicio,
                'data_fim'          => $data_fim,
                'vendedor_id'       => (int) $vendedor_id,
                'vendedor_nome'     => $vendedor->nome,
                'exibe_comissao'    => $vendedor->exibe_comissao,
                'qtde_bilhetes'     => (int) $vendas['qtde_bilhetes'],
                'qtde_cancelados'   => (int) $vendas['qtde_cancelados'],
                'total_vendido'     => $total_vendido,
                'total_cancelado'   => $total_cancelado,
                'total_liquido'     => $total_vendido - $total_cancelado,
                'total_comissao'    => $total_comissao,
                'total_premios_pagos' => $total_premios,
                'saldo_liquido'     => $saldo_liquido,
                'por_extracao'      => array_map(fn($e) => [
                    'extracao_descricao' => $e['extracao_descricao'],
                    'qtde_bilhetes'      => (int)   $e['qtde_bilhetes'],
                    'total_vendido'      => (float) $e['total_vendido'],
                ], $extracoes),
                'por_modalidade'    => array_map(fn($m) => [
                    'modalidade'    => $m['modalidade'],
                    'sigla'         => $m['sigla'],
                    'qtde_bilhetes' => (int)   $m['qtde_bilhetes'],
                    'total_vendido' => (float) $m['total_vendido'],
                ], $modalidades),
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

        if (empty($lista)) throw new Exception('Vendedor não encontrado');
        return $lista[0];
    }
}
