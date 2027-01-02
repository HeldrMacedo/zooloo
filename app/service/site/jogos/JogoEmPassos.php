<?php

/** Jogo que fica aberto até a pessoa parar, perder ou chegar ao limite. */
interface JogoEmPassos extends JogoGrafico
{
    /**
     * Situação a partir só do que está gravado e do tempo: a mesma rodada dá sempre a mesma resposta.
     *
     * @param array<string, mixed> $entrada
     * @param array<string, mixed> $segredo
     * @param array<string, mixed> $passos
     * @param array<string, mixed> $regra
     * @param int $limite multiplicador em que o teto de prêmio encerra a rodada
     * @param int $ms desde o início
     * @return array{encerrada: bool, multiplicador: int}
     */
    public function situacao(array $entrada, array $segredo, array $passos, array $regra, int $retorno, int $limite, int $ms): array;

    /**
     * O que a tela pode saber com a rodada aberta. Nunca o sorteio.
     *
     * @param array<string, mixed> $entrada
     * @param array<string, mixed> $passos
     * @param array<string, mixed> $regra
     * @return array<string, mixed>
     */
    public function andamento(array $entrada, array $passos, array $regra, int $retorno, int $ms): array;
}
