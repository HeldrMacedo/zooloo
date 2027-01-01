<?php

/** Brindes da própria pessoa. Valem mesmo com a comunidade fechada. Contrato em docs/references/api-contract-site.md. */
class SiteBrindeRestService
{
    /** @param array<mixed> $param @return list<array<string, mixed>> */
    public static function lista($param): array
    {
        return SiteBanco::transacao(fn (PDO $c) => Brinde::lista($c, (int) $param['_site']['usuario_id'], new DateTimeImmutable()));
    }

    /** @param array<mixed> $param `id`, `sorteio_id`, `palpite` e `chave` @return array<string, mixed> a aposta, como em `SiteApostaRestService::detalhe` */
    public static function usar($param): array
    {
        $chave = Carteira::chave($param['chave'] ?? null);
        $usuario = (int) $param['_site']['usuario_id'];
        return SiteApostaRestService::ler($usuario, SiteBanco::transacao(function (PDO $c) use ($param, $usuario, $chave): int {
            SiteToken::travarSessao($c, $param['_site']);
            return Brinde::usar($c, $usuario, $param['id'] ?? null, $param['sorteio_id'] ?? null, $param['palpite'] ?? null, $chave);
        }));
    }
}
