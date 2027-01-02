<?php

declare(strict_types=1);

/**
 * Jogos gráficos do site: conta exata da chance e do retorno de cada um, e simulação de 1 milhão de rodadas com semente fixa.
 * Plano 07 do site-zooloo.
 */

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
foreach (['Jogos', 'JogoGrafico', 'JogoImediato', 'JogoEmPassos', 'JogoBichos', 'JogoCartas', 'JogoRaspadinha', 'JogoMinado', 'JogoFoguetinho'] as $classe) {
    require_once __DIR__ . "/../app/service/site/jogos/{$classe}.php";
}

use Random\Engine\Mt19937;
use Random\Randomizer;

/** As regras que a migration grava. */
function jg_regras(): array
{
    $sql = (string) file_get_contents(__DIR__ . '/../app/migrations/2027-01-04_site_jogos_graficos.sql');
    preg_match_all("/\\('(\\w+)', \\d, \\d+, \\d+, '(\\{.*?\\})'\\)/s", $sql, $m);
    return array_map(fn (string $j) => json_decode($j, true, 8, JSON_THROW_ON_ERROR), array_combine($m[1], $m[2]));
}

/** Retorno exato da opção, em pontos percentuais. */
function jg_retorno(array $o): float
{
    return $o['casos'] / $o['total'] * $o['multiplicador'];
}

/**
 * Joga $n rodadas e compara a frequência de vitória com a chance exata, a 4,5 desvios. Com $retorno, também o dinheiro, a 0,5 ponto.
 */
function jg_simular(callable $rodada, float $chance, ?float $retorno = null, int $n = 1_000_000): void
{
    $acaso = new Randomizer(new Mt19937(20270101));
    [$ganhou, $pago] = [0, 0];
    for ($i = 0; $i < $n; $i++) {
        $m = $rodada($acaso);
        $ganhou += $m > 0 ? 1 : 0;
        $pago += $m;
    }
    $desvio = sqrt($chance * (1 - $chance) / $n);
    assertTrue(abs($ganhou / $n - $chance) <= 4.5 * $desvio, "ganhou {$ganhou} de {$n}; esperado {$chance}");
    if ($retorno !== null) {
        assertTrue(abs($pago / $n - $retorno) <= 0.5, 'retorno ' . $pago / $n . "; exato {$retorno}");
    }
}

/** Simula um jogo imediato com a mesma entrada. */
function jg_imediato(string $nome, mixed $entrada, int $retorno = 9500): callable
{
    $jogo = Jogos::de($nome);
    $regra = jg_regras()[$nome];
    $entrada = $jogo->entrada($entrada, $regra);
    return fn (Randomizer $a) => $jogo->multiplicador($entrada, $jogo->sortear($a, $entrada, $regra, $retorno), $regra, $retorno);
}

test('jogos do site: toda opção paga a conta exata, menos de 1 ponto abaixo do retorno e nunca acima', function () {
    assertSameValue(array_keys(Jogos::NOMES), array_keys(jg_regras()));
    foreach (jg_regras() as $nome => $regra) {
        $jogo = Jogos::de($nome);
        $jogo->conferir($regra, 9500);
        if ($nome === 'raspadinha') {
            continue; // as opções se somam: teste próprio
        }
        foreach ($jogo->opcoes($regra, 9500) as $o) {
            $r = jg_retorno($o);
            assertTrue($r <= 95.0 + 1e-9 && $r > 94.0, "{$nome} {$o['nome']}: {$r}");
        }
    }
    $pagas = fn (string $nome) => array_column(Jogos::de($nome)->opcoes(jg_regras()[$nome], 9500), 'multiplicador');
    assertSameValue([2375], $pagas('roleta'));
    assertSameValue([475, 2850, 21850, 240350, 5047350], $pagas('grafico'));
    assertSameValue([197, 431, 993], $pagas('mega'));
    assertSameValue([950000, 95000, 9500, 2375], $pagas('cartas'));
    assertSameValue([107, 2375], [JogoMinado::valor(3, 1, 9500), JogoMinado::valor(24, 1, 9500)]);
    assertSameValue(218500, JogoMinado::valor(3, 22, 9500), 'todas as casas livres com 3 bombas');
    assertThrows(fn () => Jogos::de('nada'), 'Jogo não encontrado');
});

test('jogos do site: a chance de bichos confere com a contagem de todos os sorteios possíveis', function () {
    // Com 5 bichos de 25: 53.130 sorteios, um a um.
    $contagem = array_fill(1, 5, 0);
    for ($a = 1; $a <= 21; $a++) {
        for ($b = $a + 1; $b <= 22; $b++) {
            for ($c = $b + 1; $c <= 23; $c++) {
                for ($d = $c + 1; $d <= 24; $d++) {
                    for ($e = $d + 1; $e <= 25; $e++) {
                        foreach ([1, 2, 3, 4, 5] as $n) {
                            $contagem[$n] += array_diff(range(1, $n), [$a, $b, $c, $d, $e]) === [] ? 1 : 0;
                        }
                    }
                }
            }
        }
    }
    $opcoes = (new JogoBichos())->opcoes(jg_regras()['grafico'], 9500);
    assertSameValue(array_values($contagem), array_column($opcoes, 'casos'));
    assertSameValue([53130], array_values(array_unique(array_column($opcoes, 'total'))));
});

test('cartas: as 10.000 milhares dão exatamente a chance de cada modalidade, por palpite e por prêmio', function () {
    $jogo = new JogoCartas();
    $regra = jg_regras()['cartas'];
    $entrada = fn (string $m, array $p, int $de = 1, int $ate = 1) => $jogo->entrada(['modalidade' => $m, 'palpites' => $p, 'premio_inicial' => $de, 'premio_final' => $ate], $regra);
    $cartas = fn (string ...$n) => ['cartas' => array_map(fn (string $numero, int $i) => ['premio' => $i + 1, 'numero' => $numero], $n, array_keys($n))];
    foreach (['milhar' => ['0427', '9999'], 'centena' => ['427', '000'], 'dezena' => ['27', '00', '55'], 'grupo' => ['25', '01']] as $modalidade => $palpites) {
        $e = $entrada($modalidade, $palpites);
        $soma = 0;
        for ($i = 0; $i < 10000; $i++) {
            $soma += $jogo->multiplicador($e, $cartas(sprintf('%04d', $i)), $regra, 9500);
        }
        // Retorno da aposta inteira, repartida entre os palpites: o mesmo de um palpite só.
        assertSameValue(95.0, (float) ($soma / 10000 / $jogo->unidades($e)), $modalidade);
    }
    $ganha = fn (array $e, string ...$n) => $jogo->multiplicador($e, $cartas(...$n), $regra, 9500);
    assertSameValue([2375, 2375, 2375, 0], [$ganha($entrada('grupo', ['01']), '1201'), $ganha($entrada('grupo', ['01']), '1204'), $ganha($entrada('grupo', ['25']), '1200'), $ganha($entrada('grupo', ['01']), '1200')]);

    // Só os prêmios escolhidos contam, e cada carta certa paga a sua parte.
    $e = $entrada('dezena', ['27', '64'], 2, 4);
    assertSameValue([6, 9500 * 2], [$jogo->unidades($e), $ganha($e, '0027', '0027', '9999', '1164', '0027')]);
    assertSameValue(0, $ganha($e, '0027', '1111', '1111', '1111', '0027'));
});

test('cartas: o sorteio traz uma carta por prêmio, com o bicho e as premiadas', function () {
    $jogo = new JogoCartas();
    $regra = jg_regras()['cartas'];
    $e = $jogo->entrada(['modalidade' => 'grupo', 'palpites' => ['07', '16', '01', '25'], 'premio_inicial' => 2, 'premio_final' => 5], $regra);
    $acaso = new Randomizer(new Mt19937(3));
    $vistas = 0;
    for ($i = 0; $i < 3000; $i++) {
        $s = $jogo->sortear($acaso, $e, $regra, 9500);
        assertSameValue([1, 2, 3, 4, 5], array_column($s['cartas'], 'premio'));
        foreach ($s['cartas'] as $c) {
            $dezena = (int) substr($c['numero'], -2) ?: 100;
            assertSameValue([(int) ceil($dezena / 4), $c['premio'] >= 2 && in_array($c['grupo'], [7, 16, 1, 25], true)], [$c['grupo'], $c['premiada']]);
            $vistas += $c['premiada'] ? 1 : 0;
        }
        assertSameValue(2375 * count(array_filter(array_column($s['cartas'], 'premiada'))), $jogo->multiplicador($e, $s, $regra, 9500));
    }
    assertTrue(abs($vistas / 12000 - 4 / 25) < 0.02, (string) $vistas);
});

test('raspadinha: a soma dos prêmios dá o retorno, que muda a chance e não o prêmio', function () {
    $jogo = new JogoRaspadinha();
    $regra = jg_regras()['raspadinha'];
    $soma = fn (int $retorno) => array_sum(array_map(jg_retorno(...), $jogo->opcoes($regra, $retorno)));
    assertSameValue([200_000_000, 50_000_000, 15_000_000, 2_000_000, 100_000], array_column($jogo->opcoes($regra, 9500), 'casos'));
    foreach ([9500, 9000, 8333] as $retorno) {
        assertTrue(abs($soma($retorno) - $retorno / 100) < 0.001 && $soma($retorno) <= $retorno / 100 + 1e-9, (string) $soma($retorno));
    }
    assertSameValue(array_column($jogo->opcoes($regra, 9500), 'multiplicador'), array_column($jogo->opcoes($regra, 8000), 'multiplicador'));

    $acaso = new Randomizer(new Mt19937(7));
    for ($i = 0; $i < 20000; $i++) {
        $s = $jogo->sortear($acaso, [], $regra, 9500);
        $trios = array_keys(array_filter(array_count_values($s['casas']), fn (int $n) => $n >= 3));
        assertSameValue($s['bicho'] === null ? [] : [$s['bicho']], $trios, 'trio só do prêmio sorteado');
        assertSameValue(9, count($s['casas']));
    }
});

test('foguetinho: a chance de chegar a qualquer ponto é retorno dividido por ele', function () {
    $jogo = new JogoFoguetinho();
    $regra = jg_regras()['foguetinho'];
    $sit = fn (int $explosao, int $ms, ?int $parada = null, ?int $parou = null, int $limite = 1_000_000) => array_values(
        $jogo->situacao(['parada' => $parada], ['explosao' => $explosao], $parou === null ? [] : ['parou_ms' => $parou], $regra, 9500, $limite, $ms)
    );
    assertSameValue([100, 200, 400, 141], array_map(fn (int $ms) => JogoFoguetinho::valor($ms, $regra), [0, 7000, 14000, 3500]));
    assertSameValue([false, 200], $sit(200, 7000), 'no ponto exato ainda vale');
    assertSameValue([true, 0], $sit(199, 7000));
    assertSameValue([true, 200], $sit(200, 9000, null, 7000), 'vale a hora da parada, não a da resposta');
    assertSameValue([true, 0], $sit(199, 9000, null, 7000));
    assertSameValue([true, 150], $sit(199, 60000, 150), 'parada automática antes da explosão, mesmo sem ninguém olhando');
    assertSameValue([true, 0], $sit(149, 60000, 150));
    assertSameValue([true, 300], $sit(5000, 60000, 400, null, 300), 'o teto para antes');
    assertSameValue([true, 0], $sit(5000, PHP_INT_MAX, null, null, PHP_INT_MAX), 'dias depois não estoura a conta');
    assertSameValue([true, 0], $sit(96, 0), 'explode em 1,00x');
    foreach ($jogo->opcoes($regra, 9500) as $o) {
        assertTrue(abs(jg_retorno($o) - 95) < 0.001, $o['nome']);
    }
});

test('minado: abre, para, perde e chega ao limite', function () {
    $jogo = new JogoMinado();
    $regra = jg_regras()['minado'];
    $sit = fn (array $passos, int $limite = 1_000_000) => array_values($jogo->situacao(['bombas' => 3], ['bombas' => [23, 24, 25]], $passos, $regra, 9500, $limite, 0));
    assertSameValue([false, 0], $sit([]));
    assertSameValue([false, 107], $sit(['casas' => [1]]));
    assertSameValue([true, 123], $sit(['casas' => [1, 2], 'parou' => true]));
    assertSameValue([true, 0], $sit(['casas' => [1, 24]]));
    assertSameValue([true, 218500], $sit(['casas' => range(1, 22)]));
    assertSameValue([true, 107], $sit(['casas' => [1]], 122), 'a próxima casa passaria do teto');
    $a = $jogo->andamento(['bombas' => 3], ['casas' => [1]], $regra, 9500, 0);
    assertSameValue([1.07, 1.23, 87.5], [$a['multiplicador'], $a['proximo']['multiplicador'], $a['proximo']['chance']]);
});

test('jogos do site: 1 milhão de rodadas de cada um fica na chance exata', function () {
    jg_simular(jg_imediato('roleta', ['bichos' => [7]]), 1 / 25, 95.0);
    jg_simular(jg_imediato('grafico', ['bichos' => [7]]), 1 / 5, 95.0);
    jg_simular(jg_imediato('grafico', ['bichos' => [7, 16]]), 1 / 30);
    jg_simular(jg_imediato('mega', ['bichos' => [1]]), 12 / 25, 94.56);
    jg_simular(jg_imediato('mega', ['bichos' => [1, 2, 3]]), 1320 / 13800);
    // Dez palpites do 1º ao 5º: a chance de pelo menos uma carta premiada e o dinheiro de todas.
    $dez = ['modalidade' => 'grupo', 'palpites' => array_map(fn (int $g) => sprintf('%02d', $g), range(1, 10)), 'premio_inicial' => 1, 'premio_final' => 5];
    $ganho = jg_imediato('cartas', $dez);
    jg_simular(fn (Randomizer $a) => $ganho($a) / 50, 1 - 0.6 ** 5, 95.0);
    jg_simular(jg_imediato('raspadinha', null), 0.2671);

    $regras = jg_regras();
    $minado = new JogoMinado();
    jg_simular(function (Randomizer $a) use ($minado, $regras): int {
        $segredo = $minado->sortear($a, ['bombas' => 3], $regras['minado'], 9500);
        return $minado->situacao(['bombas' => 3], $segredo, ['casas' => [1, 2, 3], 'parou' => true], $regras['minado'], 9500, 1_000_000, 0)['multiplicador'];
    }, 1540 / 2300, 1540 / 2300 * JogoMinado::valor(3, 3, 9500));
    $foguete = new JogoFoguetinho();
    jg_simular(function (Randomizer $a) use ($foguete, $regras): int {
        $segredo = $foguete->sortear($a, [], $regras['foguetinho'], 9500);
        return $foguete->situacao(['parada' => 200], $segredo, [], $regras['foguetinho'], 9500, 1_000_000, 999999)['multiplicador'];
    }, 0.475, 95.0);
});

test('jogos do site: entrada errada é recusada', function () {
    $regras = jg_regras();
    $recusa = fn (string $jogo, mixed $entrada, string $mensagem) => assertThrows(fn () => Jogos::de($jogo)->entrada($entrada, $regras[$jogo]), $mensagem);
    foreach ([null, 'x', [], ['bichos' => []], ['bichos' => [0]], ['bichos' => [26]], ['bichos' => ['1']], ['bichos' => [1, 2]], ['bichos' => ['a' => 1]]] as $e) {
        $recusa('roleta', $e, 'Escolha um bicho');
    }
    $recusa('grafico', ['bichos' => [1, 1]], 'de 1 a 5 bichos diferentes');
    assertSameValue(['bichos' => [3, 9]], Jogos::de('grafico')->entrada(['bichos' => [9, 3]], $regras['grafico']));
    $cartas = ['modalidade' => 'dezena', 'palpites' => ['12'], 'premio_inicial' => 1, 'premio_final' => 5];
    $recusa('cartas', null, 'Escolha a modalidade');
    $recusa('cartas', ['modalidade' => 'quina'] + $cartas, 'Escolha a modalidade');
    foreach ([null, [], 'x', ['a' => '12']] as $p) {
        $recusa('cartas', ['palpites' => $p] + $cartas, 'pelo menos um palpite');
    }
    $recusa('cartas', ['palpites' => ['12', '12']] + $cartas, 'repetido');
    $recusa('cartas', ['palpites' => array_map(fn (int $n) => (string) $n, range(10, 20))] + $cartas, 'até 10 palpites');
    foreach (['milhar' => "1234\n", 'centena' => '12', 'dezena' => 12, 'grupo' => '26'] as $modalidade => $palpite) {
        $recusa('cartas', ['modalidade' => $modalidade, 'palpites' => [$palpite]] + $cartas, $modalidade);
    }
    foreach ([[0, 1], [3, 2], [1, 6], ['1', 1], [null, null]] as [$de, $ate]) {
        $recusa('cartas', ['premio_inicial' => $de, 'premio_final' => $ate] + $cartas, 'do 1º ao 5º');
    }
    foreach ([null, ['bombas' => 1], ['bombas' => 21], ['bombas' => '3']] as $e) {
        $recusa('minado', $e, 'de 2 a 20 bombas');
    }
    foreach ([100, '2', 100_000_001] as $parada) {
        $recusa('foguetinho', ['parada' => $parada], 'Parada automática');
    }
    assertSameValue(['parada' => null], Jogos::de('foguetinho')->entrada(null, $regras['foguetinho']));
});

test('jogos do site: configuração impossível é recusada', function () {
    $regras = jg_regras();
    $recusa = fn (string $jogo, array $troca, string $mensagem, int $retorno = 9500) => assertThrows(fn () => Jogos::de($jogo)->conferir($troca + $regras[$jogo], $retorno), $mensagem);
    $recusa('roleta', ['sorteados' => 25], 'Bichos que saem');
    $recusa('roleta', ['escolhas_max' => 2], 'Máximo de bichos');
    $recusa('mega', ['sorteados' => 24], 'não mais que a aposta');
    $recusa('minado', ['bombas_min' => 1], 'não mais que a aposta');
    $recusa('minado', ['bombas_max' => 25], 'Máximo de bombas');
    $recusa('foguetinho', ['dobra_ms' => 100], 'Tempo para dobrar');
    $recusa('cartas', ['modalidades' => []], 'pelo menos uma');
    $recusa('cartas', ['modalidades' => ['x']], 'pelo menos uma');
    $recusa('cartas', ['cartas' => 11], 'Cartas por rodada');
    $recusa('cartas', ['palpites_max' => 25], 'Máximo de palpites');
    $recusa('cartas', ['palpites_max' => 22], 'quase não ganha');
    $recusa('cartas', ['palpites_max' => 12], 'quase não ganha', 5000);
    // No máximo aceito, um acerto paga mais que qualquer aposta a partir de R$ 0,10, já com o corte.
    foreach ([9500 => 21, 9204 => 20, 5000 => 11] as $retorno => $palpites) {
        Jogos::de('cartas')->conferir(['palpites_max' => $palpites] + $regras['cartas'], $retorno);
        for ($aposta = 10; $aposta <= 5000; $aposta++) {
            assertTrue(intdiv($aposta * intdiv($retorno * 25, 100), 100 * $palpites) > $aposta, "{$retorno}, {$palpites} palpites, {$aposta} centavos");
        }
    }
    $premio = fn (array $troca) => ['premios' => [$troca + ['bicho' => 1, 'multiplicador' => 200, 'chance' => 100000]]];
    $recusa('raspadinha', ['valores' => [100, 100]], 'Valores da cartela');
    $recusa('raspadinha', ['premios' => []], 'Prêmios');
    $recusa('raspadinha', $premio(['multiplicador' => 100]), 'pague mais que 1 vez');
    $recusa('raspadinha', $premio(['chance' => 0]), 'Chance do prêmio');
    $recusa('raspadinha', $premio(['bicho' => 26]), 'Bicho do prêmio');
    $recusa('raspadinha', ['premios' => [$premio([])['premios'][0], $premio([])['premios'][0]]], 'bicho diferente');
    foreach ($regras as $nome => $regra) {
        assertTrue(Jogos::de($nome)->frase($regra) !== '', $nome);
        $entrada = ['bichos' => [1], 'modalidade' => 'milhar', 'palpites' => ['1234'], 'premio_inicial' => 1, 'premio_final' => 1, 'bombas' => 3];
        assertTrue(Jogos::de($nome)->exposicao($entrada, $regra, 9500) > 100, $nome);
        assertSameValue(1, Jogos::de($nome)->unidades($entrada), $nome);
    }
});
