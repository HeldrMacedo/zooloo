<?php

declare(strict_types=1);

/**
 * Exporta os endpoints de `SiteEndpoints` para docs/generated/catalogo-site.json. O `site-zooloo` guarda uma cópia
 * e o `check-contrato.mjs` de lá recusa chamada fora dela.
 *
 * Uso: php scripts/exportar-catalogo-site.php
 */

require_once __DIR__ . '/../app/service/site/SiteEndpoints.php';

function site_catalogo(): string
{
    return json_encode(SiteEndpoints::MAPA, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    file_put_contents(dirname(__DIR__) . '/docs/generated/catalogo-site.json', site_catalogo());
}
