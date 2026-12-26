<?php

/**
 * Regras do fechamento manual do dia (tabela `mov_fechamento_dia`).
 *
 * Venda (`BilheteRestService::registrar`) e fechamento (`FechamentoDiaRestService::fechar`) do
 * mesmo vendedor são serializados por um advisory lock de transação:
 * - a venda pega o lock **compartilhado** (vendas do vendedor seguem em paralelo entre si);
 * - o fechamento pega o lock **exclusivo**: espera as vendas em andamento confirmarem, grava o
 *   fechamento e o retrato do resumo na mesma transação; vendas que chegarem depois esperam o
 *   commit e já enxergam o dia fechado.
 *
 * Recebe a conexão PDO; não abre nem fecha transação. O lock é liberado no commit/rollback.
 */
final class FechamentoDia
{
    /** Primeiro argumento de `pg_advisory_xact_lock(int, int)`: espaço de chaves do fechamento. */
    private const LOCK_NAMESPACE = 70001;

    /** Espaço de chaves da cota diária de cancelamento (por vendedor). */
    private const LOCK_NAMESPACE_COTA_CANCELAMENTO = 70004;

    public static function travarVenda(PDO $conn, int $vendedor_id): void
    {
        $stmt = $conn->prepare('SELECT pg_advisory_xact_lock_shared(:ns, :vid)');
        $stmt->execute([':ns' => self::LOCK_NAMESPACE, ':vid' => $vendedor_id]);
    }

    public static function travarFechamento(PDO $conn, int $vendedor_id): void
    {
        $stmt = $conn->prepare('SELECT pg_advisory_xact_lock(:ns, :vid)');
        $stmt->execute([':ns' => self::LOCK_NAMESPACE, ':vid' => $vendedor_id]);
    }

    /**
     * Serializa cancelamentos do mesmo vendedor entre a contagem do dia e a gravação, para a cota
     * diária não passar do limite. Pegar **depois** de `travarVenda` e da linha do bilhete; nada
     * mais espera por esta trava, então não cria ciclo. Vendas e outros vendedores não são afetados.
     */
    public static function travarCotaCancelamento(PDO $conn, int $vendedor_id): void
    {
        $stmt = $conn->prepare('SELECT pg_advisory_xact_lock(:ns, :vid)');
        $stmt->execute([':ns' => self::LOCK_NAMESPACE_COTA_CANCELAMENTO, ':vid' => $vendedor_id]);
    }

    public static function diaFechado(PDO $conn, int $vendedor_id, ?string $data = null): bool
    {
        return self::buscar($conn, $vendedor_id, $data ?? date('Y-m-d')) !== null;
    }

    /**
     * @return array{fechado_em:string, resumo:?array}|null `resumo` = retrato gravado no fechamento
     *         (null em registros anteriores à coluna).
     */
    public static function buscar(PDO $conn, int $vendedor_id, string $data): ?array
    {
        $stmt = $conn->prepare(
            "SELECT data_hora, resumo FROM mov_fechamento_dia WHERE vendedor_id = :vid AND data_referencia = :data"
        );
        $stmt->execute([':vid' => $vendedor_id, ':data' => $data]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;

        $resumo = $row['resumo'] !== null ? json_decode((string) $row['resumo'], true) : null;
        return [
            'fechado_em' => (string) $row['data_hora'],
            'resumo'     => is_array($resumo) ? $resumo : null,
        ];
    }

    /**
     * Insere o fechamento (idempotente). Devolve `true` se este chamado fechou o dia,
     * `false` se já estava fechado. Chamar com `travarFechamento` já obtido.
     */
    public static function inserir(PDO $conn, int $vendedor_id, string $data, string $agora): bool
    {
        $stmt = $conn->prepare(
            "INSERT INTO mov_fechamento_dia (vendedor_id, data_referencia, data_hora)
             VALUES (:vid, :data, :agora)
             ON CONFLICT (vendedor_id, data_referencia) DO NOTHING"
        );
        $stmt->execute([':vid' => $vendedor_id, ':data' => $data, ':agora' => $agora]);
        return $stmt->rowCount() === 1;
    }

    /** Apaga o fechamento e o devolve (formato de `buscar`); null se não havia. Chamar com `travarFechamento`. */
    public static function remover(PDO $conn, int $vendedor_id, string $data): ?array
    {
        $anterior = self::buscar($conn, $vendedor_id, $data);
        $conn->prepare('DELETE FROM mov_fechamento_dia WHERE vendedor_id = :vid AND data_referencia = :data')
             ->execute([':vid' => $vendedor_id, ':data' => $data]);
        return $anterior;
    }

    public static function gravarResumo(PDO $conn, int $vendedor_id, string $data, array $resumo): void
    {
        $stmt = $conn->prepare(
            "UPDATE mov_fechamento_dia SET resumo = CAST(:resumo AS json)
             WHERE vendedor_id = :vid AND data_referencia = :data"
        );
        $stmt->execute([
            ':resumo' => json_encode($resumo, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            ':vid'    => $vendedor_id,
            ':data'   => $data,
        ]);
    }
}
