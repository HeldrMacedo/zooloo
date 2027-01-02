<?php

/** Configuração dos jogos gráficos, mudada só pelo painel. Cada mudança de chance, prêmio ou limite é uma versão nova da regra. */
class JogoConfig
{
    /** @return array<string, mixed> */
    public static function um(PDO $c, string $jogo, bool $travar = false): array
    {
        $linha = SiteBanco::linha($c, 'SELECT * FROM jogo WHERE jogo = ?' . ($travar ? ' FOR UPDATE' : ''), [$jogo]);
        return $linha === null ? throw new BusinessException('Jogo não encontrado.') : self::ler($linha);
    }

    /** @return list<array<string, mixed>> */
    public static function todos(PDO $c): array
    {
        return array_map(self::ler(...), $c->query('SELECT * FROM jogo ORDER BY ordem')->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Maior aposta desta opção, dividida em `$unidades`: o prêmio de cada uma não passa do teto. @param array<string, mixed> $config */
    public static function maximo(array $config, int $multiplicador, int $unidades = 1): int
    {
        return min($config['maximo_centavos'], intdiv($config['premio_maximo_centavos'] * 100 * $unidades, $multiplicador));
    }

    /**
     * Grava o que mudou. `$versao` é a da tela: se outro operador gravou no meio, recusa.
     *
     * @param array{ativo: bool, retorno: int, minimo_centavos: int, maximo_centavos: int, premio_maximo_centavos: int, regra: array<string, mixed>} $novo
     */
    public static function salvar(string $jogo, array $novo, int $versao): void
    {
        OperadorSite::exigir();
        SiteBanco::painel(function (PDO $c) use ($jogo, $novo, $versao): void {
            $atual = self::um($c, $jogo, true);
            if ($atual['versao'] !== $versao) {
                throw new BusinessException('O jogo mudou enquanto a tela estava aberta. Recarregue e confira.');
            }
            self::conferir($jogo, $novo);
            $mudou = [];
            foreach ($novo as $campo => $valor) {
                [$antes, $depois] = [self::texto($atual[$campo]), self::texto($valor)];
                if ($antes !== $depois) {
                    $mudou[$campo] = [$antes, $depois];
                }
            }
            if ($mudou === []) {
                return;
            }
            // Ligar e desligar não muda chance nem limite, mas conta: a tela de outro operador fica velha do mesmo jeito.
            SiteBanco::rodar(
                $c,
                'UPDATE jogo SET ativo = ?, retorno = ?, minimo_centavos = ?, maximo_centavos = ?, premio_maximo_centavos = ?, regra = ?, versao = versao + 1 WHERE jogo = ?',
                [$novo['ativo'] ? 't' : 'f', $novo['retorno'], $novo['minimo_centavos'], $novo['maximo_centavos'], $novo['premio_maximo_centavos'], json_encode($novo['regra'], JSON_THROW_ON_ERROR), $jogo]
            );
            foreach ($mudou as $campo => [$antes, $depois]) {
                OperadorSite::registrar($c, 'jogo', null, "{$jogo}: {$campo}, versão " . ($versao + 1), $antes, $depois);
            }
        });
    }

    /** @param array<string, mixed> $novo */
    private static function conferir(string $nome, array $novo): void
    {
        $jogo = Jogos::de($nome);
        if ($novo['retorno'] < 5000 || $novo['retorno'] > 9900) {
            throw new BusinessException('Retorno: informe de 50% a 99%.');
        }
        if ($novo['minimo_centavos'] < 10 || $novo['maximo_centavos'] < $novo['minimo_centavos'] || $novo['maximo_centavos'] > 100_000_00) {
            throw new BusinessException('Aposta: o mínimo começa em R$ 0,10 e não passa do máximo, que vai até R$ 100.000,00.');
        }
        if ($novo['premio_maximo_centavos'] < 100 || $novo['premio_maximo_centavos'] > 10_000_000_00) {
            throw new BusinessException('Prêmio máximo: informe de R$ 1,00 a R$ 10.000.000,00.');
        }
        if ($nome === 'roleta' && ($novo['regra']['sorteados'] ?? null) !== 1) {
            throw new BusinessException('A roleta para em um bicho por giro.');
        }
        $jogo->conferir($novo['regra'], $novo['retorno']);
        // O teto limita a aposta e não pode fechar uma opção. O Foguetinho para antes dele: basta cobrir a menor parada.
        $minimo = isset($novo['regra']['valores']) ? $novo['maximo_centavos'] : $novo['minimo_centavos'];
        $opcoes = $nome === 'foguetinho' ? [['nome' => 'Parar em 1,01x', 'multiplicador' => JogoFoguetinho::MINIMO]] : $jogo->opcoes($novo['regra'], $novo['retorno']);
        foreach ($opcoes as $o) {
            if (self::maximo($novo, $o['multiplicador']) < $minimo) {
                throw new BusinessException("Com este prêmio máximo, \"{$o['nome']}\" não aceita a aposta de " . Carteira::reais($minimo) . '. Aumente o prêmio máximo ou diminua a aposta.');
            }
        }
    }

    /** Jsonb não guarda a ordem das chaves: sem ordenar, salvar sem mudar nada viraria mudança. */
    private static function texto(mixed $valor): string
    {
        if (is_array($valor)) {
            $ordenar = function (array $v) use (&$ordenar): array {
                array_is_list($v) || ksort($v);
                return array_map(fn ($x) => is_array($x) ? $ordenar($x) : $x, $v);
            };
            return json_encode($ordenar($valor), JSON_THROW_ON_ERROR);
        }
        return is_bool($valor) ? ($valor ? 'S' : 'N') : (string) $valor;
    }

    /** @param array<string, mixed> $linha @return array<string, mixed> */
    private static function ler(array $linha): array
    {
        foreach (['retorno', 'minimo_centavos', 'maximo_centavos', 'premio_maximo_centavos', 'versao'] as $campo) {
            $linha[$campo] = (int) $linha[$campo];
        }
        return ['regra' => json_decode($linha['regra'], true, 16, JSON_THROW_ON_ERROR), 'nome' => Jogos::NOMES[$linha['jogo']]] + $linha;
    }
}
