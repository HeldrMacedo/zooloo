<?php

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Sessão do site (ADR-002 do site-zooloo). Acesso: JWT de 15 minutos com segredo próprio e `aud = site`. Refresh:
 * valor aleatório de 30 dias, guardado só como hash, trocado a cada renovação. Refresh já trocado que volta é sinal
 * de cópia: a família inteira cai. Exceção: nos primeiros segundos, é a resposta que não chegou ao navegador.
 */
class SiteToken
{
    public const ACESSO_SEGUNDOS = 900;
    public const REFRESH_DIAS = 30;
    /** Tempo em que o refresh recém-trocado ainda vale, para quem recarregou a página antes de receber o novo. */
    public const TOLERANCIA_SEGUNDOS = 10;

    /** @return array{acesso: string, refresh: string} */
    public static function emitir(PDO $c, int $usuarioId): array
    {
        $familia = (string) $c->query('SELECT gen_random_uuid()')->fetchColumn();
        return self::gravar($c, $usuarioId, $familia);
    }

    /** @return array{acesso: string, refresh: string}|null nulo quando a sessão acabou */
    public static function renovar(string $refresh): ?array
    {
        return SiteBanco::transacao(function (PDO $c) use ($refresh): ?array {
            $hash = hash('sha256', $refresh);
            $dono = SiteBanco::linha($c, 'SELECT usuario_id FROM token WHERE hash = ?', [$hash]);
            $conta = $dono === null ? null : SiteConta::travar($c, $dono['usuario_id']);
            // Só depois da trava: a segunda de duas renovações simultâneas enxerga a troca da primeira. E now() é o início da
            // transação, anterior à espera pela trava: a tolerância conta com statement_timestamp().
            $token = SiteBanco::linha(
                $c,
                'SELECT usuario_id, familia, revogado_em, expira_em > now() AS vigente,
                        trocado_em <= statement_timestamp() - make_interval(secs => ?) AS repetido
                   FROM token WHERE hash = ?',
                [self::TOLERANCIA_SEGUNDOS, $hash]
            );
            if ($conta === null || $token === null || $token['revogado_em'] !== null) {
                return null;
            }
            if ($token['repetido']) {
                self::revogarFamilia($c, $token['familia']);
                SiteAuditoria::registrar($c, (int) $token['usuario_id'], 'refresh_repetido');
                return null;
            }
            if (!$token['vigente'] || $conta['bloqueado_em'] !== null || $conta['excluido_em'] !== null) {
                return null;
            }
            // Aposenta o refresh vivo da família: este ou, na tolerância, o sucessor. Com um só vivo, a cópia ainda é descoberta.
            SiteBanco::rodar($c, 'UPDATE token SET trocado_em = statement_timestamp() WHERE familia = ? AND trocado_em IS NULL', [$token['familia']]);
            return self::gravar($c, (int) $token['usuario_id'], $token['familia']);
        });
    }

    /** @return array{usuario_id: int, familia: string}|null */
    public static function autenticar(string $acesso): ?array
    {
        if ($acesso === '') {
            return null;
        }
        try {
            $dados = JWT::decode($acesso, new Key(self::segredo(), 'HS256'));
        } catch (UnexpectedValueException | DomainException | InvalidArgumentException | TypeError) {
            return null;
        }
        if (($dados->aud ?? null) !== 'site' || !isset($dados->sub, $dados->fam)) {
            return null;
        }
        $sessao = ['usuario_id' => (int) $dados->sub, 'familia' => (string) $dados->fam];
        // Consulta a cada chamada: sair, bloquear ou trocar a senha vale na hora, sem esperar os 15 minutos.
        return SiteBanco::transacao(fn (PDO $c) => self::ativa($c, $sessao)) ? $sessao : null;
    }

    /**
     * Trava a conta e confere de novo a sessão: entre a entrada na porta e esta transação, ela pode ter sido encerrada.
     * Toda escrita feita em nome da pessoa começa por aqui.
     *
     * @param array{usuario_id: int, familia: string} $sessao
     * @return array<string, mixed> a conta
     */
    public static function travarSessao(PDO $c, array $sessao): array
    {
        $conta = SiteConta::travar($c, $sessao['usuario_id']);
        if ($conta === null || !self::ativa($c, $sessao)) {
            throw new BusinessException('Entre na sua conta para continuar', 401);
        }
        return $conta;
    }

    /** @param array{usuario_id: int, familia: string} $sessao */
    private static function ativa(PDO $c, array $sessao): bool
    {
        return SiteBanco::linha(
            $c,
            'SELECT 1 FROM token t JOIN usuario u USING (usuario_id)
              WHERE t.familia = ? AND t.usuario_id = ? AND t.trocado_em IS NULL AND t.revogado_em IS NULL AND t.expira_em > now()
                AND u.bloqueado_em IS NULL AND u.excluido_em IS NULL',
            [$sessao['familia'], $sessao['usuario_id']]
        ) !== null;
    }

    /** Encerra a sessão deste refresh, sem reclamar se ela já não existir. */
    public static function encerrar(string $refresh): void
    {
        SiteBanco::transacao(function (PDO $c) use ($refresh): void {
            $token = SiteBanco::linha($c, 'SELECT usuario_id, familia FROM token WHERE hash = ?', [hash('sha256', $refresh)]);
            if ($token !== null) {
                SiteConta::travar($c, $token['usuario_id']);
                self::revogarFamilia($c, $token['familia']);
                SiteAuditoria::registrar($c, (int) $token['usuario_id'], 'saiu');
            }
        });
    }

    /** Encerra as sessões da pessoa e os avisos nos aparelhos delas, menos a família em `$manter`. Pede a conta travada, senão uma renovação em curso escapa. */
    public static function revogarTodos(PDO $c, int $usuarioId, ?string $manter = null): void
    {
        SiteBanco::rodar(
            $c,
            'UPDATE token SET revogado_em = now() WHERE usuario_id = ? AND revogado_em IS NULL AND familia IS DISTINCT FROM ?::uuid',
            [$usuarioId, $manter]
        );
        SiteBanco::rodar($c, 'DELETE FROM push_inscricao WHERE usuario_id = ? AND familia IS DISTINCT FROM ?::uuid', [$usuarioId, $manter]);
    }

    private static function revogarFamilia(PDO $c, string $familia): void
    {
        SiteBanco::rodar($c, 'UPDATE token SET revogado_em = now() WHERE familia = ? AND revogado_em IS NULL', [$familia]);
        SiteBanco::rodar($c, 'DELETE FROM push_inscricao WHERE familia = ?', [$familia]);
    }

    /** @return array{acesso: string, refresh: string} */
    private static function gravar(PDO $c, int $usuarioId, string $familia): array
    {
        $refresh = bin2hex(random_bytes(32));
        SiteBanco::rodar(
            $c,
            'INSERT INTO token (usuario_id, familia, hash, aparelho, expira_em) VALUES (?, ?, ?, ?, now() + make_interval(days => ?))',
            [$usuarioId, $familia, hash('sha256', $refresh), self::aparelho(), self::REFRESH_DIAS]
        );
        $agora = time();
        $acesso = JWT::encode(
            ['aud' => 'site', 'sub' => (string) $usuarioId, 'fam' => $familia, 'iat' => $agora, 'exp' => $agora + self::ACESSO_SEGUNDOS],
            self::segredo(),
            'HS256'
        );
        return ['acesso' => $acesso, 'refresh' => $refresh];
    }

    private static function aparelho(): ?string
    {
        $agente = mb_scrub((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'UTF-8');
        return $agente === '' ? null : mb_substr($agente, 0, 200);
    }

    public static function segredo(): string
    {
        $segredo = (string) getenv('SITE_JWT_SECRET');
        if (strlen($segredo) < 32) {
            throw new RuntimeException('SITE_JWT_SECRET ausente ou com menos de 32 caracteres');
        }
        return $segredo;
    }
}
