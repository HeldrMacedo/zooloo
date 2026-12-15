<?php

/**
 * Regras do lançamento de resultado comuns ao JB (ResultadoForm) e às loterias de dezenas
 * (Quininha/Seninha/LotinhaResultadoForm). Sem banco.
 * Regra de negócio: docs/product-specs/dominio.md, seção "Lançamento de resultado".
 */
final class ResultadoLancamento
{
    public const FUSO = 'America/Sao_Paulo';

    /** O resultado só entra depois do sorteio: data + hora, no fuso da banca. */
    public static function podeLancar(string $dataSorteio, ?string $horaSorteio, DateTimeImmutable $agora): bool
    {
        $sorteio = new DateTimeImmutable($dataSorteio . ' ' . ($horaSorteio ?: '00:00:00'), new DateTimeZone(self::FUSO));
        return $agora >= $sorteio;
    }

    public static function exigirHorario(?string $dataSorteio, ?string $horaSorteio): void
    {
        if (empty($dataSorteio)) {
            throw new BusinessException('Sorteio sem data: o resultado não pode ser lançado.');
        }
        if (!self::podeLancar($dataSorteio, $horaSorteio, new DateTimeImmutable('now'))) {
            $data = (new DateTimeImmutable($dataSorteio))->format('d/m/Y');
            throw new BusinessException("O sorteio só pode ser lançado após {$data} às " . ($horaSorteio ?: '00:00:00'));
        }
    }

    /** JB: exatamente $quantidade (`premiacao_maxima`) milhares. Devolve o texto sem espaços. */
    public static function validarMilhares(string $texto, int $quantidade): string
    {
        if ($quantidade < 1) {
            throw new BusinessException('Cadastre o Prêmio Máximo da extração antes de lançar o resultado.');
        }
        $milhares = trim($texto) === '' ? [] : self::itens($texto);
        foreach ($milhares as $i => $milhar) {
            if (!preg_match('/^\d{4}\z/', $milhar)) {
                throw new BusinessException(sprintf(
                    '%dº prêmio inválido: "%s". Cada prêmio tem 4 dígitos, separados por vírgula.', $i + 1, $milhar
                ));
            }
        }
        if (count($milhares) !== $quantidade) {
            throw new BusinessException("Informe os {$quantidade} prêmios do sorteio, com 4 dígitos cada.");
        }
        return implode(',', $milhares);
    }

    /**
     * Loterias: $quantidade dezenas distintas de 01 a $grade (Modalidade::gradeDaBanca). A repetida
     * daria prêmio errado: a trigger compara conjuntos (`@>`) e ignora duplicatas.
     */
    public static function validarDezenas(string $texto, int $quantidade, int $grade): string
    {
        if ($grade < 1) {
            throw new BusinessException('Cadastre a modalidade antes de lançar o resultado.');
        }
        $dezenas = self::itens($texto);
        if (count($dezenas) !== $quantidade) {
            throw new BusinessException("Informe exatamente {$quantidade} dezenas separadas por vírgula.");
        }
        CartelaDezenas::validar($dezenas, $quantidade, $grade);
        return implode(',', $dezenas);
    }

    /**
     * Separa por vírgula. O item inválido volta na mensagem de erro, e o TMessage a põe num
     * script como HTML: por isso escapa e troca quebras de linha por espaço.
     *
     * @return string[]
     */
    private static function itens(string $texto): array
    {
        $texto = htmlspecialchars((string) preg_replace('/\s+/', ' ', $texto));
        return array_map('trim', explode(',', $texto));
    }
}
