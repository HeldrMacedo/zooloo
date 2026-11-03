<?php

/**
 * Calcula total_sorteio e valor_palpites de um item de bilhete (mov_jb_sorteio).
 *
 * valor_palpites é o valor de UMA aposta numa UMA colocação: as triggers
 * func_trg_mov_jb_sorteio_previsao e func_trg_mv_jb_sorteio_atualiza_palpites calculam
 * prêmio = multiplicador × valor_palpites. Regra conferida contra o banco legado (jb).
 * Detalhes: docs/product-specs/dominio.md, seção "Valor do palpite".
 */
class ApostaValorCalculator
{
    // Jogos cujo conjunto de palpites forma uma única aposta; o valor informado é gravado como veio.
    private const BILHETINHO = ['BIL', 'QUI', 'SEN', 'LOT'];

    /**
     * @param string $abreviacao           int_jogo.abreviacao (M, MI, MC, TG1/5, ...)
     * @param int    $qtdColocacaoPremio   int_jogo.qtd_colocacao_premio (1 = número único; >1 = duque/terno/passe)
     * @param array  $palpites             palpites como digitados
     * @param float  $valor                valor digitado no app para cada palpite
     * @param bool   $rateado              true: valor dividido entre as colocações; false: valor por colocação
     * @return array{total_sorteio: float, valor_palpites: float, apostas: int, colocacoes: int}
     */
    public static function calcular(string $abreviacao, int $qtdColocacaoPremio, array $palpites,
                                    int $colocacaoInicial, int $colocacaoFinal, float $valor, bool $rateado): array
    {
        $abreviacao = strtoupper(trim($abreviacao));
        $qtdPalpites = count($palpites);

        if (in_array($abreviacao, self::BILHETINHO, true)) {
            return [
                'total_sorteio'  => round($valor * $qtdPalpites, 2),
                'valor_palpites' => round($valor, 2),
                'apostas'        => 1,
                'colocacoes'     => 1,
            ];
        }

        // Duque/terno/passe: o intervalo de colocações é a "janela" do jogo, não multiplica a aposta
        $colocacoes = $qtdColocacaoPremio > 1 ? 1 : max(1, $colocacaoFinal - $colocacaoInicial + 1);

        $valorPorPalpite = $rateado ? $valor : $valor * $colocacoes;
        $total = round($valorPorPalpite * $qtdPalpites, 2);
        $apostas = self::contarApostas($abreviacao, $palpites);

        return [
            'total_sorteio'  => $total,
            'valor_palpites' => $apostas > 0 ? round($total / ($apostas * $colocacoes), 2) : 0.0,
            'apostas'        => $apostas,
            'colocacoes'     => $colocacoes,
        ];
    }

    /**
     * Quantas apostas (linhas de mov_jb_sort_palpite) a trigger gera para os palpites.
     */
    public static function contarApostas(string $abreviacao, array $palpites): int
    {
        switch ($abreviacao) {
            case 'MI':
                return count(self::arranjos($palpites, 4));
            case 'CI':
                return count(self::arranjos($palpites, 3));
            case 'MCI':
                return count(self::arranjos($palpites, 4)) + count(self::arranjos($palpites, 3));
            case 'MC':
            case 'CD':
                return 2 * count($palpites);
            case 'MCD':
                return 3 * count($palpites);
            default:
                return count($palpites);
        }
    }

    /**
     * Sequências distintas de $tamanho dígitos em posições distintas de cada palpite
     * (mesma expansão do "select distinct" da trigger para MI/CI/MCI).
     */
    private static function arranjos(array $palpites, int $tamanho): array
    {
        $resultado = [];
        foreach ($palpites as $palpite) {
            $digitos = str_split(trim((string) $palpite));
            self::montarArranjos($digitos, $tamanho, [], '', $resultado);
        }
        return $resultado;
    }

    private static function montarArranjos(array $digitos, int $tamanho, array $usados, string $atual, array &$resultado): void
    {
        if (strlen($atual) === $tamanho) {
            $resultado[$atual] = true;
            return;
        }
        foreach ($digitos as $pos => $digito) {
            if (!isset($usados[$pos])) {
                self::montarArranjos($digitos, $tamanho, $usados + [$pos => true], $atual . $digito, $resultado);
            }
        }
    }
}
