<?php

/** Registro do que aconteceu com a conta. Nunca recebe senha, código, token nem dado pessoal no detalhe. */
class SiteAuditoria
{
    public static function registrar(PDO $c, ?int $usuarioId, string $evento, ?string $detalhe = null): void
    {
        SiteBanco::rodar(
            $c,
            'INSERT INTO auditoria (usuario_id, evento, detalhe, endereco) VALUES (?, ?, ?, ?)',
            [$usuarioId, $evento, $detalhe, SiteLimite::endereco() ?: null]
        );
    }

    /** Descrição de erro para o log. Mensagem do banco traz valores das linhas: fica só o código e o lugar. */
    public static function resumir(Throwable $e): string
    {
        $mensagem = $e instanceof PDOException ? 'SQLSTATE ' . $e->getCode() : $e->getMessage();
        $limpa = preg_replace(['/\S+@\S+/', '/\d{6,}/'], ['<e-mail>', '<número>'], mb_scrub($mensagem, 'UTF-8'));
        return get_class($e) . ": {$limpa} em " . basename($e->getFile()) . ':' . $e->getLine();
    }
}
