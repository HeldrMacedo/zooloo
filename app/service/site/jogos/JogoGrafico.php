<?php

use Random\Randomizer;

/**
 * Regra pura de um jogo gráfico: sem banco, sem relógio e sem saldo. Multiplicador em centésimos (2375 = 23,75x) e retorno em
 * centésimos de por cento (9500 = 95%), sempre inteiros: a conta é exata.
 */
interface JogoGrafico
{
    /**
     * Confere a escolha da pessoa e a devolve na forma gravada.
     *
     * @param array<string, mixed> $regra
     * @return array<string, mixed>
     */
    public function entrada(mixed $entrada, array $regra): array;

    /**
     * O sorteio inteiro, de uma vez, antes de qualquer resposta.
     *
     * @param array<string, mixed> $entrada
     * @param array<string, mixed> $regra
     * @return array<string, mixed>
     */
    public function sortear(Randomizer $acaso, array $entrada, array $regra, int $retorno): array;

    /**
     * Chance (`casos` em `total`) e multiplicador de cada opção, para mostrar e para conferir.
     *
     * @param array<string, mixed> $regra
     * @return list<array{id: string, nome: string, casos: int, total: int, multiplicador: int}>
     */
    public function opcoes(array $regra, int $retorno): array;

    /**
     * Maior multiplicador de uma das `unidades` da aposta sem o teto poder pará-la antes: limita o valor apostado.
     *
     * @param array<string, mixed> $entrada
     * @param array<string, mixed> $regra
     */
    public function exposicao(array $entrada, array $regra, int $retorno): int;

    /**
     * Em quantas partes iguais a aposta se divide. O prêmio é aposta × multiplicador ÷ partes, arredondado uma vez só, no fim.
     *
     * @param array<string, mixed> $entrada
     */
    public function unidades(array $entrada): int;

    /** Recusa configuração impossível. @param array<string, mixed> $regra */
    public function conferir(array $regra, int $retorno): void;

    /** A regra em uma frase, para o catálogo. @param array<string, mixed> $regra */
    public function frase(array $regra): string;
}
