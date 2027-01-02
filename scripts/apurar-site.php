<?php

declare(strict_types=1);

/**
 * Apura as apostas do site com os resultados encerrados na banca, credita os prêmios e avisa quem pediu. Agendar a cada
 * minuto. Encerra também o Foguetinho que já acabou e ficou sem ninguém. Repetível: sem nada novo, não faz nada. Sai com 1
 * se algum sorteio ou rodada falhar.
 *
 * Uso: php scripts/apurar-site.php
 */

if (PHP_SAPI !== 'cli') {
    exit('Access denied');
}
chdir(dirname(__DIR__));
require_once 'init.php';

['apurados' => $apurados, 'falhas' => $falhas] = SiteApuracao::rodar();
['encerradas' => $encerradas, 'falhas' => $falhasRodada] = Rodada::encerrarVencidas();
$falhas += $falhasRodada;
SiteSaude::bater('apurar-site', $falhas); // antes dos avisos: a rede deles pode demorar
SiteSaude::vigiar();
$avisos = SiteApuracao::avisar();
echo "Sorteios apurados: {$apurados}. Falhas: {$falhas}. Avisos enviados: {$avisos}. Rodadas encerradas: {$encerradas}.\n";
exit($falhas > 0 ? 1 : 0);
