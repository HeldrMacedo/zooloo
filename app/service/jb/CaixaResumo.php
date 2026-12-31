<?php

/**
 * Cálculo do resumo de caixa do vendedor (usado por `CaixaRestService::resumo` e pelo
 * comprovante de `FechamentoDiaRestService::fechar`).
 *
 * Recebe a conexão PDO; não abre nem fecha transação.
 *
 * Fórmulas (todas em reais, arredondadas a 2 casas):
 * - `total_liquido`  = `total_vendido` - `total_cancelado`
 * - `total_pix`      = bilhetes ativos pagos no Pix ou com saldo do site; `total_dinheiro` = `total_liquido` - `total_pix`
 * - `saldo_liquido`  = `total_dinheiro` - `total_premios_pagos` (o Pix cai na conta da banca)
 *   (a comissão **não** é descontada do saldo; vem à parte em `total_comissao`)
 * - `total_comissao` ignora bilhetes cancelados.
 * - `total_premios_pagos` é o que o próprio vendedor pagou (`PagamentoPremio::SQL_PAGADOR`), pela data
 *   do pagamento (`mov_jb_sorteio.pago_em`; sem data, pela da venda). O que a banca pagou pelo painel,
 *   ou o histórico sem pagador, não sai do caixa dele.
 * - `por_extracao` e `por_modalidade` só contam bilhetes ativos.
 */
final class CaixaResumo
{
    public const PERIODO_MAX_DIAS = 93;

    /**
     * Resolve o período. Prioridade: `data_inicio`/`data_fim`; `data` (contrato antigo) vale
     * para os dois extremos; `dias` = últimos N dias terminando hoje (data do servidor);
     * sem nada, hoje. `data_fim` ausente = `data_inicio`.
     *
     * @return array{0:string,1:string} [inicio, fim] em `Y-m-d`
     */
    public static function periodo(array $param): array
    {
        $hoje = date('Y-m-d');

        if (!isset($param['data_inicio']) && !isset($param['data']) && isset($param['dias']))
        {
            $dias = filter_var($param['dias'], FILTER_VALIDATE_INT);
            if ($dias === false || $dias < 1 || $dias > self::PERIODO_MAX_DIAS)
            {
                throw new BusinessException('dias deve estar entre 1 e ' . self::PERIODO_MAX_DIAS);
            }
            $inicio = (new DateTime($hoje))->modify('-' . ($dias - 1) . ' day')->format('Y-m-d');
            return [$inicio, $hoje];
        }

        $inicio = $param['data_inicio'] ?? $param['data'] ?? $hoje;
        $fim    = $param['data_fim'] ?? $inicio;

        foreach (['data_inicio' => $inicio, 'data_fim' => $fim] as $nome => $valor)
        {
            $d = is_string($valor) ? DateTime::createFromFormat('Y-m-d', $valor) : false;
            if (!$d || $d->format('Y-m-d') !== $valor)
            {
                throw new BusinessException("{$nome} inválida. Use YYYY-MM-DD");
            }
        }

        if ($inicio > $fim)
        {
            throw new BusinessException('data_inicio não pode ser posterior a data_fim');
        }

        $dias = (new DateTime($inicio))->diff(new DateTime($fim))->days + 1;
        if ($dias > self::PERIODO_MAX_DIAS)
        {
            throw new BusinessException('Período máximo de ' . self::PERIODO_MAX_DIAS . ' dias');
        }

        return [$inicio, $fim];
    }

    /**
     * Filtra a saída pela permissão **atual** do vendedor: `exibe_comissao` reflete o perfil de agora
     * e `total_comissao` vira `null` quando oculto. O retrato gravado no fechamento não é alterado.
     */
    public static function aplicarPermissao(array $resumo, ?string $exibe_comissao): array
    {
        $resumo['exibe_comissao'] = $exibe_comissao;
        if ($exibe_comissao !== 'S') $resumo['total_comissao'] = null;
        return $resumo;
    }

    /**
     * @param object $vendedor `Vendedor` (precisa de vendedor_id, nome, exibe_comissao)
     */
    public static function calcular(PDO $conn, $vendedor, string $data_inicio, string $data_fim): array
    {
        $vendedor_id = (int) $vendedor->vendedor_id;
        $data_limite = (new DateTime($data_fim))->modify('+1 day')->format('Y-m-d');
        $periodo     = [':vid' => $vendedor_id, ':di' => $data_inicio, ':df' => $data_limite];

        $stmtVendas = $conn->prepare(
            "SELECT
                COUNT(*)                                   AS qtde_bilhetes,
                COALESCE(SUM(total_bilhete), 0)            AS total_vendido,
                COALESCE(SUM(comissao_valor) FILTER (WHERE cancelado = 'N'), 0) AS total_comissao,
                COUNT(*) FILTER (WHERE cancelado = 'S')    AS qtde_cancelados,
                COALESCE(SUM(total_bilhete) FILTER (WHERE cancelado = 'S'), 0) AS total_cancelado,
                COALESCE(SUM(total_bilhete) FILTER (WHERE cancelado = 'N' AND meio_pagamento <> 'DINHEIRO'), 0) AS total_pix
             FROM mov_jb
             WHERE vendedor_id = :vid AND data_hora >= :di AND data_hora < :df"
        );
        $stmtVendas->execute($periodo);
        $vendas = $stmtVendas->fetch(PDO::FETCH_ASSOC);

        // Prêmio conta no dia em que foi pago (`pago_em`): é quando o dinheiro sai do caixa.
        // Pagamentos antigos, sem data, contam pela data da venda. O filtro por usuário é só para o índice.
        $stmtPremios = $conn->prepare(
            "SELECT COALESCE(SUM(js.sorteado_valor_pago), 0) AS total_premios_pagos
             FROM mov_jb_sorteio js
             JOIN mov_jb jb ON jb.jb_id = js.jb_id
             " . PagamentoPremio::SQL_PAGADOR . "
             WHERE js.pago_usuario_id = (SELECT usuario_id FROM cad_vendedor WHERE vendedor_id = :vid)
               AND pag.vendedor_id = :vid
               AND js.sorteado_pago = 'S'
               AND COALESCE(js.pago_em, jb.data_hora) >= :di
               AND COALESCE(js.pago_em, jb.data_hora) < :df"
        );
        $stmtPremios->execute($periodo);
        $premios = $stmtPremios->fetch(PDO::FETCH_ASSOC);

        $stmtExtracoes = $conn->prepare(
            "SELECT
                e.extracao_id,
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
             ORDER BY e.hora_limite, e.extracao_id"
        );
        $stmtExtracoes->execute($periodo);
        $extracoes = $stmtExtracoes->fetchAll(PDO::FETCH_ASSOC);

        $stmtModalidades = $conn->prepare(
            "SELECT
                m.modalidade_id,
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
             ORDER BY m.apresentacao, m.modalidade_id"
        );
        $stmtModalidades->execute($periodo);
        $modalidades = $stmtModalidades->fetchAll(PDO::FETCH_ASSOC);

        $total_vendido   = Dinheiro::de($vendas['total_vendido']);
        $total_cancelado = Dinheiro::de($vendas['total_cancelado']);
        $total_premios   = Dinheiro::de($premios['total_premios_pagos']);
        $total_liquido   = $total_vendido->subtrair($total_cancelado);
        $total_pix       = Dinheiro::de($vendas['total_pix']);
        $total_dinheiro  = $total_liquido->subtrair($total_pix);

        return [
            'data'                => $data_inicio,
            'data_inicio'         => $data_inicio,
            'data_fim'            => $data_fim,
            'vendedor_id'         => $vendedor_id,
            'vendedor_nome'       => $vendedor->nome,
            'exibe_comissao'      => $vendedor->exibe_comissao,
            'qtde_bilhetes'       => (int) $vendas['qtde_bilhetes'],
            'qtde_cancelados'     => (int) $vendas['qtde_cancelados'],
            'total_vendido'       => $total_vendido->paraFloat(),
            'total_cancelado'     => $total_cancelado->paraFloat(),
            'total_liquido'       => $total_liquido->paraFloat(),
            'total_pix'           => $total_pix->paraFloat(),
            'total_dinheiro'      => $total_dinheiro->paraFloat(),
            'total_comissao'      => self::reais($vendas['total_comissao']),
            'total_premios_pagos' => $total_premios->paraFloat(),
            'saldo_liquido'       => $total_dinheiro->subtrair($total_premios)->paraFloat(),
            'por_extracao'        => array_map(fn($e) => [
                'extracao_id'        => (int)   $e['extracao_id'],
                'extracao_descricao' => $e['extracao_descricao'],
                'qtde_bilhetes'      => (int)   $e['qtde_bilhetes'],
                'total_vendido'      => self::reais($e['total_vendido']),
            ], $extracoes),
            'por_modalidade'      => array_map(fn($m) => [
                'modalidade_id' => (int)   $m['modalidade_id'],
                'modalidade'    => $m['modalidade'],
                'sigla'         => $m['sigla'],
                'qtde_bilhetes' => (int)   $m['qtde_bilhetes'],
                'total_vendido' => self::reais($m['total_vendido']),
            ], $modalidades),
        ];
    }

    private static function reais($valor): float
    {
        return Dinheiro::de($valor)->paraFloat();
    }
}
