<?php

/**
 * Allowlist dos endpoints que `site.php` pode executar, no molde de `RestEndpoints`. Endpoint novo só funciona
 * depois de entrar aqui e em `docs/references/api-contract-site.md`; em seguida, rode
 * `php scripts/exportar-catalogo-site.php`.
 */
class SiteEndpoints
{
    /** Dispensa sessão. Qualquer outro valor exige. */
    public const PUBLICO = 'publico';

    public const MAPA = [
        'SiteStatusRestService' => ['info' => self::PUBLICO],
    ];
}
