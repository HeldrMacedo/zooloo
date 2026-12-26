<?php
/**
 * Endereço público da InfinitePay: webhook (POST JSON) e volta do checkout (GET). Os dois trazem os
 * identificadores que o `payment_check` exige; nada do que chega aqui é aceito sem essa consulta.
 */
require_once 'init.php';

$webhook = $_SERVER['REQUEST_METHOD'] === 'POST';
$codigo  = CobrancaPix::receberAviso($webhook ? (array) json_decode((string) file_get_contents('php://input'), true) : $_GET);

if ($webhook)
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    print json_encode(['success' => $codigo === 200]);
    exit;
}

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
$texto = $codigo === 200 ? 'Pagamento recebido.' : 'Pagamento em verificação.';
print "<!doctype html><html lang=\"pt-BR\"><meta name=\"viewport\" content=\"width=device-width\"><title>Pix</title>"
    . "<p style=\"font:20px sans-serif;text-align:center;margin-top:30vh\">{$texto}<br>Feche esta página e volte ao app.</p></html>";
