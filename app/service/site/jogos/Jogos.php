<?php

/** Os sete jogos gráficos e as contas que eles dividem. */
final class Jogos
{
    public const NOMES = [
        'roleta' => 'Roleta', 'raspadinha' => 'Raspadinha', 'mega' => 'Mega Raspadinha', 'cartas' => 'Jogo das Cartas',
        'grafico' => 'Bicho Gráfico', 'minado' => 'Bicho Minado', 'foguetinho' => 'Foguetinho',
    ];

    public static function de(mixed $jogo): JogoGrafico
    {
        return match ($jogo) {
            'roleta', 'mega', 'grafico' => new JogoBichos(),
            'raspadinha' => new JogoRaspadinha(),
            'cartas' => new JogoCartas(),
            'minado' => new JogoMinado(),
            'foguetinho' => new JogoFoguetinho(),
            default => throw new BusinessException('Jogo não encontrado.'),
        };
    }

    /** Retorno ÷ chance, para baixo na segunda casa. */
    public static function multiplicador(int $retorno, int $casos, int $total): int
    {
        return intdiv($retorno * $total, 100 * $casos);
    }

    /** Quantas combinações de $n elementos em grupos de $k. */
    public static function combinacoes(int $n, int $k): int
    {
        if ($k < 0 || $k > $n) {
            return 0;
        }
        $total = 1;
        for ($i = 1; $i <= $k; $i++) {
            $total = intdiv($total * ($n - $k + $i), $i); // a cada passo é uma combinação: a divisão é exata
        }
        return $total;
    }

    /**
     * Lista de inteiros sem repetição, em ordem, dentro da faixa.
     *
     * @return list<int>
     */
    public static function escolhas(mixed $lista, int $minimo, int $maximo, int $ate, string $mensagem): array
    {
        $certa = is_array($lista) && array_is_list($lista) && count($lista) >= $minimo && count($lista) <= $maximo
            && array_filter($lista, fn ($n) => !is_int($n) || $n < 1 || $n > $ate) === [] && count(array_unique($lista)) === count($lista);
        if (!$certa) {
            throw new BusinessException($mensagem);
        }
        sort($lista);
        return $lista;
    }

    /** @param array<string, mixed> $regra */
    public static function inteiro(array $regra, string $campo, int $minimo, int $maximo, string $rotulo): int
    {
        $valor = $regra[$campo] ?? null;
        return is_int($valor) && $valor >= $minimo && $valor <= $maximo ? $valor : throw new BusinessException("{$rotulo}: informe de {$minimo} a {$maximo}.");
    }

    /** Cada opção premiada tem de pagar mais que a aposta. @param array<string, mixed> $regra */
    public static function exigirGanho(JogoGrafico $jogo, array $regra, int $retorno): void
    {
        foreach ($jogo->opcoes($regra, $retorno) as $o) {
            if ($o['multiplicador'] <= 100) {
                throw new BusinessException("Com este retorno, \"{$o['nome']}\" pagaria " . self::vezes($o['multiplicador']) . ', e não mais que a aposta. Mude o retorno ou a regra.');
            }
        }
    }

    public static function vezes(int $multiplicador): string
    {
        return number_format($multiplicador / 100, 2, ',', '.') . 'x';
    }
}
