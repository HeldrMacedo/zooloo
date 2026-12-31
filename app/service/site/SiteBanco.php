<?php

use Adianti\Database\TTransaction;

/** Transação na conexão do site ou na do painel. Exceção desfaz tudo e segue para quem chamou. */
class SiteBanco
{
    /**
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
    public static function transacao(callable $fn)
    {
        return self::em('site', $fn);
    }

    /**
     * Pela conexão do painel, dona das tabelas: alcança o que o papel do site não pode mudar (parâmetro, bloqueio, ajuste e
     * auditoria do operador). Só para o que confere o perfil com `OperadorSite::exigir` ou roda como
     * tarefa agendada (`SiteSaude::vigiar`).
     *
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
    public static function painel(callable $fn)
    {
        return self::em('permission', function (PDO $c) use ($fn) {
            $c->exec('SET LOCAL search_path TO site, public');
            return $fn($c);
        });
    }

    /**
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
    private static function em(string $conexao, callable $fn)
    {
        try {
            TTransaction::open($conexao);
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
