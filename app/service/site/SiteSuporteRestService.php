<?php

/** Chamados da própria pessoa. Contrato em docs/references/api-contract-site.md. */
class SiteSuporteRestService
{
    /** shortcut: só os 50 mais recentes, paginar se alguém passar disso. */
    private const POR_LISTA = 50;
    private const ISO = 'YYYY-MM-DD"T"HH24:MI:SS"-03:00"';

    /**
     * @param array<mixed> $param
     * @return array<string, mixed>
     */
    public static function abrir($param): array
    {
        $texto = SiteSuporte::texto($param['texto'] ?? null);
        $chave = Carteira::chave($param['chave'] ?? null);
        self::limitar($param);
        $id = SiteBanco::transacao(function (PDO $c) use ($param, $texto, $chave): int {
            SiteToken::travarSessao($c, $param['_site']);
            return SiteSuporte::abrir($c, self::usuario($param), $param['assunto'] ?? null, $texto, $chave);
        });
        return self::ler(self::usuario($param), $id);
    }

    /**
     * @param array<mixed> $param
     * @return array<string, mixed>
     */
    public static function responder($param): array
    {
        $texto = SiteSuporte::texto($param['texto'] ?? null);
        $id = self::id($param);
        $chave = Carteira::chave($param['chave'] ?? null);
        self::limitar($param);
        SiteBanco::transacao(function (PDO $c) use ($param, $id, $texto, $chave): void {
            SiteToken::travarSessao($c, $param['_site']);
            SiteSuporte::responder($c, self::usuario($param), $id, $texto, $chave);
        });
        return self::ler(self::usuario($param), $id);
    }

    /**
     * O que mudou por último vem primeiro.
     *
     * @param array<mixed> $param
     * @return list<array<string, mixed>>
     */
    public static function lista($param): array
    {
        return SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
            $c,
            'SELECT ' . self::colunas() . ' FROM chamado WHERE usuario_id = ? ORDER BY atualizado_em DESC, chamado_id DESC LIMIT ' . self::POR_LISTA,
            [self::usuario($param)]
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<mixed> $param
     * @return array<string, mixed>
     */
    public static function detalhe($param): array
    {
        return self::ler(self::usuario($param), self::id($param));
    }

    /** @return array<string, mixed> */
    private static function ler(int $usuarioId, int $id): array
    {
        return SiteBanco::transacao(function (PDO $c) use ($usuarioId, $id): array {
            $chamado = SiteBanco::linha($c, 'SELECT ' . self::colunas() . ' FROM chamado WHERE chamado_id = ? AND usuario_id = ?', [$id, $usuarioId])
                ?? throw new BusinessException('Chamado não encontrado.');
            return $chamado + ['mensagens' => SiteBanco::rodar(
                $c,
                'SELECT mensagem_id AS id, texto, operador_id IS NOT NULL AS da_equipe, ' . self::quando('criado_em') . ' AS criada_em
                   FROM chamado_mensagem WHERE chamado_id = ? ORDER BY mensagem_id',
                [$id]
            )->fetchAll(PDO::FETCH_ASSOC)];
        });
    }

    private static function colunas(): string
    {
        return 'chamado_id AS id, assunto, situacao, ' . self::quando('criado_em') . ' AS criado_em, ' . self::quando('atualizado_em') . ' AS atualizado_em';
    }

    private static function quando(string $coluna): string
    {
        return "to_char({$coluna} AT TIME ZONE 'America/Sao_Paulo', '" . self::ISO . "')";
    }

    /** @param array<mixed> $param */
    private static function limitar(array $param): void
    {
        SiteLimite::consumir('suporte', (string) self::usuario($param), 20, 3600);
    }

    /** @param array<mixed> $param */
    private static function id(array $param): int
    {
        return is_int($param['id'] ?? null) ? $param['id'] : throw new BusinessException('Chamado não encontrado.');
    }

    /** @param array<mixed> $param */
    private static function usuario(array $param): int
    {
        return (int) $param['_site']['usuario_id'];
    }
}
