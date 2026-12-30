<?php

use Adianti\Database\TTransaction;

/** Transação na conexão do site. Exceção desfaz tudo e segue para quem chamou. */
class SiteBanco
{
    /**
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
    public static function transacao(callable $fn)
    {
        try {
            TTransaction::open('site');
            $resultado = $fn(TTransaction::get());
            TTransaction::close();
            return $resultado;
        } catch (Throwable $e) {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * @param array<mixed> $parametros
     */
    public static function rodar(PDO $c, string $sql, array $parametros = []): PDOStatement
    {
        $comando = $c->prepare($sql);
        $comando->execute($parametros);
        return $comando;
    }

    /**
     * @param array<mixed> $parametros
     * @return array<string, mixed>|null
     */
    public static function linha(PDO $c, string $sql, array $parametros = []): ?array
    {
        return self::rodar($c, $sql, $parametros)->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
