<?php

declare(strict_types=1);

/**
 * Apura as apostas do site com os resultados encerrados na banca, credita os prêmios e avisa quem pediu. Agendar a cada
 * minuto. Repetível: sem resultado novo, não faz nada. Sai com 1 se algum sorteio falhar.
 *
 * Uso: php scripts/apurar-site.php
 */

if (PHP_SAPI !== 'cli') {
    exit('Access denied');
}
chdir(dirname(__DIR__));
require_once 'init.php';

['apurados' => $apurados, 'falhas' => $falhas] = SiteApuracao::rodar();
SiteSaude::bater('apurar-site', $falhas); // antes dos avisos: a rede deles pode demorar
SiteSaude::vigiar();
$avisos = SiteApuracao::avisar();
echo "Sorteios apurados: {$apurados}. Falhas: {$falhas}. Avisos enviados: {$avisos}.\n";
exit($falhas > 0 ? 1 : 0);
