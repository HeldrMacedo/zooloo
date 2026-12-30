<?php

/**
 * Limite de tentativas do site, no banco. O endereço é sempre `REMOTE_ADDR`: o `X-Forwarded-For` é escrito por quem
 * chama (B74). Se um dia houver proxy na frente, o endereço dele precisa entrar em lista explícita.
 */
class SiteLimite
{
    public static function endereco(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    /** Conta uma tentativa, em transação própria para valer mesmo que o resto falhe. Acima do máximo, recusa com 429. */
    public static function consumir(string $acao, string $chave, int $maximo, int $segundos): void
    {
        $contagem = SiteBanco::transacao(function (PDO $c) use ($acao, $chave, $segundos): int {
            if (random_int(1, 100) === 1) {
                $c->exec("DELETE FROM tentativa WHERE expira_em < now() - interval '1 day'");
            }
            return (int) SiteBanco::rodar(
                $c,
                "INSERT INTO tentativa AS t (chave, contagem, expira_em) VALUES (?, 1, now() + make_interval(secs => ?))
                 ON CONFLICT (chave) DO UPDATE SET
                    contagem = CASE WHEN t.expira_em <= now() THEN 1 ELSE t.contagem + 1 END,
                    expira_em = CASE WHEN t.expira_em <= now() THEN EXCLUDED.expira_em ELSE t.expira_em END
                 RETURNING contagem",
                [self::hash($acao, $chave), $segundos]
            )->fetchColumn();
        });
        if ($contagem > $maximo) {
            throw new BusinessException('Muitas tentativas. Aguarde alguns minutos e tente de novo.', 429);
        }
    }

    public static function zerar(PDO $c, string $acao, string $chave): void
    {
        SiteBanco::rodar($c, 'DELETE FROM tentativa WHERE chave = ?', [self::hash($acao, $chave)]);
    }

    private static function hash(string $acao, string $chave): string
    {
        return hash('sha256', "{$acao}:{$chave}");
    }
}
