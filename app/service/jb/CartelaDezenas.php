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
