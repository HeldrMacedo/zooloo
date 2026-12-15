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
