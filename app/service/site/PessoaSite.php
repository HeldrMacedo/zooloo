<?php

/** O que o painel faz com a conta de uma pessoa do site. Não entra na conta nem vê senha, código ou token. */
class PessoaSite
{
    public static function bloquear(int $usuarioId, string $motivo): void
    {
        self::mudar($usuarioId, 'bloqueou', $motivo, function (PDO $c, array $u) use ($usuarioId): void {
            if ($u['bloqueado_em'] !== null) {
                throw new BusinessException('Esta conta já está bloqueada.');
            }
            SiteBanco::rodar($c, 'UPDATE usuario SET bloqueado_em = now() WHERE usuario_id = ?', [$usuarioId]);
            SiteToken::revogarTodos($c, $usuarioId);
        });
    }

    public static function desbloquear(int $usuarioId, string $motivo): void
    {
        self::mudar($usuarioId, 'desbloqueou', $motivo, function (PDO $c, array $u) use ($usuarioId): void {
            if ($u['bloqueado_em'] === null) {
                throw new BusinessException('Esta conta não está bloqueada.');
            }
            SiteBanco::rodar($c, 'UPDATE usuario SET bloqueado_em = NULL WHERE usuario_id = ?', [$usuarioId]);
        });
    }

    public static function encerrarSessoes(int $usuarioId, string $motivo): void
    {
        self::mudar($usuarioId, 'encerrou_sessoes', $motivo, fn (PDO $c) => SiteToken::revogarTodos($c, $usuarioId));
    }

    /** Só o código que confirma o e-mail. O de trocar a senha é pedido pela própria pessoa. */
    public static function reenviarCodigo(int $usuarioId): void
    {
        OperadorSite::exigir();
        [$email, $codigo] = SiteBanco::painel(function (PDO $c) use ($usuarioId): array {
            $u = self::travar($c, $usuarioId);
            if ($u['confirmado_em'] !== null) {
                throw new BusinessException('Esta pessoa já confirmou o e-mail.');
            }
            if ($u['bloqueado_em'] !== null) {
                throw new BusinessException('Esta conta está bloqueada.');
            }
            $codigo = SiteCodigo::criar($c, $usuarioId, SiteCodigo::CONFIRMAR)
                ?? throw new BusinessException('O último código saiu há menos de um minuto. Aguarde e tente de novo.');
            OperadorSite::registrar($c, 'reenviou_codigo', $usuarioId);
            return [$u['email'], $codigo];
        });
        SiteEmail::enviarCodigo($usuarioId, $email, SiteCodigo::CONFIRMAR, $codigo);
        SiteEmail::enviarPendentes();
    }

    /**
     * Filtro da lista: usuário e nome por parte; e-mail, telefone e número da conta por inteiro.
     *
     * @return array{string, array<string, string>} condição sobre `u` e parâmetros
     */
    public static function filtro(string $busca): array
    {
        $busca = trim($busca);
        if ($busca === '') {
            return ['true', []];
        }
        $digitos = (string) preg_replace('/\D/', '', $busca);
        return [
            "(strpos(lower(u.login), lower(:busca)) > 0 OR strpos(lower(u.nome), lower(:busca)) > 0 OR lower(u.email) = lower(:busca)
              OR u.usuario_id::text = :busca OR u.telefone = :digitos)",
            ['busca' => $busca, 'digitos' => $digitos],
        ];
    }

    public static function mascararTelefone(?string $telefone): string
    {
        return $telefone === null ? '' : '(' . substr($telefone, 0, 2) . ') *****-' . substr($telefone, -4);
    }

    /** Situação de uma linha de `usuario`, da que mais limita para a que menos limita. */
    public const SITUACAO_SQL = "CASE WHEN u.excluido_em IS NOT NULL THEN 'excluida' WHEN u.bloqueado_em IS NOT NULL THEN 'bloqueada'
        WHEN u.confirmado_em IS NULL THEN 'a_confirmar' WHEN u.pausado_ate > now() THEN 'pausada' ELSE 'ativa' END";
    public const SITUACOES = ['ativa' => 'Ativa', 'a_confirmar' => 'Falta confirmar o e-mail', 'pausada' => 'Em pausa', 'bloqueada' => 'Bloqueada', 'excluida' => 'Excluída'];

    /** @param callable(PDO, array<string, mixed>): void $fn */
    private static function mudar(int $usuarioId, string $evento, string $motivo, callable $fn): void
    {
        OperadorSite::exigir();
        $motivo = OperadorSite::texto($motivo, 300, 'Informe o motivo.');
        SiteBanco::painel(function (PDO $c) use ($usuarioId, $evento, $motivo, $fn): void {
            $fn($c, self::travar($c, $usuarioId));
            OperadorSite::registrar($c, $evento, $usuarioId, null, null, null, $motivo);
        });
    }

    /** @return array<string, mixed> */
    private static function travar(PDO $c, int $usuarioId): array
    {
        $u = SiteConta::travar($c, $usuarioId);
        return $u === null || $u['excluido_em'] !== null ? throw new BusinessException('Conta não encontrada ou excluída.') : $u;
    }
}
