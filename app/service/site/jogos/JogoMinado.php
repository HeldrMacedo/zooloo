<?php

use Random\Randomizer;

/** 25 casas, com as bombas que a pessoa escolheu. Cada casa livre aumenta o multiplicador; parar paga, bomba perde. */
final class JogoMinado implements JogoEmPassos
{
    public const CASAS = 25;

    public function entrada(mixed $entrada, array $regra): array
    {
        $bombas = is_array($entrada) ? $entrada['bombas'] ?? null : null;
        if (!is_int($bombas) || $bombas < $regra['bombas_min'] || $bombas > $regra['bombas_max']) {
            throw new BusinessException("Escolha de {$regra['bombas_min']} a {$regra['bombas_max']} bombas.");
        }
        return ['bombas' => $bombas];
    }

    public function sortear(Randomizer $acaso, array $entrada, array $regra, int $retorno): array
    {
        $bombas = array_slice($acaso->shuffleArray(range(1, self::CASAS)), 0, $entrada['bombas']);
        sort($bombas);
        return ['bombas' => $bombas];
    }

    public function situacao(array $entrada, array $segredo, array $passos, array $regra, int $retorno, int $limite, int $ms): array
    {
        $casas = $passos['casas'] ?? [];
        if (array_intersect($casas, $segredo['bombas']) !== []) {
            return ['encerrada' => true, 'multiplicador' => 0];
        }
        $abertas = count($casas);
        $atual = $abertas === 0 ? 0 : self::valor($entrada['bombas'], $abertas, $retorno);
        $acabou = $abertas === self::CASAS - $entrada['bombas'] || self::valor($entrada['bombas'], $abertas + 1, $retorno) > $limite;
        return ['encerrada' => $abertas > 0 && ($acabou || ($passos['parou'] ?? false)), 'multiplicador' => $atual];
    }

    public function andamento(array $entrada, array $passos, array $regra, int $retorno, int $ms): array
    {
        $abertas = count($passos['casas'] ?? []);
        $livres = self::CASAS - $entrada['bombas'] - $abertas;
        return [
            'multiplicador' => $abertas === 0 ? 0 : self::valor($entrada['bombas'], $abertas, $retorno) / 100,
            'proximo' => ['multiplicador' => self::valor($entrada['bombas'], $abertas + 1, $retorno) / 100, 'chance' => $livres / (self::CASAS - $abertas) * 100],
        ];
    }

    public function exposicao(array $entrada, array $regra, int $retorno): int
    {
        return self::valor($entrada['bombas'], 1, $retorno);
    }

    /** A primeira casa de cada quantidade de bombas; as seguintes vão na rodada. */
    public function opcoes(array $regra, int $retorno): array
    {
        return array_map(fn (int $b) => [
            'id' => (string) $b, 'nome' => "{$b} bombas, 1 casa", 'casos' => self::CASAS - $b, 'total' => self::CASAS, 'multiplicador' => self::valor($b, 1, $retorno),
        ], range($regra['bombas_min'], $regra['bombas_max']));
    }

    public function unidades(array $entrada): int
    {
        return 1;
    }

    public function conferir(array $regra, int $retorno): void
    {
        $min = Jogos::inteiro($regra, 'bombas_min', 1, self::CASAS - 1, 'Mínimo de bombas');
        Jogos::inteiro($regra, 'bombas_max', $min, self::CASAS - 1, 'Máximo de bombas');
        Jogos::exigirGanho($this, $regra, $retorno);
    }

    public function frase(array $regra): string
    {
        return 'Abra as casas sem achar bomba e pare quando quiser: cada casa livre aumenta o prêmio.';
    }

    /** Multiplicador com $abertas casas livres. */
    public static function valor(int $bombas, int $abertas, int $retorno): int
    {
        return Jogos::multiplicador($retorno, Jogos::combinacoes(self::CASAS - $bombas, $abertas), Jogos::combinacoes(self::CASAS, $abertas));
    }
}
