<?php

/**
 * Milhar brinde automática: bilhete do Jogo do Bicho a partir de `valor_milhar_brinde` ganha uma
 * milhar sorteada pelo servidor, no 1º prêmio da extração que corre primeiro, valendo
 * `valor_milharpremiada`. Só com `ativo_milharpremiada = 'S'`. Regra: docs/product-specs/dominio.md.
 */
class MilharBrinde
{
    /** int_jogo da Milhar Brinde (`MB`). O item do brinde é o único com total_sorteio zero. */
    private const JOGO_ID = 20;

    /** `null` com o brinde desligado, sem valor mínimo, sem prêmio positivo ou sem a modalidade cadastrada. */
    public static function configuracao(PDO $conn): ?array
    {
        $p = $conn->query(
            'SELECT ativo_milharpremiada, valor_milhar_brinde, valor_milharpremiada,
                    (SELECT MIN(modalidade_id) FROM cad_modalidade WHERE jogo_id = ' . self::JOGO_ID . ') AS modalidade_id
             FROM cfg_parametros ORDER BY parametros_id LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);

        if (!$p || trim((string) $p['ativo_milharpremiada']) !== 'S') return null;
        if ($p['valor_milhar_brinde'] === null || $p['modalidade_id'] === null) return null;

        $premio = Dinheiro::de($p['valor_milharpremiada']);
        if (!$premio->ehPositivo()) return null;

        return [
            'modalidade_id' => (int) $p['modalidade_id'],
            'valor_minimo'  => Dinheiro::de($p['valor_milhar_brinde']),
            'valor_premio'  => $premio,
        ];
    }

    /** Grava o brinde do bilhete, se tiver direito. Chamar na transação da venda, depois dos itens. */
    public static function conceder(PDO $conn, int $jbId, Dinheiro $total, array $sorteioIds): void
    {
        $config = $sorteioIds ? self::configuracao($conn) : null;
        if ($config === null || $config['valor_minimo']->maiorQue($total)) return;

        $stmt = $conn->prepare(
            'SELECT ms.sorteio_id FROM mov_sorteio ms JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
              WHERE ms.sorteio_id = ANY(CAST(:ids AS bigint[]))
              ORDER BY ms.data_sorteio, e.hora_limite, ms.sorteio_id LIMIT 1'
        );
        $stmt->execute([':ids' => '{' . implode(',', array_map('intval', $sorteioIds)) . '}']);

        $item = new MovJbSorteio;
        $item->jb_id               = $jbId;
        $item->sorteio_id          = (int) $stmt->fetchColumn();
        $item->modalidade_id       = $config['modalidade_id'];
        $item->palpites            = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $item->palpites_quantidade = 1;
        $item->colocao_inicial     = 1;
        $item->colocao_final       = 1;
        $item->valor_palpites      = 0;
        $item->total_sorteio       = 0;
        $item->comissao_sorteio    = 0;
        $item->sorteado            = 'N';
        $item->sorteado_colocacao  = '0';
        $item->sorteado_valor      = 0;
        $item->sorteado_pago       = 'N';
        $item->previsao_premio     = 0;
        $item->sorteado_valor_pago = 0;
        $item->store();

        // As triggers da MB premiam pelo multiplicador ou cotação; o brinde vale o prêmio dos parâmetros.
        $premio = $config['valor_premio']->paraBanco();
        $conn->prepare('UPDATE mov_jb_sorteio SET previsao_premio = ? WHERE jb_sorteio_id = ?')
            ->execute([$premio, $item->jb_sorteio_id]);
        $conn->prepare('UPDATE mov_jb_sort_palpite SET premio_colocacao_01 = ? WHERE jb_sorteio_id = ?')
            ->execute([$premio, $item->jb_sorteio_id]);
    }

    /** Item concedido por `conceder`: MB sem valor cobrado (a venda avulsa nunca grava total zero). */
    public static function ehBrinde(string $sigla, $totalSorteio): bool
    {
        return trim($sigla) === 'MB' && Dinheiro::de($totalSorteio)->ehZero();
    }
}
