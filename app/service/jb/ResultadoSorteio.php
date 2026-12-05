<?php

/**
 * Resultados dos sorteios encerrados (situacao = 'F') para consulta do vendedor
 * (ResultadoRestService::recentes). Converte `mov_sorteio.numeros_sorteados` em prêmios:
 * no Jogo do Bicho cada número é uma milhar com grupo e bicho; nos jogos de dezenas
 * (Quininha, Seninha, Lotinha) só a dezena.
 *
 * Recebe a conexão PDO; não abre nem fecha transação.
 */
final class ResultadoSorteio
{
    /** Quantos dias para trás (além de hoje) o vendedor pode consultar. */
    public const DIAS_CONSULTA = 30;

    public const BICHOS = [
        1  => 'Avestruz',  2  => 'Águia',    3  => 'Burro',    4  => 'Borboleta',
        5  => 'Cachorro',  6  => 'Cabra',    7  => 'Carneiro', 8  => 'Camelo',
        9  => 'Cobra',     10 => 'Coelho',   11 => 'Cavalo',   12 => 'Elefante',
        13 => 'Galo',      14 => 'Gato',     15 => 'Jacaré',   16 => 'Leão',
        17 => 'Macaco',    18 => 'Porco',    19 => 'Pavão',    20 => 'Peru',
        21 => 'Touro',     22 => 'Tigre',    23 => 'Urso',     24 => 'Veado',
        25 => 'Vaca',
    ];

    /** Grupo da milhar pela dezena final: 01–04 = 1 ... 97–99 e 00 = 25. */
    public static function grupo(string $milhar): int
    {
        $dezena = (int) substr($milhar, -2);
        return $dezena === 0 ? 25 : (int) ceil($dezena / 4);
    }

    /**
     * Prêmios na ordem sorteada. JB (`filtro_banca` 1): `numero` com 4 dígitos, `grupo` e
     * `grupo_descricao`. Demais jogos: `numero` com 2 dígitos e grupo `null`.
     */
    public static function numeros(?string $numerosSorteados, int $filtroBanca): array
    {
        $partes = array_values(array_filter(
            array_map('trim', explode(',', (string) $numerosSorteados)),
            fn ($n) => $n !== ''
        ));

        $numeros = [];
        foreach ($partes as $i => $num) {
            if ($filtroBanca === 1) {
                $milhar = str_pad($num, 4, '0', STR_PAD_LEFT);
                $grupo = self::grupo($milhar);
                $numeros[] = [
                    'posicao'         => $i + 1,
                    'numero'          => $milhar,
                    'grupo'           => $grupo,
                    'grupo_descricao' => self::BICHOS[$grupo],
                ];
            } else {
                $numeros[] = [
                    'posicao'         => $i + 1,
                    'numero'          => str_pad($num, 2, '0', STR_PAD_LEFT),
                    'grupo'           => null,
                    'grupo_descricao' => null,
                ];
            }
        }
        return $numeros;
    }

    /**
     * Valida a data consultada (`Y-m-d`, padrão `$hoje`): nem futura nem mais antiga que
     * DIAS_CONSULTA dias. Devolve a data.
     */
    public static function validarData($data, string $hoje): string
    {
        $data = $data ?? $hoje;
        $d = is_string($data) ? \DateTime::createFromFormat('!Y-m-d', $data) : false;
        if (!$d || $d->format('Y-m-d') !== $data) {
            throw new BusinessException('data inválida. Use AAAA-MM-DD');
        }
        if ($data > $hoje) {
            throw new BusinessException('Data não pode ser posterior a hoje');
        }
        if ($data < self::dataMinima($hoje)) {
            throw new BusinessException('Consulta limitada aos últimos ' . self::DIAS_CONSULTA . ' dias');
        }
        return $data;
    }

    public static function dataMinima(string $hoje): string
    {
        return (new \DateTime($hoje))->modify('-' . self::DIAS_CONSULTA . ' day')->format('Y-m-d');
    }

    /**
     * Sorteios encerrados na data, das extrações do jogo ligadas (ativas) à área, do mais
     * recente para o mais antigo. `$extracaoId` 0 = todas. A extração instantânea (filtro_banca 1)
     * entra no Jogo do Bicho como no legado, um sorteio por item vendido, com `instantanea` true,
     * em toda área (a venda dela não olha cfg_area_extracao).
     */
    public static function listar(PDO $conn, int $areaId, string $data, int $filtroBanca, int $extracaoId = 0): array
    {
        $filtroExtracao = $extracaoId > 0 ? 'AND ms.extracao_id = :extracao_id' : '';
        $stmt = $conn->prepare("
            SELECT ms.sorteio_id,
                   ms.sorteio_numero,
                   ms.data_sorteio::text AS data_sorteio,
                   ms.hora_sorteio::text AS hora_sorteio,
                   ms.numeros_sorteados,
                   e.extracao_id,
                   e.extracao_instantanea,
                   COALESCE(e.descricao_mobile, e.descricao) AS extracao_descricao
              FROM mov_sorteio ms
              JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
             WHERE ms.situacao = 'F'
               -- A extração instantânea vende em toda área: o resultado também aparece em toda área.
               AND (e.extracao_instantanea = 'S' OR EXISTS (
                    SELECT 1 FROM cfg_area_extracao ae
                     WHERE ae.extracao_id = e.extracao_id AND ae.area_id = :area_id AND ae.ativo = true))
               AND ms.data_sorteio = :data
               AND e.filtro_banca = :filtro_banca
               {$filtroExtracao}
             ORDER BY e.hora_limite DESC, ms.sorteio_id DESC");
        $params = [':area_id' => $areaId, ':data' => $data, ':filtro_banca' => $filtroBanca];
        if ($extracaoId > 0) {
            $params[':extracao_id'] = $extracaoId;
        }
        $stmt->execute($params);

        $resultados = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $resultados[] = [
                'sorteio_id'         => (int) $row['sorteio_id'],
                'sorteio_numero'     => (int) $row['sorteio_numero'],
                'data_sorteio'       => $row['data_sorteio'],
                'hora_sorteio'       => $row['hora_sorteio'],
                'extracao_id'        => (int) $row['extracao_id'],
                'extracao_descricao' => $row['extracao_descricao'],
                'instantanea'        => trim((string) $row['extracao_instantanea']) === 'S',
                'numeros'            => self::numeros($row['numeros_sorteados'], $filtroBanca),
            ];
        }
        return $resultados;
    }
}
