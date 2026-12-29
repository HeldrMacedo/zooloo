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
print <<<HTML
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width">
<title>Pix</title>
<link rel="stylesheet" href="app/templates/zoo/css/zoo-tokens.css">
<style>
body { margin:0; min-height:100vh; display:grid; place-content:center; justify-items:center; gap:32px; padding:24px; box-sizing:border-box;
       background:var(--zoo-canvas); color:var(--zoo-slate-800); font:500 20px/1.5 var(--zoo-font); text-align:center }
p { margin:0 }
</style>
</head>
<body>
<img src="app/templates/zoo/img/logotipo-claro.svg" width="180" alt="Zooloo">
<p>{$texto}<br>Feche esta página e volte ao app.</p>
</body>
</html>
HTML;
