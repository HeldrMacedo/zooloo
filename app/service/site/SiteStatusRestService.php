<?php

/** Situação do site. Público: o site consulta antes de haver sessão. */
class SiteStatusRestService
{
    /**
     * @param array<mixed> $param
     * @return array{hora: string, versao_minima: int, aberto: bool, suporte_email: ?string, suporte_telefone: ?string, comunidade: bool}
     */
    public static function info($param): array
    {
        $parametros = SiteBanco::transacao(
            fn (PDO $c) => $c->query("SELECT chave, valor FROM parametro WHERE chave IN ('site_aberto', 'versao_minima', 'suporte_email', 'suporte_telefone', 'comunidade_ativa')")->fetchAll(PDO::FETCH_KEY_PAIR)
        );
        return [
            'hora' => (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format(DATE_ATOM),
            'versao_minima' => (int) ($parametros['versao_minima'] ?? 1),
            'aberto' => ($parametros['site_aberto'] ?? 'N') === 'S',
            'suporte_email' => ($parametros['suporte_email'] ?? '') ?: null,
            'suporte_telefone' => ($parametros['suporte_telefone'] ?? '') ?: null,
            'comunidade' => ($parametros['comunidade_ativa'] ?? 'N') === 'S',
        ];
    }
}
