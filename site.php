<?php

/**
 * Porta do site público (`site-zooloo`). Separada de `rest.php`: outra lista de endpoints, outra sessão e outro
 * papel no banco. Sem CORS: o site e a API ficam na mesma origem.
 */
require_once 'init.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit(json_encode(['status' => 'error', 'data' => 'Use POST']));
}

[$http, $corpo] = SitePorta::atender((array) json_decode((string) file_get_contents('php://input'), true));
http_response_code($http);
echo $corpo;
