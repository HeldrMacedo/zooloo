<?php

/**
 * Jogos instantâneos (Milhar, Centena, Dezena e Grupo): o banco sorteia milhares no ato da venda
 * (func_sorteio_milhar_instanaea) e apura como M, C, D e G. Aqui fica só a validação do item que
 * a trigger não faz (ela recorta os palpites pelo tamanho_max do jogo e aceita qualquer texto).
 * Ver docs/exec-plans/completed/2026-12-03-milhar-instantanea.md.
 */
final class JogoInstantaneo
{
    public const SIGLAS = ['MINST', 'CINST', 'DINST', 'GINST'];

    /** int_jogo.filtro_banca dos quatro jogos: o tipo de jogo "Mod. Instantânea". */
    public const FILTRO_BANCA = 5;

    /** Formato do palpite e textos das mensagens: [formato, inválido, repetido]. */
    private const PALPITE = [
        'MINST' => ['/^\d{4}\z/', 'Milhar inválida', 'Milhar repetida'],
        'CINST' => ['/^\d{3}\z/', 'Centena inválida', 'Centena repetida'],
        'DINST' => ['/^\d{2}\z/', 'Dezena inválida', 'Dezena repetida'],
        // int_grupo.grupo é char(2): o grupo 5 vem como "05".
        'GINST' => ['/^(0[1-9]|1\d|2[0-5])\z/', 'Grupo inválido', 'Grupo repetido'],
    ];

    /** Quantos palpites diferentes o jogo tem (milhar 0000 a 9999, grupo 01 a 25). */
    private const RESULTADOS = ['MINST' => 10000, 'CINST' => 1000, 'DINST' => 100, 'GINST' => 25];

    public static function eh(?string $sigla): bool
    {
        return in_array(trim((string) $sigla), self::SIGLAS, true);
    }

    /**
     * Confere formato e repetição. Devolve os palpites como texto, na ordem recebida.
     *
     * @return string[]
     */
    public static function validarPalpites(string $sigla, array $palpites): array
    {
        $sigla = trim($sigla);
        if (!isset(self::PALPITE[$sigla])) {
            throw new BusinessException('Modalidade não é de jogo instantâneo.');
        }
        if ($palpites === []) {
            throw new BusinessException('Informe ao menos um palpite.');
        }
        [$formato, $invalido, $repetido] = self::PALPITE[$sigla];
        $vistos = [];
        foreach ($palpites as $p) {
            $p = (string) $p;
            if (!preg_match($formato, $p)) {
                throw new BusinessException("{$invalido}: {$p}");
            }
            if (isset($vistos[$p])) {
                throw new BusinessException("{$repetido}: {$p}");
            }
            $vistos[$p] = true;
        }
        // Todos os resultados possíveis: a aposta sempre ganha, a trava da banca refaria o sorteio
        // até o teto de tentativas e seguraria o lock das vendas instantâneas nesse tempo.
        if (count($vistos) >= self::RESULTADOS[$sigla]) {
            throw new BusinessException('A aposta não pode ter todos os palpites possíveis do jogo.');
        }
        // array_keys devolve "1234" como int: volta para texto.
        return array_map('strval', array_keys($vistos));
    }

    /** cad_modalidade.qtd_max_palpites: nula = sem limite. */
    public static function validarQuantidade(int $quantidade, ?int $maximo): void
    {
        if ($maximo !== null && $maximo > 0 && $quantidade > $maximo) {
            $texto = $maximo === 1 ? '1 palpite' : "{$maximo} palpites";
            throw new BusinessException("Esta modalidade aceita no máximo {$texto} por aposta.");
        }
    }

    /** Colocação de 1 até cad_modalidade.qtd_premios. */
    public static function validarColocacao(int $ini, int $fim, int $max): void
    {
        if ($ini < 1 || $fim > $max || $ini > $fim) {
            $faixa = $max <= 1 ? 'só o 1º prêmio' : "do 1º ao {$max}º prêmio";
            throw new BusinessException("Colocação inválida: escolha {$faixa}.");
        }
    }

    /**
     * Janela de venda da área (cad_area): as duas horas em HH:MM ou nenhuma, sem virar o dia.
     *
     * @return array{0:?string, 1:?string}
     */
    public static function validarJanela($inicial, $final): array
    {
        $inicial = trim((string) $inicial);
        $final   = trim((string) $final);
        if ($inicial === '' && $final === '') {
            return [null, null];
        }
        if ($inicial === '' || $final === '') {
            throw new BusinessException('Informe as duas horas da janela do instantâneo, ou nenhuma.');
        }
        foreach ([$inicial, $final] as $hora) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d\z/', $hora)) {
                throw new BusinessException("Hora inválida: {$hora}");
            }
        }
        if ($inicial >= $final) {
            throw new BusinessException('A hora inicial do instantâneo deve ser menor que a final.');
        }
        return [$inicial, $final];
    }

    /** Horas em HH:MM:SS: inicial incluída, final excluída; sem janela = sempre dentro. */
    public static function dentroDaJanela(string $agora, ?string $inicial, ?string $final): bool
    {
        return $inicial === null || $final === null || ($agora >= $inicial && $agora < $final);
    }

    /** Recusa a venda fora da janela da área, no relógio de Brasília do banco. */
    public static function exigirHorario(PDO $conn, int $areaId): void
    {
        $stmt = $conn->prepare(
            "SELECT instantaneo_hora_inicial::text AS inicial, instantaneo_hora_final::text AS final,
                    (statement_timestamp() AT TIME ZONE 'America/Sao_Paulo')::time::text AS agora
               FROM cad_area WHERE area_id = ?"
        );
        $stmt->execute([$areaId]);
        $a = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($a && !self::dentroDaJanela($a['agora'], $a['inicial'], $a['final'])) {
            $de  = substr($a['inicial'], 0, 5);
            $ate = substr($a['final'], 0, 5);
            throw new BusinessException("Fora do horário de venda do jogo instantâneo (das {$de} às {$ate}).");
        }
    }

    /** Há extração instantânea e ela não está ligada à área (cfg_area_extracao)? */
    public static function foraDaArea(PDO $conn, int $areaId): bool
    {
        $stmt = $conn->prepare(
            "SELECT 1 FROM cad_extracao e
              WHERE e.extracao_instantanea = 'S' AND NOT EXISTS (
                    SELECT 1 FROM cfg_area_extracao ae
                     WHERE ae.extracao_id = e.extracao_id AND ae.area_id = ? AND ae.ativo = true)"
        );
        $stmt->execute([$areaId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Extração instantânea cadastrada (só pode haver uma) e ativa. */
    public static function extracaoId(PDO $conn): int
    {
        $row = $conn->query(
            "SELECT extracao_id, ativo FROM cad_extracao WHERE extracao_instantanea = 'S' ORDER BY extracao_id LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new BusinessException('Jogos instantâneos não estão configurados.');
        }
        if (trim((string) $row['ativo']) !== 'S') {
            throw new BusinessException('Jogo instantâneo não está liberado para venda.');
        }
        return (int) $row['extracao_id'];
    }
}
