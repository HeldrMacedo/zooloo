<?php

/**
 * Valor em reais guardado como centavos inteiros. Imutável.
 *
 * O banco guarda numeric(15,2), que é exato, e o PDO devolve string: nunca passe por float para
 * somar, comparar ou arredondar. Arredonda half-up (longe do zero), igual ao ROUND do PostgreSQL.
 * Conta com fração de centavo (valor rateado) usa bcmath e arredonda uma vez no fim.
 * Decisão: docs/design-docs/adr/ADR-001-dinheiro-numeric-no-banco-dinheiro-no-php.md.
 */
final class Dinheiro
{
    // Casas decimais das contas intermediárias em bcmath.
    private const ESCALA = 10;

    private int $centavos;

    private function __construct(int $centavos)
    {
        $this->centavos = $centavos;
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function deCentavos(int $centavos): self
    {
        return new self($centavos);
    }

    /** Reais (string do PDO, int ou float) arredondados ao centavo. `null`/`''` (LEFT JOIN) = zero. */
    public static function de($reais): self
    {
        if ($reais === null || $reais === '') return self::zero();
        return new self(self::arredondar(bcmul(self::decimal($reais), '100', self::ESCALA)));
    }

    /** Entrada do usuário: `null` se não for número ou tiver fração de centavo. */
    public static function exato($reais): ?self
    {
        try {
            $centavos = bcmul(self::decimal($reais), '100', self::ESCALA);
        } catch (InvalidArgumentException $e) {
            return null;
        }
        $inteiro = bcadd($centavos, '0', 0);
        return bccomp($centavos, $inteiro, self::ESCALA) === 0 ? new self((int) $inteiro) : null;
    }

    /** Valor unitário (pode ter fração de centavo) vezes fator, arredondado só no fim. */
    public static function produto($valorUnitario, $fator): self
    {
        $reais = bcmul(self::decimal($valorUnitario), self::decimal($fator), self::ESCALA);
        return new self(self::arredondar(bcmul($reais, '100', self::ESCALA)));
    }

    /** @param iterable<self> $valores */
    public static function soma(iterable $valores): self
    {
        $centavos = 0;
        foreach ($valores as $v) $centavos += $v->centavos;
        return new self($centavos);
    }

    public function somar(self $outro): self
    {
        return new self($this->centavos + $outro->centavos);
    }

    public function subtrair(self $outro): self
    {
        return new self($this->centavos - $outro->centavos);
    }

    public function divididoPor(int $partes): self
    {
        if ($partes <= 0) throw new InvalidArgumentException('Divisão de dinheiro por zero ou negativo');
        return new self(self::arredondar(bcdiv((string) $this->centavos, (string) $partes, self::ESCALA)));
    }

    /**
     * Valor de cada uma de $partes iguais, em reais, com fração de centavo (10 casas): só para
     * resposta; multiplicado por $partes e arredondado volta a este total.
     */
    public function fracaoPorParte(int $partes): float
    {
        if ($partes <= 0) throw new InvalidArgumentException('Divisão de dinheiro por zero ou negativo');
        return (float) bcdiv((string) $this->centavos, (string) (100 * $partes), self::ESCALA);
    }

    /** Valor unitário gravado, que pode ter fração de centavo (não arredonda): só para resposta. */
    public static function unitarioParaFloat($reais): float
    {
        return (float) self::decimal($reais);
    }

    public function centavos(): int
    {
        return $this->centavos;
    }

    /** Só na borda (JSON). Nunca faça conta com o retorno. */
    public function paraFloat(): float
    {
        return $this->centavos / 100;
    }

    public function paraBanco(): string
    {
        return $this->sinal() . intdiv(abs($this->centavos), 100) . '.' . $this->fracao();
    }

    public function formatar(): string
    {
        return 'R$ ' . $this->sinal() . number_format(intdiv(abs($this->centavos), 100), 0, ',', '.') . ',' . $this->fracao();
    }

    public function comparar(self $outro): int
    {
        return $this->centavos <=> $outro->centavos;
    }

    public function maiorQue(self $outro): bool
    {
        return $this->centavos > $outro->centavos;
    }

    public function ehPositivo(): bool
    {
        return $this->centavos > 0;
    }

    public function ehZero(): bool
    {
        return $this->centavos === 0;
    }

    private function sinal(): string
    {
        return $this->centavos < 0 ? '-' : '';
    }

    private function fracao(): string
    {
        return str_pad((string) (abs($this->centavos) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Centavos com casas decimais (string bcmath) para int, half-up longe do zero. */
    private static function arredondar(string $centavos): int
    {
        // bcadd com escala 0 trunca em direção ao zero.
        return (int) bcadd($centavos, $centavos[0] === '-' ? '-0.5' : '0.5', 0);
    }

    /** Número em string decimal que o bcmath aceita. */
    private static function decimal($v): string
    {
        if (is_int($v)) return (string) $v;
        if (is_float($v) && is_finite($v)) return sprintf('%.' . self::ESCALA . 'F', $v);
        if (is_string($v)) {
            $s = trim($v);
            if (preg_match('/^[+-]?\d+(\.\d+)?$/', $s)) return ltrim($s, '+');
            // ".5", "1e3": formatos que o bcmath não lê
            if (is_numeric($s)) return self::decimal((float) $s);
        }
        throw new InvalidArgumentException('Valor monetário inválido: ' . var_export($v, true));
    }
}
