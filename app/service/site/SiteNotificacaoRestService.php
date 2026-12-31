<?php

/** Avisos do usuário do site. A inscrição é da sessão deste aparelho. Contrato em docs/references/api-contract-site.md. */
class SiteNotificacaoRestService
{
    private const HORA = 3600;
    private const POR_LISTA = 50;

    /**
     * @param array<mixed> $param
     * @return array{chave: ?string, tipos: list<string>}
     */
    public static function preferencias($param): array
    {
        return SiteBanco::transacao(fn (PDO $c) => self::situacao($c, $param['_site']));
    }

    /**
     * Liga exatamente os tipos enviados neste aparelho; repetir com outra lista troca a escolha.
     *
     * @param array<mixed> $param
     * @return array{chave: ?string, tipos: list<string>}
     */
    public static function inscrever($param): array
    {
        if (EnvioPush::chavePublica() === null) {
            throw new BusinessException('Os avisos não estão disponíveis no momento.');
        }
        $tipos = $param['tipos'] ?? null;
        if (!is_array($tipos) || $tipos === [] || array_filter($tipos, fn ($t) => !in_array($t, EnvioPush::TIPOS, true)) !== []) {
            throw new BusinessException('Escolha pelo menos um tipo de aviso.');
        }
        $inscricao = is_array($param['inscricao'] ?? null) ? $param['inscricao'] : [];
        $chaves = is_array($inscricao['keys'] ?? null) ? $inscricao['keys'] : [];
        $endpoint = $inscricao['endpoint'] ?? null;
        [$p256dh, $auth] = [$chaves['p256dh'] ?? null, $chaves['auth'] ?? null];
        if (!is_string($endpoint) || !EnvioPush::enderecoAceito($endpoint) || self::bytes($p256dh) !== 65 || self::bytes($auth) !== 16) {
            throw new BusinessException('Este navegador não é compatível com os avisos.');
        }
        SiteLimite::consumir('inscrever', (string) $param['_site']['usuario_id'], 30, self::HORA);

        return SiteBanco::transacao(function (PDO $c) use ($param, $tipos, $endpoint, $p256dh, $auth): array {
            SiteToken::travarSessao($c, $param['_site']);
            ['usuario_id' => $id, 'familia' => $familia] = $param['_site'];
            SiteBanco::rodar($c, 'DELETE FROM push_inscricao WHERE familia = ?', [$familia]);
            $ligados = array_map(fn (string $tipo) => in_array($tipo, $tipos, true) ? 't' : 'f', EnvioPush::TIPOS);
            // Mesmo navegador, outra conta: o endereço passa para quem entrou agora.
            SiteBanco::rodar(
                $c,
                'INSERT INTO push_inscricao (usuario_id, familia, endpoint, p256dh, auth, ' . implode(', ', EnvioPush::TIPOS) . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (endpoint) DO UPDATE SET usuario_id = EXCLUDED.usuario_id, familia = EXCLUDED.familia, p256dh = EXCLUDED.p256dh,
                    auth = EXCLUDED.auth, resultado = EXCLUDED.resultado, brinde = EXCLUDED.brinde, seguranca = EXCLUDED.seguranca, suporte = EXCLUDED.suporte, criado_em = now()',
                [$id, $familia, $endpoint, $p256dh, $auth, ...$ligados]
            );
            return self::situacao($c, $param['_site']);
        });
    }

    /**
     * @param array<mixed> $param
     * @return array{chave: ?string, tipos: list<string>}
     */
    public static function cancelar($param): array
    {
        return SiteBanco::transacao(function (PDO $c) use ($param): array {
            SiteToken::travarSessao($c, $param['_site']);
            SiteBanco::rodar($c, 'DELETE FROM push_inscricao WHERE familia = ?', [$param['_site']['familia']]);
            return self::situacao($c, $param['_site']);
        });
    }

    /**
     * Os mais recentes primeiro.
     *
     * @param array<mixed> $param
     * @return list<array<string, mixed>>
     */
    public static function lista($param): array
    {
        return SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
            $c,
            "SELECT notificacao_id AS id, tipo, titulo, texto, destino, lida_em IS NOT NULL AS lida,
                    to_char(criado_em AT TIME ZONE 'America/Sao_Paulo', 'YYYY-MM-DD\"T\"HH24:MI:SS\"-03:00\"') AS criada_em
               FROM notificacao WHERE usuario_id = ? ORDER BY notificacao_id DESC LIMIT " . self::POR_LISTA,
            [$param['_site']['usuario_id']]
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<mixed> $param
     * @return array{lida: true}
     */
    public static function marcarLida($param): array
    {
        $id = $param['id'] ?? null;
        $achou = is_int($id) && SiteBanco::transacao(function (PDO $c) use ($param, $id): bool {
            SiteToken::travarSessao($c, $param['_site']);
            return SiteBanco::rodar(
                $c,
                'UPDATE notificacao SET lida_em = COALESCE(lida_em, now()) WHERE notificacao_id = ? AND usuario_id = ?',
                [$id, $param['_site']['usuario_id']]
            )->rowCount() === 1;
        });
        return $achou ? ['lida' => true] : throw new BusinessException('Aviso não encontrado.');
    }

    /**
     * @param array{usuario_id: int, familia: string} $sessao
     * @return array{chave: ?string, tipos: list<string>}
     */
    private static function situacao(PDO $c, array $sessao): array
    {
        $linha = SiteBanco::linha($c, 'SELECT * FROM push_inscricao WHERE familia = ? AND usuario_id = ?', [$sessao['familia'], $sessao['usuario_id']]);
        return [
            'chave' => EnvioPush::chavePublica(),
            'tipos' => array_values(array_filter(EnvioPush::TIPOS, fn (string $tipo) => $linha !== null && $linha[$tipo])),
        ];
    }

    /** Tamanho do valor em base64url; 0 se não for. */
    private static function bytes(mixed $valor): int
    {
        return is_string($valor) && preg_match('/^[\w-]{1,100}={0,2}$/D', $valor) === 1 ? strlen((string) base64_decode(strtr($valor, '-_', '+/'))) : 0;
    }
}
