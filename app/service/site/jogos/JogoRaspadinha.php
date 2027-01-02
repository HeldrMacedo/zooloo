<?php

use Random\Randomizer;

/**
 * Nove casas; três bichos iguais dão o prêmio daquele bicho. A tabela guarda o prêmio e o peso de cada um (em milionésimos), e o
 * retorno ajusta as chances na mesma proporção: mudar o retorno não muda prêmio.
 */
final class JogoRaspadinha implements JogoImediato
{
    public const CASAS = 9;
    public const PREMIOS_MAX = 8;
    private const TOTAL = 1_000_000_000;

    public function entrada(mixed $entrada, array $regra): array
    {
        return [];
    }

    public function sortear(Randomizer $acaso, array $entrada, array $regra, int $retorno): array
    {
        $ponto = $acaso->getInt(1, self::TOTAL);
        $premiado = null;
        foreach ($this->opcoes($regra, $retorno) as $o) {
            if ($ponto <= $o['casos']) {
                $premiado = (int) $o['id'];
                break;
            }
            $ponto -= $o['casos'];
        }
        // O resto sai de dois de cada bicho: nunca forma outro trio, e quase ganhar é só acaso.
        $outros = array_diff(range(1, JogoBichos::BICHOS), [$premiado]);
        $iguais = $premiado === null ? [] : [$premiado, $premiado, $premiado];
        $resto = array_slice($acaso->shuffleArray([...$outros, ...$outros]), 0, self::CASAS - count($iguais));
        return ['casas' => $acaso->shuffleArray([...$iguais, ...$resto]), 'bicho' => $premiado];
    }

    public function multiplicador(array $entrada, array $segredo, array $regra, int $retorno): int
    {
        return array_column($regra['premios'], 'multiplicador', 'bicho')[$segredo['bicho'] ?? 0] ?? 0;
    }

    public function exposicao(array $entrada, array $regra, int $retorno): int
    {
        return max(array_column($regra['premios'], 'multiplicador'));
    }

    public function opcoes(array $regra, int $retorno): array
    {
        $base = array_sum(array_map(fn (array $p) => $p['multiplicador'] * $p['chance'], $regra['premios']));
        return array_map(fn (array $p) => [
            'id' => (string) $p['bicho'], 'nome' => 'Prêmio de ' . Jogos::vezes($p['multiplicador']),
            'casos' => intdiv($p['chance'] * $retorno * 10_000_000, $base), 'total' => self::TOTAL, 'multiplicador' => $p['multiplicador'],
        ], $regra['premios']);
    }

    public function unidades(array $entrada): int
    {
        return 1;
    }

    public function conferir(array $regra, int $retorno): void
    {
        $valores = $regra['valores'] ?? null;
        if (!is_array($valores) || $valores === [] || count($valores) > 6 || array_filter($valores, fn ($v) => !is_int($v) || $v < 10) !== [] || count(array_unique($valores)) !== count($valores)) {
            throw new BusinessException('Valores da cartela: informe de 1 a 6 valores diferentes, a partir de R$ 0,10.');
        }
        $premios = $regra['premios'] ?? null;
        if (!is_array($premios) || $premios === [] || count($premios) > self::PREMIOS_MAX) {
            throw new BusinessException('Prêmios: informe de 1 a ' . self::PREMIOS_MAX . '.');
        }
        foreach ($premios as $p) {
            Jogos::inteiro($p, 'bicho', 1, JogoBichos::BICHOS, 'Bicho do prêmio');
            if (!is_int($p['multiplicador'] ?? null) || $p['multiplicador'] <= 100 || $p['multiplicador'] > 10_000_000) {
                throw new BusinessException('Prêmio: pague mais que 1 vez e até 100.000 vezes a aposta.');
            }
            if (!is_int($p['chance'] ?? null) || $p['chance'] < 1 || $p['chance'] > 1_000_000) {
                throw new BusinessException('Chance do prêmio: informe de 0,0001% a 100%.');
            }
        }
        if (count(array_unique(array_column($premios, 'bicho'))) !== count($premios)) {
            throw new BusinessException('Cada prêmio precisa de um bicho diferente.');
        }
        $opcoes = $this->opcoes($regra, $retorno);
        if (min(array_column($opcoes, 'casos')) < 1 || array_sum(array_column($opcoes, 'casos')) > self::TOTAL) {
            throw new BusinessException('Com este retorno, as chances não fecham: aumente os prêmios ou diminua as chances.');
        }
    }

    public function frase(array $regra): string
    {
        return 'Raspe as 9 casas: três bichos iguais dão o prêmio daquele bicho.';
    }
}
