<?php

/**
 * Cartela de Quininha/Seninha/Lotinha: exatamente "Qtd Números" (cad_modalidade.multiplicador)
 * dezenas distintas de 2 dígitos, entre 01 e o tamanho da cartela (cad_modalidade.qtd_dezenas_grade).
 * A apuração (func_trg_mv_sorteio_qui_sen / func_trg_mv_sorteio_lotinha) compara texto, por isso
 * "5" não vale como "05".
 */
final class CartelaDezenas
{
    public const SIGLAS = ['QUI', 'SEN', 'LOT'];

    /** A cartela grava "01,02,..." (3n−1 caracteres) em mov_jb_sort_palpite.palpite varchar(200). */
    public const MAX_DEZENAS = 67;

    public static function eh(string $sigla): bool
    {
        return in_array(strtoupper(trim($sigla)), self::SIGLAS, true);
    }

    /** Colocações que a trigger apura: QUI/SEN pagam todas, todas menos 1 e menos 2; LOT só todas. */
    public static function colocacaoFinal(string $sigla): int
    {
        return strtoupper(trim($sigla)) === 'LOT' ? 1 : 3;
    }

    /** Dezenas sorteadas por jogo (máscara dos *ResultadoForm). */
    public const SORTEADAS = ['QUI' => 5, 'SEN' => 6, 'LOT' => 15];

    /** Menor acerto premiado pela trigger: abaixo disso a cartela nunca ganha (QUI 3, SEN 4, LOT 15). */
    public static function minimoDezenas(string $sigla): int
    {
        $sigla = strtoupper(trim($sigla));
        return self::SORTEADAS[$sigla] - self::colocacaoFinal($sigla) + 1;
    }

    /**
     * Acertos que uma cartela de $qtd dezenas pode ter num sorteio de $sorteadas dezenas tiradas de
     * 01..$universo: de max(0, qtd + sorteadas − universo) a min(qtd, sorteadas). Devolve [mín, máx].
     */
    public static function acertosPossiveis(int $qtd, int $sorteadas, int $universo): array
    {
        return [max(0, $qtd + $sorteadas - $universo), min($qtd, $sorteadas)];
    }

    /**
     * Um sorteio com $acertos dezenas da cartela paga prêmio? $premios = multiplicadores das faixas
     * 1..3 (nulo = 0). Espelha func_trg_mv_sorteio_qui_sen, que decide pelo prêmio gravado na venda:
     * todas as sorteadas pagam a 1ª faixa; "todas menos 1" paga a 2ª e, se ela está zerada, cai na 3ª (que aceita quem tem ao menos
     * "todas menos 2" e ainda não ganhou); "todas menos 2" paga a 3ª. Lotinha só tem a 1ª.
     */
    public static function pagaComAcertos(string $sigla, int $acertos, array $premios): bool
    {
        $sigla = strtoupper(trim($sigla));
        $faixa = array_map(fn ($v) => round((float) ($v ?? 0), 2) > 0, array_values($premios) + [0, 0, 0]);
        $faltam = self::SORTEADAS[$sigla] - $acertos;

        if ($faltam === 0) {
            return $faixa[0];
        }
        if ($sigla === 'LOT' || $faltam < 0 || $faltam > 2) {
            return false;
        }
        return $faltam === 1 ? ($faixa[1] || $faixa[2]) : $faixa[2];
    }

    /**
     * Recusa cartela sem chance de prêmio ou com prêmio garantido (CR-05). $universo é a maior cartela
     * da banca: o sorteio sai de 01 até ela (Modalidade::gradeDaBanca), mesmo para quem marca numa
     * cartela menor. Lança BusinessException.
     */
    public static function validarFaixas(string $sigla, int $qtd, int $universo, array $premios): void
    {
        $sigla = strtoupper(trim($sigla));
        $sorteadas = self::SORTEADAS[$sigla];
        if ($universo < $sorteadas) {
            throw new BusinessException("Cartela de {$universo} números não sorteia {$sorteadas} dezenas distintas.");
        }

        [$min, $max] = self::acertosPossiveis($qtd, $sorteadas, $universo);
        $pagos = [];
        $semPremio = false;
        for ($acertos = $max; $acertos >= $min; $acertos--) {
            if (self::pagaComAcertos($sigla, $acertos, $premios)) {
                $pagos[] = $acertos;
            } else {
                $semPremio = true;
            }
        }

        if (!$pagos) {
            throw new BusinessException(
                "Qtd Números ({$qtd}) nunca ganha: os acertos possíveis vão de {$min} a {$max} e nenhuma faixa "
                . 'de prêmio ativa paga esses acertos. Ative a faixa correspondente ou aumente a Qtd Números.'
            );
        }
        if (!$semPremio) {
            throw new BusinessException(
                "Qtd Números ({$qtd}) sempre ganha: todo sorteio acerta de {$min} a {$max} dezenas e todos esses "
                . 'acertos pagam prêmio. Reduza a Qtd Números, desative uma faixa ou aumente a cartela.'
            );
        }
    }

    /**
     * Menor aposta em que toda faixa ativa paga ao menos R$ 0,01 (B31): prêmio = multiplicador × valor
     * arredondado ao centavo, então a faixa de 0,10 só paga a partir de R$ 0,05. Sem faixa ativa, zero.
     */
    public static function valorMinimo(string $sigla, array $premios): Dinheiro
    {
        $minimo = 0;
        foreach (array_slice(array_values($premios), 0, self::colocacaoFinal($sigla)) as $multiplicador) {
            $centesimos = Dinheiro::de($multiplicador)->centavos();
            if ($centesimos > 0) {
                $minimo = max($minimo, (int) ceil(50 / $centesimos));
            }
        }
        return Dinheiro::deCentavos($minimo);
    }

    /** Devolve as dezenas em ordem crescente; lança BusinessException se a cartela não vale. */
    public static function validar(array $palpites, int $qtdDezenas, int $tamanhoGrade): array
    {
        if (count($palpites) !== $qtdDezenas) {
            throw new BusinessException("Marque exatamente {$qtdDezenas} dezenas.");
        }

        $vistas = [];
        foreach ($palpites as $palpite) {
            $dezena = is_string($palpite) ? $palpite : '';
            if (!preg_match('/^\d{2}\z/', $dezena)) {
                throw new BusinessException('Dezena inválida: ' . (is_scalar($palpite) ? $palpite : '?') . '. Use 2 dígitos.');
            }
            if ((int) $dezena < 1 || (int) $dezena > $tamanhoGrade) {
                throw new BusinessException(sprintf('Dezena %s fora da cartela (01 a %02d).', $dezena, $tamanhoGrade));
            }
            if (isset($vistas[$dezena])) {
                throw new BusinessException("Dezena repetida: {$dezena}.");
            }
            $vistas[$dezena] = true;
        }

        $dezenas = array_map('strval', array_keys($vistas));
        sort($dezenas, SORT_STRING);
        return $dezenas;
    }
}
