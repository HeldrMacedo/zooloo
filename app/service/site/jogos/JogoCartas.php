<?php

use Random\Randomizer;

/**
 * Como o instantâneo do app: saem várias milhares, uma por prêmio, e a pessoa disputa com um ou mais palpites os prêmios que
 * escolher. A aposta se divide por igual entre cada palpite em cada prêmio, e cada acerto paga a parte dele. Sem a trava da banca.
 */
final class JogoCartas implements JogoImediato
{
    /** Formato do palpite, quantos resultados existem, como dizer e o que pedir. */
    public const MODALIDADES = [
        'milhar' => ['/^\d{4}$/D', 10000, 'Milhar', 'A milhar tem 4 dígitos.'],
        'centena' => ['/^\d{3}$/D', 1000, 'Centena', 'A centena tem 3 dígitos.'],
        'dezena' => ['/^\d{2}$/D', 100, 'Dezena', 'A dezena tem 2 dígitos.'],
        'grupo' => ['/^(0[1-9]|1\d|2[0-5])$/D', 25, 'Grupo', 'O grupo vai de 01 a 25.'],
    ];

    /** `rateado` só registra como a pessoa informou o valor: o total já vem pronto em `aposta_centavos`. */
    public function entrada(mixed $entrada, array $regra): array
    {
        $entrada = is_array($entrada) ? $entrada : [];
        $modalidade = $entrada['modalidade'] ?? null;
        if (!is_string($modalidade) || !in_array($modalidade, $regra['modalidades'], true)) {
            throw new BusinessException('Escolha a modalidade.');
        }
        $palpites = $entrada['palpites'] ?? null;
        if (!is_array($palpites) || $palpites === [] || !array_is_list($palpites)) {
            throw new BusinessException('Inclua pelo menos um palpite.');
        }
        if (count($palpites) > $regra['palpites_max']) {
            throw new BusinessException($regra['palpites_max'] === 1 ? 'Esta rodada aceita 1 palpite.' : "Esta rodada aceita até {$regra['palpites_max']} palpites.");
        }
        foreach ($palpites as $p) {
            if (!is_string($p) || !preg_match(self::MODALIDADES[$modalidade][0], $p)) {
                throw new BusinessException(self::MODALIDADES[$modalidade][3]);
            }
        }
        if (count(array_unique($palpites)) !== count($palpites)) {
            throw new BusinessException('Há palpite repetido.');
        }
        [$de, $ate] = [$entrada['premio_inicial'] ?? null, $entrada['premio_final'] ?? null];
        if (!is_int($de) || !is_int($ate) || $de < 1 || $de > $ate || $ate > $regra['cartas']) {
            throw new BusinessException("Escolha os prêmios, do 1º ao {$regra['cartas']}º.");
        }
        return ['modalidade' => $modalidade, 'palpites' => $palpites, 'premio_inicial' => $de, 'premio_final' => $ate, 'rateado' => ($entrada['rateado'] ?? false) === true];
    }

    /** As cartas do 1º ao último prêmio, já com o bicho e com quais ganharam: o site só as mostra. */
    public function sortear(Randomizer $acaso, array $entrada, array $regra, int $retorno): array
    {
        return ['cartas' => array_map(function (int $premio) use ($acaso, $entrada): array {
            $numero = sprintf('%04d', $acaso->getInt(0, 9999));
            return ['premio' => $premio, 'numero' => $numero, 'grupo' => self::grupo($numero), 'premiada' => self::acertou($entrada, $premio, $numero)];
        }, range(1, $regra['cartas']))];
    }

    /** Soma dos acertos, ainda por dividir por `unidades`. */
    public function multiplicador(array $entrada, array $segredo, array $regra, int $retorno): int
    {
        $acertos = count(array_filter($segredo['cartas'], fn (array $c) => self::acertou($entrada, $c['premio'], $c['numero'])));
        return $acertos * self::porAcerto($entrada['modalidade'], $retorno);
    }

    public function unidades(array $entrada): int
    {
        return count($entrada['palpites']) * ($entrada['premio_final'] - $entrada['premio_inicial'] + 1);
    }

    /** De uma carta: como no app, o teto vale para o prêmio de cada uma, e não para a soma delas. */
    public function exposicao(array $entrada, array $regra, int $retorno): int
    {
        return self::porAcerto($entrada['modalidade'], $retorno);
    }

    /** De um palpite num prêmio. */
    public function opcoes(array $regra, int $retorno): array
    {
        return array_map(fn (string $m) => [
            'id' => $m, 'nome' => self::MODALIDADES[$m][2], 'casos' => 1, 'total' => self::MODALIDADES[$m][1], 'multiplicador' => self::porAcerto($m, $retorno),
        ], $regra['modalidades']);
    }

    public function conferir(array $regra, int $retorno): void
    {
        $m = $regra['modalidades'] ?? null;
        if (!is_array($m) || $m === [] || !array_is_list($m) || array_diff($m, array_keys(self::MODALIDADES)) !== [] || count(array_unique($m)) !== count($m)) {
            throw new BusinessException('Escolha pelo menos uma modalidade.');
        }
        Jogos::inteiro($regra, 'cartas', 1, 10, 'Cartas por rodada');
        $palpites = Jogos::inteiro($regra, 'palpites_max', 1, 24, 'Máximo de palpites'); // com os 25 grupos, todo prêmio sairia
        foreach ($m as $modalidade) {
            // Folga de 10%: na menor aposta, R$ 0,10, o corte no centavo ainda deixa lucro para quem acerta uma carta.
            if ($palpites * 110 > self::porAcerto($modalidade, $retorno)) {
                throw new BusinessException("Com {$palpites} palpites de " . self::MODALIDADES[$modalidade][2] . ', quem acerta uma carta quase não ganha. Diminua o máximo de palpites ou aumente o retorno.');
            }
        }
    }

    public function frase(array $regra): string
    {
        return $regra['cartas'] === 1 ? 'Dê seus palpites e abra a carta: sai uma milhar.' : "Dê seus palpites e abra as cartas: saem {$regra['cartas']} milhares, uma por prêmio.";
    }

    private static function porAcerto(string $modalidade, int $retorno): int
    {
        return Jogos::multiplicador($retorno, 1, self::MODALIDADES[$modalidade][1]);
    }

    /** A dezena 00 é do grupo 25. */
    private static function grupo(string $numero): int
    {
        return intdiv(((int) substr($numero, -2) + 99) % 100, 4) + 1;
    }

    /** Palpites diferentes do mesmo tamanho: no máximo um acerta cada carta. @param array<string, mixed> $entrada */
    private static function acertou(array $entrada, int $premio, string $numero): bool
    {
        $certo = $entrada['modalidade'] === 'grupo' ? sprintf('%02d', self::grupo($numero)) : substr($numero, -strlen($entrada['palpites'][0]));
        return $premio >= $entrada['premio_inicial'] && $premio <= $entrada['premio_final'] && in_array($certo, $entrada['palpites'], true);
    }
}
