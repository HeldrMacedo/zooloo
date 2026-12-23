<?php

/**
 * Regra única de "sorteio vendável": aberto, sem resultado lançado, extração ativa e ligada (ativa) à área, e
 * data_sorteio + hora_limite ainda no futuro em America/Sao_Paulo.
 * Usada pela listagem (SorteioRestService::abertos/datas) e pela venda
 * (BilheteRestService::validarSorteioAberto) para as três nunca divergirem.
 *
 * Recebe a conexão PDO; não abre nem fecha transação.
 */
final class SorteioDisponibilidade
{
    /** Instante da consulta, não o início da transação (`NOW()`): a venda pode ter esperado uma trava. */
    private const AGORA_SP = "(statement_timestamp() AT TIME ZONE 'America/Sao_Paulo')";

    private static function fromVendavel(): string
    {
        return "
            FROM mov_sorteio ms
            JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
            JOIN cfg_area_extracao ae ON ae.extracao_id = e.extracao_id
             AND ae.area_id = :area_id
             AND ae.ativo = true
           WHERE ms.situacao = 'A'
             AND trim(COALESCE(ms.numeros_sorteados, '')) = ''
             AND e.ativo = 'S'
             AND (ms.data_sorteio + e.hora_limite) > " . self::AGORA_SP;
    }

    /**
     * Sorteios vendáveis da área na data (Y-m-d), por hora limite, só das extrações do jogo
     * (cad_extracao.filtro_banca: 1 = JB, 2 = Quininha, 3 = Seninha, 4 = Lotinha).
     */
    public static function listarAbertos(PDO $conn, int $areaId, string $data, int $filtroBanca = 1): array
    {
        $stmt = $conn->prepare("
            SELECT ms.sorteio_id,
                   ms.sorteio_numero,
                   ms.data_sorteio,
                   ms.hora_sorteio,
                   ms.situacao,
                   e.extracao_id,
                   COALESCE(e.descricao_mobile, e.descricao) AS extracao_descricao,
                   e.descricao                               AS extracao_descricao_completa,
                   e.hora_limite,
                   e.extracao_instantanea,
                   e.premiacao_maxima
            " . self::fromVendavel() . "
             AND ms.data_sorteio = :data
             AND e.filtro_banca = :filtro_banca
           ORDER BY e.hora_limite ASC, ms.sorteio_id ASC");
        $stmt->execute([':area_id' => $areaId, ':data' => $data, ':filtro_banca' => $filtroBanca]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Datas (Y-m-d, crescentes, sem repetir) com ao menos um sorteio vendável do jogo na área. */
    public static function listarDatas(PDO $conn, int $areaId, int $filtroBanca = 1): array
    {
        $stmt = $conn->prepare(
            "SELECT DISTINCT ms.data_sorteio::text AS data " . self::fromVendavel()
            . " AND e.filtro_banca = :filtro_banca ORDER BY 1"
        );
        $stmt->execute([':area_id' => $areaId, ':filtro_banca' => $filtroBanca]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function estaVendavel(PDO $conn, int $sorteioId, int $areaId): bool
    {
        $stmt = $conn->prepare("SELECT 1 " . self::fromVendavel() . " AND ms.sorteio_id = :sorteio_id");
        $stmt->execute([':area_id' => $areaId, ':sorteio_id' => $sorteioId]);
        return $stmt->fetchColumn() !== false;
    }

    /** A data (Y-m-d) é anterior a hoje em America/Sao_Paulo? */
    public static function dataAnteriorAHoje(PDO $conn, string $data): bool
    {
        $stmt = $conn->prepare("SELECT CAST(:data AS date) < CAST(" . self::AGORA_SP . " AS date)");
        $stmt->execute([':data' => $data]);
        return (bool) $stmt->fetchColumn();
    }

    /** Existe outro sorteio aberto da mesma extração de $sorteioId na $data? */
    public static function existeOutroAbertoNaData(PDO $conn, int $sorteioId, string $data): bool
    {
        $stmt = $conn->prepare(
            "SELECT 1
               FROM mov_sorteio outro
               JOIN mov_sorteio atual ON atual.extracao_id = outro.extracao_id
              WHERE atual.sorteio_id = :sorteio_id
                AND outro.sorteio_id <> atual.sorteio_id
                AND outro.situacao = 'A'
                AND outro.data_sorteio = CAST(:data AS date)"
        );
        $stmt->execute([':sorteio_id' => $sorteioId, ':data' => $data]);
        return $stmt->fetchColumn() !== false;
    }
}
