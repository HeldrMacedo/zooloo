<?php

declare(strict_types=1);

/**
 * Diagnóstico SOMENTE LEITURA (CR-05): lista as modalidades de Quininha/Seninha/Lotinha cuja
 * configuração a venda e o cadastro passam a recusar (sem faixa paga, prêmio garantido ou cartela
 * menor que o sorteio). Rode antes de publicar o bloqueio e acerte os cadastros apontados.
 *
 *   docker exec -i applications_www sh -lc "cd /var/www/html && php scripts/diagnostico-cartelas.php"
 *
 * Código de saída 1 se houver modalidade incompatível. Não altera modalidade nem bilhete.
 */

chdir(dirname(__DIR__));
require_once 'vendor/autoload.php';
require_once 'init.php';

use Adianti\Database\TTransaction;

TTransaction::open('permission');
try {
    $achados = Modalidade::diagnosticarCartelas();
} finally {
    TTransaction::rollback();
}

if (!$achados) {
    echo "Nenhuma modalidade de cartela incompatível.\n";
    exit(0);
}
foreach ($achados as $a) {
    printf(
        "#%d %s %s (ativo=%s, Qtd %d, cartela %d, universo %d): %s\n",
        $a['modalidade_id'], $a['sigla'], $a['apresentacao'], $a['ativo'], $a['qtd'], $a['grade'], $a['universo'], $a['problema']
    );
}
exit(1);
