<?php

// Conexão do site público (site.php). O papel só escreve no schema `site`; em `public`, só lê.
return [
    'host'  =>  getenv('DATABASE_HOST') ?: "postgres",
    'port'  =>  getenv('DATABASE_PORT') ?: "5432",
    'name'  =>  getenv('DATABASE_NAME') ?: (getenv('APP_ENV') === 'test' ? 'teste' : 'applications'),
    'user'  =>  getenv('SITE_DATABASE_USER') ?: "zooloo_site",
    'pass'  =>  getenv('SITE_DATABASE_PASS') ?: "",
    'type'  =>  "pgsql",
    'prep'  =>  "1",
    'opts'  =>  "options='-c search_path=site,public'"
];
