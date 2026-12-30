<?php

declare(strict_types=1);

/**
 * Envia um aviso de teste aos aparelhos em que a pessoa ligou "Segurança da conta".
 * Uso: php scripts/enviar-push-teste.php <usuário>
 */

if (PHP_SAPI !== 'cli') {
    exit('Access denied');
}
chdir(dirname(__DIR__));
require_once 'init.php';

$login = strtolower($argv[1] ?? '');
$usuario = SiteBanco::transacao(fn (PDO $c) => SiteBanco::linha($c, 'SELECT usuario_id FROM usuario WHERE lower(login) = ?', [$login]));
if ($usuario === null) {
    fwrite(STDERR, "Uso: php scripts/enviar-push-teste.php <usuário existente>\n");
    exit(1);
}
$enviados = EnvioPush::enviar((int) $usuario['usuario_id'], 'seguranca', 'Aviso de teste', 'Os avisos do Zooloo estão funcionando neste aparelho.', '/conta/avisos');
echo "{$enviados} aparelho(s) receberam.\n";
exit($enviados > 0 ? 0 : 1);
