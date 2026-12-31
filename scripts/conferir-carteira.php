<?php

declare(strict_types=1);

/**
 * Confere a carteira do site e tenta de novo os pagamentos avisados e não confirmados. Agendar a cada 5 minutos e no
 * fechamento do dia. Sai com 1 se houver diferença; pendência só aparece no texto.
 *
 * Uso: php scripts/conferir-carteira.php [estornados] [recebidos]
 *   estornados: transações (transaction_nsu) estornadas ou contestadas no aplicativo da InfinitePay, uma por linha. A API
 *   não informa estorno: sem esse arquivo, um estorno feito só no aplicativo não é percebido.
 *   recebidos: pagamentos que aparecem no aplicativo e não aqui, um por linha: order_nsu transaction_nsu slug. É o único
 *   jeito de creditar quem pagou sem voltar ao site e cujo aviso se perdeu.
 */

if (PHP_SAPI !== 'cli') {
    exit('Access denied');
}
$listas = [[], []];
foreach (array_slice($argv, 1, 2) as $i => $arquivo) {
    $linhas = @file($arquivo);
    if ($linhas === false) {
        fwrite(STDERR, "Não foi possível ler {$arquivo}\n");
        exit(2);
    }
    $listas[$i] = array_values(array_filter(array_map('trim', $linhas)));
}
[$estornadas, $recebidos] = $listas;
chdir(dirname(__DIR__));
require_once 'init.php';

// Execução anterior ainda consultando a InfinitePay: esta só confere.
$trava = fopen(sys_get_temp_dir() . '/conferir-carteira.lock', 'c');
if ($trava === false) {
    fwrite(STDERR, "Trava indisponível: seguindo sem ela\n");
}
CarteiraConferencia::devolver($estornadas); // antes de consultar: o devolvido não pode virar saldo
$ocupada = $trava !== false && !flock($trava, LOCK_EX | LOCK_NB);
$recuperados = $ocupada ? 0 : CarteiraConferencia::recuperar();
if ($ocupada) {
    echo "Outra execução está consultando os pagamentos avisados.\n";
}
$falhas = CarteiraConferencia::receber($recebidos);
['diferencas' => $diferencas, 'pendencias' => $pendencias] = CarteiraConferencia::conferir($estornadas);
// O que só o arquivo mostra fica alertando até a próxima conferência com o mesmo arquivo.
$daqui = array_values(array_filter($diferencas, fn (string $d) => !str_starts_with($d, CarteiraConferencia::SO_NO_ARQUIVO)));
SiteSaude::bater('conferir-carteira', count($daqui), ['diferencas' => $daqui, 'pendencias' => $pendencias]);
if (isset($argv[1])) {
    SiteSaude::bater('arquivo-estornados', count($diferencas) - count($daqui));
}
if (isset($argv[2])) {
    SiteSaude::bater('arquivo-recebidos', count($falhas));
}
$diferencas = [...$falhas, ...$diferencas];
SiteSaude::limpar();
SiteSaude::vigiar();
echo "Pagamentos confirmados agora: {$recuperados}\n";
foreach ($pendencias as $p) {
    echo "PENDÊNCIA {$p}\n";
}
foreach ($diferencas as $d) {
    echo "DIFERENÇA {$d}\n";
}
echo $diferencas === [] ? "Carteira conferida, sem diferença.\n" : count($diferencas) . " diferença(s).\n";
exit($diferencas === [] ? 0 : 1);
