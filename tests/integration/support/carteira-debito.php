<?php

declare(strict_types=1);

/** Um processo que debita da carteira ou pede saque. Uso: carteira-debito.php <usuário> <chave> <senha do papel> <debito|saque> */
require_once dirname(__DIR__, 2) . '/bootstrap.php';
chdir(dirname(__DIR__, 3));
require_once 'init.php';

[, $usuario, $chave, $senha, $modo] = $argv;
$conexao = \Adianti\Database\TConnection::getDatabaseInfo('site');
\Adianti\Database\TConnection::setDatabaseInfo('site', ['user' => 'zooloo_site_teste', 'pass' => $senha] + $conexao);
try {
    SiteBanco::transacao(fn (PDO $c) => $modo === 'saque'
        ? Saque::pedir($c, (int) $usuario, 2000, 'cpf', '529.982.247-25', $chave)
        : Carteira::lancar($c, (int) $usuario, 'aposta', -100, $chave));
    echo 'ok';
} catch (BusinessException $e) {
    echo $e->getMessage();
}
