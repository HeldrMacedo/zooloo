<?php

/** Jogos gráficos. Contrato em docs/references/api-contract-site.md. */
class SiteInstantaneoRestService
{
    private const POR_PAGINA = 20;

    /**
     * Jogos ligados, com regra, limites, chance e retorno de cada opção.
     *
     * @param array<mixed> $param
     * @return list<array<string, mixed>>
     */
    public static function catalogo($param): array
    {
        $todos = SiteBanco::transacao(fn (PDO $c) => JogoConfig::todos($c));
        return array_values(array_map(function (array $j): array {
            $jogo = Jogos::de($j['jogo']);
            $opcoes = array_map(fn (array $o) => [
                'id' => $o['id'], 'nome' => $o['nome'], 'chance' => $o['casos'] / $o['total'] * 100, 'multiplicador' => $o['multiplicador'] / 100,
                // O que a opção devolve de verdade, depois do corte na segunda casa. Na raspadinha, a parte de cada prêmio.
                'retorno' => self::porcento($o['casos'] / $o['total'] * $o['multiplicador']),
                'maximo_centavos' => JogoConfig::maximo($j, $o['multiplicador']),
            ], $jogo->opcoes($j['regra'], $j['retorno']));
            $retornos = array_column($opcoes, 'retorno');
            return [
                'jogo' => $j['jogo'], 'nome' => $j['nome'], 'versao' => $j['versao'], 'frase' => $jogo->frase($j['regra']),
                // O da pior escolha, e não o configurado: é o que o jogo garante em média.
                'retorno' => $j['jogo'] === 'raspadinha' ? self::porcento(array_sum($retornos)) : min($retornos),
                'minimo_centavos' => $j['minimo_centavos'], 'maximo_centavos' => match ($j['jogo']) {
                    'foguetinho' => JogoConfig::maximo($j, JogoFoguetinho::MINIMO),
                    'cartas' => $j['maximo_centavos'], // o da opção é de um palpite num prêmio; a rodada soma vários
                    default => max(array_column($opcoes, 'maximo_centavos')),
                }, 'premio_maximo_centavos' => $j['premio_maximo_centavos'],
                'regra' => $j['regra'], 'opcoes' => $opcoes,
            ];
        }, array_filter($todos, fn (array $j) => $j['ativo'])));
    }

    /**
     * @param array<mixed> $param `jogo`, `entrada`, `aposta_centavos`, `versao` (a do catálogo mostrado) e `chave`
     * @return array<string, mixed> a rodada
     */
    public static function jogar($param): array
    {
        $chave = Carteira::chave($param['chave'] ?? null);
        return self::comConta($param, fn (PDO $c, int $u) => Rodada::jogar($c, $u, $param['jogo'] ?? null, $param['entrada'] ?? null, $param['aposta_centavos'] ?? null, $param['versao'] ?? null, $chave));
    }

    /** @param array<mixed> $param `id`, `casa` e `abertas` (opcional) @return array<string, mixed> a rodada */
    public static function abrir($param): array
    {
        return self::comConta($param, fn (PDO $c, int $u) => Rodada::abrir($c, $u, $param['id'] ?? null, $param['casa'] ?? null, $param['abertas'] ?? null));
    }

    /** @param array<mixed> $param `id` @return array<string, mixed> a rodada */
    public static function parar($param): array
    {
        Rodada::anotarParada((int) $param['_site']['usuario_id'], $param['id'] ?? null);
        return self::comConta($param, fn (PDO $c, int $u) => Rodada::parar($c, $u, $param['id'] ?? null));
    }

    /**
     * Rodada aberta do jogo, para continuar depois de uma queda; nulo se não há. Com `id`, aquela, aberta ou não. Com `chave`, a gravada com
     * ela, ou nulo: é como o site descobre, sem jogar de novo, se a resposta que se perdeu chegou a gravar. Espera um `jogar` em curso.
     *
     * @param array<mixed> $param `jogo`, `id` ou `chave`
     * @return array<string, mixed>|null
     */
    public static function atual($param): ?array
    {
        return self::comConta($param, function (PDO $c, int $u) use ($param): ?array {
            $id = $param['id'] ?? null;
            if (isset($param['chave'])) {
                $id = SiteBanco::rodar($c, 'SELECT rodada_id FROM rodada WHERE usuario_id = ? AND chave = ?', [$u, Carteira::chave($param['chave'])])->fetchColumn();
            } elseif ($id === null) {
                Jogos::de($param['jogo'] ?? null);
                $id = SiteBanco::rodar($c, 'SELECT rodada_id FROM rodada WHERE usuario_id = ? AND jogo = ? AND encerrado_em IS NULL', [$u, $param['jogo']])->fetchColumn();
            }
            return $id === false ? null : Rodada::seguir($c, $u, $id);
        });
    }

    /**
     * Rodadas encerradas, da mais nova para a mais antiga. `depois` é o `id` da última recebida.
     *
     * @param array<mixed> $param `jogo` e `depois` (opcional)
     * @return array{itens: list<array<string, mixed>>, proxima: ?int}
     */
    public static function historico($param): array
    {
        $depois = $param['depois'] ?? PHP_INT_MAX;
        Jogos::de($param['jogo'] ?? null);
        if (!is_int($depois)) {
            throw new BusinessException('Filtro inválido.');
        }
        $linhas = SiteBanco::transacao(fn (PDO $c) => Rodada::ler(
            $c,
            'usuario_id = ? AND jogo = ? AND rodada_id < ? AND encerrado_em IS NOT NULL ORDER BY rodada_id DESC LIMIT ' . (self::POR_PAGINA + 1),
            [(int) $param['_site']['usuario_id'], $param['jogo'], $depois]
        ));
        $itens = array_map(Rodada::mostrar(...), array_slice($linhas, 0, self::POR_PAGINA));
        return ['itens' => $itens, 'proxima' => count($linhas) > self::POR_PAGINA ? end($itens)['id'] : null];
    }

    /** Para baixo na segunda casa; a folga cobre a conta em ponto flutuante. */
    private static function porcento(float $valor): float
    {
        return floor($valor * 100 + 0.001) / 100;
    }

    /**
     * @template T
     * @param array<mixed> $param
     * @param callable(PDO, int): T $fn
     * @return T
     */
    private static function comConta(array $param, callable $fn)
    {
        return SiteBanco::transacao(function (PDO $c) use ($param, $fn) {
            SiteToken::travarSessao($c, $param['_site']);
            return $fn($c, (int) $param['_site']['usuario_id']);
        });
    }
}
