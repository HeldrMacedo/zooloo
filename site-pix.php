<?php

/**
 * Aviso de pagamento da InfinitePay para os depósitos do site. Sem assinatura: o corpo só diz qual pagamento conferir,
 * e o crédito depende da consulta em `Deposito::conferir`. 400 pede o reenvio.
 */
require_once 'init.php';

header('Content-Type: application/json; charset=utf-8');
$resolvido = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aviso = (array) json_decode((string) file_get_contents('php://input'), true);
    try {
        $resolvido = Deposito::avisar($aviso['order_nsu'] ?? null, $aviso['transaction_nsu'] ?? null, $aviso['invoice_slug'] ?? null);
    } catch (Throwable $e) {
        error_log('site-pix.php ' . SiteAuditoria::resumir($e));
    }
}
http_response_code($resolvido ? 200 : 400);
echo json_encode(['success' => $resolvido]);
