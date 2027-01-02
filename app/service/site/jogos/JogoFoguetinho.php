<?php

use Random\Randomizer;

/**
 * O foguete sobe e explode num ponto sorteado antes. Parar paga o multiplicador daquela hora, pelo relógio do servidor. A chance de
 * chegar a m é retorno ÷ m, para qualquer m: a hora de parar, a parada automática e o teto não mudam o retorno.
 */
final class JogoFoguetinho implements JogoEmPassos
{
    /** Menor parada que paga mais que a aposta. */
    public const MINIMO = 101;
    private const TOTAL = 1_000_000_000;
    /** Alvos mostrados no catálogo. */
    private const ALVOS = [150, 200, 300, 500, 1000, 5000];

    public function entrada(mixed $entrada, array $regra): array
    {
        $alvo = is_array($entrada) ? $entrada['parada'] ?? null : null;
        if ($alvo !== null && (!is_int($alvo) || $alvo < self::MINIMO || $alvo > 100_000_000)) {
            throw new BusinessException('Parada automática: informe a partir de 1,01x, ou deixe em branco.');
        }
        return ['parada' => $alvo];
    }

    public function sortear(Randomizer $acaso, array $entrada, array $regra, int $retorno): array
    {
        return ['explosao' => Jogos::multiplicador($retorno, $acaso->getInt(1, self::TOTAL), self::TOTAL)];
    }

    public function situacao(array $entrada, array $segredo, array $passos, array $regra, int $retorno, int $limite, int $ms): array
    {
        $atual = self::valor($passos['parou_ms'] ?? $ms, $regra);
        $alvo = min($entrada['parada'] ?? $limite, $limite);
        if (min($atual, $alvo) > $segredo['explosao']) {
            return ['encerrada' => true, 'multiplicador' => 0];
        }
        return ['encerrada' => $atual >= $alvo || isset($passos['parou_ms']), 'multiplicador' => min($atual, $alvo)];
    }

    public function andamento(array $entrada, array $passos, array $regra, int $retorno, int $ms): array
    {
        return ['decorrido_ms' => $ms, 'dobra_ms' => $regra['dobra_ms'], 'multiplicador' => self::valor($ms, $regra) / 100];
    }

    /** O teto para o foguete antes de passar dele: qualquer aposta que ele cubra em 1,01x serve. */
    public function exposicao(array $entrada, array $regra, int $retorno): int
    {
        return self::MINIMO;
    }

    public function opcoes(array $regra, int $retorno): array
    {
        return array_map(fn (int $m) => [
            'id' => (string) $m, 'nome' => 'Parar em ' . Jogos::vezes($m), 'casos' => intdiv($retorno * self::TOTAL, 100 * $m), 'total' => self::TOTAL, 'multiplicador' => $m,
        ], self::ALVOS);
    }

    public function unidades(array $entrada): int
    {
        return 1;
    }

    public function conferir(array $regra, int $retorno): void
    {
        Jogos::inteiro($regra, 'dobra_ms', 2000, 60000, 'Tempo para dobrar, em milésimos de segundo');
    }

    public function frase(array $regra): string
    {
        return 'Pare antes de o foguete explodir: quanto mais sobe, maior o prêmio.';
    }

    /** Multiplicador depois de $ms, dobrando a cada `dobra_ms`. @param array<string, mixed> $regra */
    public static function valor(int $ms, array $regra): int
    {
        return (int) min(1e12, floor(100 * 2 ** (max(0, $ms) / $regra['dobra_ms'])));
    }
}
