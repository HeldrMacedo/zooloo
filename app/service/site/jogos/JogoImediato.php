<?php

/** Jogo que começa e termina na mesma chamada. */
interface JogoImediato extends JogoGrafico
{
    /**
     * Zero: não ganhou.
     *
     * @param array<string, mixed> $entrada
     * @param array<string, mixed> $segredo
     * @param array<string, mixed> $regra
     */
    public function multiplicador(array $entrada, array $segredo, array $regra, int $retorno): int;
}
