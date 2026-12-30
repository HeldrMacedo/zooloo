<?php

/** Código de 6 dígitos enviado por e-mail. Um por pessoa e finalidade; o de uma finalidade não serve na outra. */
class SiteCodigo
{
    public const CONFIRMAR = 'confirmar';
    public const SENHA = 'senha';
    public const MINUTOS = 15;
    public const TENTATIVAS = 5;
    public const REENVIO_SEGUNDOS = 60;

    /** Cria o código, no lugar do anterior. Nulo quando o último tem menos de 60 segundos. */
    public static function criar(PDO $c, int $usuarioId, string $finalidade): ?string
    {
        $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $gravou = SiteBanco::linha(
            $c,
            'INSERT INTO codigo_email AS e (usuario_id, finalidade, hash, expira_em) VALUES (?, ?, ?, now() + make_interval(mins => ?))
             ON CONFLICT (usuario_id, finalidade) DO UPDATE
                SET hash = EXCLUDED.hash, expira_em = EXCLUDED.expira_em, criado_em = now(), tentativas = 0
              WHERE e.criado_em <= now() - make_interval(secs => ?)
             RETURNING 1',
            [$usuarioId, $finalidade, self::hash($usuarioId, $finalidade, $codigo), self::MINUTOS, self::REENVIO_SEGUNDOS]
        );
        return $gravou === null ? null : $codigo;
    }

    /**
     * Confere e gasta o código. O erro só conta se a transação for confirmada: quem chama não pode lançar exceção
     * dentro dela ao receber `false`.
     */
    public static function usar(PDO $c, int $usuarioId, string $finalidade, string $codigo): bool
    {
        $linha = SiteBanco::linha(
            $c,
            'UPDATE codigo_email SET tentativas = tentativas + 1
              WHERE usuario_id = ? AND finalidade = ? AND expira_em > now() AND tentativas < ? RETURNING hash',
            [$usuarioId, $finalidade, self::TENTATIVAS]
        );
        if ($linha === null || !hash_equals($linha['hash'], self::hash($usuarioId, $finalidade, $codigo))) {
            return false;
        }
        self::invalidar($c, $usuarioId, $finalidade);
        return true;
    }

    /** Esgota o código em vez de apagar a linha, que guarda o intervalo de reenvio. */
    public static function invalidar(PDO $c, int $usuarioId, string $finalidade): void
    {
        SiteBanco::rodar($c, 'UPDATE codigo_email SET tentativas = ? WHERE usuario_id = ? AND finalidade = ?', [self::TENTATIVAS, $usuarioId, $finalidade]);
    }

    /** Com chave: 6 dígitos em hash simples se descobrem em um instante por quem ler o banco. */
    private static function hash(int $usuarioId, string $finalidade, string $codigo): string
    {
        return hash_hmac('sha256', "{$usuarioId}:{$finalidade}:{$codigo}", SiteToken::segredo());
    }
}
