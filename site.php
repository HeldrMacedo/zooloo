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

// Entrega a resposta inteira antes de enviar e-mail. O gzip do Apache mudaria o tamanho anunciado.
ignore_user_abort(true);
if (function_exists('apache_setenv')) {
    apache_setenv('no-gzip', '1');
}
header('Connection: close');
header('Content-Length: ' . strlen($corpo));
echo $corpo;
while (ob_get_level() > 0) {
    ob_end_flush();
}
flush();
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
SiteEmail::enviarPendentes();
