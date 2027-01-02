<?php

use Random\Randomizer;

/** Roleta, Bicho Gráfico e Mega Raspadinha: saem bichos diferentes dos 25, e ganha quem tiver todos os escolhidos entre eles. */
final class JogoBichos implements JogoImediato
{
    public const BICHOS = 25;

    public function entrada(mixed $entrada, array $regra): array
    {
        $max = $regra['escolhas_max'];
        $mensagem = $max === 1 ? 'Escolha um bicho.' : "Escolha de 1 a {$max} bichos diferentes.";
        return ['bichos' => Jogos::escolhas(is_array($entrada) ? $entrada['bichos'] ?? null : null, 1, $max, self::BICHOS, $mensagem)];
    }

    public function sortear(Randomizer $acaso, array $entrada, array $regra, int $retorno): array
    {
        return ['bichos' => array_slice($acaso->shuffleArray(range(1, self::BICHOS)), 0, $regra['sorteados'])];
    }

    public function multiplicador(array $entrada, array $segredo, array $regra, int $retorno): int
    {
        return array_diff($entrada['bichos'], $segredo['bichos']) === [] ? $this->exposicao($entrada, $regra, $retorno) : 0;
    }

    public function exposicao(array $entrada, array $regra, int $retorno): int
    {
        return $this->opcoes($regra, $retorno)[count($entrada['bichos']) - 1]['multiplicador'];
    }

    public function opcoes(array $regra, int $retorno): array
    {
        $total = Jogos::combinacoes(self::BICHOS, $regra['sorteados']);
        return array_map(function (int $n) use ($regra, $retorno, $total): array {
            $casos = Jogos::combinacoes(self::BICHOS - $n, $regra['sorteados'] - $n);
            return ['id' => (string) $n, 'nome' => $n === 1 ? '1 bicho' : "{$n} bichos", 'casos' => $casos, 'total' => $total, 'multiplicador' => Jogos::multiplicador($retorno, $casos, $total)];
        }, range(1, $regra['escolhas_max']));
    }

    public function unidades(array $entrada): int
    {
        return 1;
    }

    public function conferir(array $regra, int $retorno): void
    {
        $sorteados = Jogos::inteiro($regra, 'sorteados', 1, self::BICHOS - 1, 'Bichos que saem');
        Jogos::inteiro($regra, 'escolhas_max', 1, min(5, $sorteados), 'Máximo de bichos escolhidos');
        Jogos::exigirGanho($this, $regra, $retorno);
    }

    public function frase(array $regra): string
    {
        if ($regra['sorteados'] === 1) {
            return 'Escolha um bicho e gire: ganha se a roleta parar nele.';
        }
        $escolha = $regra['escolhas_max'] === 1 ? 'Escolha um bicho: ganha se ele estiver' : "Escolha de 1 a {$regra['escolhas_max']} bichos: ganha se todos estiverem";
        return "{$escolha} entre os {$regra['sorteados']} que saem.";
    }
}
