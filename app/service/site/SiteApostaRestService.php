<?php

/** Apostas da própria pessoa. Contrato em docs/references/api-contract-site.md. */
class SiteApostaRestService
{
    private const POR_PAGINA = 20;
    private const SITUACOES = ['aberta', 'premiada', 'nao_premiada', 'cancelada'];
    private const ISO = 'YYYY-MM-DD"T"HH24:MI:SS"-03:00"';

    /** Uma linha por aposta. Aberta: falta o resultado de pelo menos um sorteio. */
    private const APOSTAS = "
        SELECT a.jb_id AS id, to_char(a.criado_em AT TIME ZONE 'America/Sao_Paulo', '" . self::ISO . "') AS criada_em,
               round(j.total_bilhete * 100)::bigint AS total_centavos, a.lancamento_id IS NULL AS brinde, i.premio AS premio_centavos, i.itens, i.sorteios, i.jogos,
               CASE WHEN j.cancelado = 'S' THEN 'cancelada' WHEN i.falta THEN 'aberta' WHEN i.premio > 0 THEN 'premiada' ELSE 'nao_premiada' END AS situacao,
               to_char(j.data_cancelamento, '" . self::ISO . "') AS cancelada_em
          FROM aposta_usuario a JOIN mov_jb j USING (jb_id)
          JOIN LATERAL (SELECT count(*) AS itens, count(DISTINCT js.sorteio_id) AS sorteios, bool_or(ap.numeros IS NULL) AS falta,
                               COALESCE(sum(p.premio_centavos), 0)::bigint AS premio, json_agg(DISTINCT e.filtro_banca) AS jogos
                          FROM mov_jb_sorteio js JOIN mov_sorteio s USING (sorteio_id) JOIN cad_extracao e USING (extracao_id)
                          LEFT JOIN sorteio_apurado ap USING (sorteio_id) LEFT JOIN aposta_premio p USING (jb_sorteio_id) WHERE js.jb_id = a.jb_id) i ON true
         WHERE a.usuario_id = :usuario";

    /**
     * @param array<mixed> $param `itens`
     * @return array<string, mixed>
     */
    public static function validar($param): array
    {
        return SiteBanco::transacao(fn (PDO $c) => SiteAposta::validar($c, self::usuario($param), $param['itens'] ?? null));
    }

    /**
     * @param array<mixed> $param `chave`, `itens`
     * @return array<string, mixed> a aposta, como em `detalhe`
     */
    public static function registrar($param): array
    {
        $chave = Carteira::chave($param['chave'] ?? null);
        return self::ler(self::usuario($param), SiteBanco::transacao(function (PDO $c) use ($param, $chave): int {
            SiteToken::travarSessao($c, $param['_site']);
            return SiteAposta::registrar($c, self::usuario($param), $param['itens'] ?? null, $chave);
        }));
    }

    /**
     * Aposta gravada com a chave, ou nulo: é como o site descobre se a resposta que se perdeu chegou a gravar.
     * Espera a conta: um `registrar` ainda em curso termina antes da resposta.
     *
     * @param array<mixed> $param `chave`
     * @return array<string, mixed>|null
     */
    public static function porChave($param): ?array
    {
        $chave = Carteira::chave($param['chave'] ?? null);
        $id = SiteBanco::transacao(function (PDO $c) use ($param, $chave): ?int {
            SiteToken::travarSessao($c, $param['_site']);
            return SiteBanco::linha($c, 'SELECT jb_id FROM aposta_usuario WHERE usuario_id = ? AND chave = ?', [self::usuario($param), $chave])['jb_id'] ?? null;
        });
        return $id === null ? null : self::ler(self::usuario($param), $id);
    }

    /**
     * Da mais nova para a mais antiga. `depois` é o `id` da última recebida.
     *
     * @param array<mixed> $param `situacao` e `depois`, opcionais
     * @return array{itens: list<array<string, mixed>>, proxima: ?int}
     */
    public static function lista($param): array
    {
        [$situacao, $depois] = [$param['situacao'] ?? null, $param['depois'] ?? null];
        if (($situacao !== null && !in_array($situacao, self::SITUACOES, true)) || ($depois !== null && !is_int($depois))) {
            throw new BusinessException('Filtro inválido.');
        }
        SiteApuracao::rodar(false);
        $filtros = ['usuario' => self::usuario($param)];
        $onde = 'true';
        if ($situacao !== null) {
            $onde .= ' AND situacao = :situacao';
            $filtros['situacao'] = $situacao;
        }
        if ($depois !== null) {
            $onde .= ' AND id < :depois';
            $filtros['depois'] = $depois;
        }
        $linhas = SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
            $c,
            'SELECT * FROM (' . self::APOSTAS . ") x WHERE {$onde} ORDER BY id DESC LIMIT " . (self::POR_PAGINA + 1),
            $filtros
        )->fetchAll(PDO::FETCH_ASSOC));
        $itens = array_map([self::class, 'resumo'], array_slice($linhas, 0, self::POR_PAGINA));
        return ['itens' => $itens, 'proxima' => count($linhas) > self::POR_PAGINA ? end($itens)['id'] : null];
    }

    /**
     * @param array<mixed> $param `id`
     * @return array<string, mixed>
     */
    public static function detalhe($param): array
    {
        SiteApuracao::rodar(false);
        return self::ler(self::usuario($param), self::id($param));
    }

    /**
     * Itens da aposta como foram feitos, para voltar ao carrinho. Quando todos foram divididos entre as mesmas extrações,
     * `ratear_extracoes` é verdadeiro e o valor é o que será dividido de novo.
     *
     * @param array<mixed> $param `id`
     * @return array<string, mixed>
     */
    public static function repetir($param): array
    {
        $r = SiteBanco::transacao(function (PDO $c) use ($param): array {
            $linhas = SiteBanco::rodar(
                $c,
                'SELECT js.*, j.filtro_banca, j.ativo AS jogo_ativo, m.ativo AS modalidade_ativa, trim(j.abreviacao) AS sigla, COALESCE(j.qtd_colocacao_premio, 1) AS qtd_colocacao_premio
                   FROM mov_jb_sorteio js JOIN aposta_usuario a USING (jb_id) JOIN cad_modalidade m USING (modalidade_id) JOIN int_jogo j USING (jogo_id)
                  WHERE a.jb_id = ? AND a.usuario_id = ? AND js.valor_digitado IS NOT NULL ORDER BY js.jb_sorteio_id',
                [self::id($param), self::usuario($param)]
            )->fetchAll(PDO::FETCH_ASSOC);
            return $linhas === [] ? throw new BusinessException('Aposta não encontrada.') : BilheteRestService::repetirDigitado($linhas, SiteAposta::area($c));
        });
        return [
            'itens' => array_map(fn (array $i) => [
                'jogo' => $i['filtro_banca'], 'modalidade_id' => $i['modalidade_id'], 'palpites' => $i['palpites'], 'colocacao_inicial' => $i['colocacao_inicial'],
                'colocacao_final' => $i['colocacao_final'], 'valor_centavos' => Dinheiro::de($i['valor_palpite'])->centavos(), 'rateado' => $i['rateado'],
            ], $r['itens']),
            'ratear_extracoes' => (bool) $r['ratear_extracoes'],
            'ignorados' => $r['ignorados'],
            // Os textos são do app do vendedor.
            'avisos' => str_replace(['antes de vender', 'venda original'], ['antes de apostar', 'aposta original'], $r['avisos']),
        ];
    }

    /**
     * @param array<mixed> $param `id`
     * @return array<string, mixed>
     */
    public static function cancelar($param): array
    {
        $id = self::id($param);
        SiteBanco::transacao(function (PDO $c) use ($param, $id): void {
            SiteToken::travarSessao($c, $param['_site']);
            SiteAposta::cancelar($c, self::usuario($param), $id);
        });
        return self::ler(self::usuario($param), $id);
    }

    /** Aposta da própria pessoa; de outra, é como se não existisse. @return array<string, mixed> */
    public static function ler(int $usuario, int $id): array
    {
        return SiteBanco::transacao(function (PDO $c) use ($usuario, $id): array {
            $c->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); // resumo e itens do mesmo crédito
            $a = SiteBanco::linha($c, self::APOSTAS . ' AND a.jb_id = :id', ['usuario' => $usuario, 'id' => $id]) ?? throw new BusinessException('Aposta não encontrada.');
            $linhas = SiteBanco::rodar(
                $c,
                "SELECT js.*, m.apresentacao, trim(j.abreviacao) AS sigla, j.filtro_banca, COALESCE(e.descricao_mobile, e.descricao) AS extracao,
                        ap.numeros AS numeros_apurados, ap.numeros = COALESCE(ms.numeros_sorteados, '') AS em_dia, " . SiteJogoRestService::LIMITE . " AS limite, COALESCE(p.premio_centavos, 0) AS premio_centavos, g.acertos
                   FROM mov_jb_sorteio js JOIN cad_modalidade m USING (modalidade_id) JOIN int_jogo j USING (jogo_id)
                   JOIN mov_sorteio ms USING (sorteio_id) JOIN cad_extracao e USING (extracao_id)
                   LEFT JOIN sorteio_apurado ap USING (sorteio_id) LEFT JOIN aposta_premio p USING (jb_sorteio_id)
                   LEFT JOIN LATERAL (
                        SELECT json_agg(json_build_object('palpite', trim(b.palpite), 'colocacoes', array_remove(ARRAY[" . self::ganhou() . "], NULL)) ORDER BY b.jb_palpites_id) AS acertos
                          FROM mov_jb_sort_palpite b WHERE b.jb_sorteio_id = js.jb_sorteio_id AND b.ganhou_premio_total > 0) g ON true
                  WHERE js.jb_id = ? ORDER BY js.jb_sorteio_id",
                [$id]
            )->fetchAll(PDO::FETCH_ASSOC);
            $sorteios = array_values(array_unique(array_column($linhas, 'sorteio_id')));
            return self::resumo($a) + [
                'pode_cancelar' => $a['situacao'] === 'aberta' && SiteAposta::cancelavel($c, $sorteios),
                'itens' => array_map([self::class, 'item'], $linhas),
            ];
        });
    }

    /**
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private static function resumo(array $a): array
    {
        return [
            'id' => (int) $a['id'], 'criada_em' => $a['criada_em'], 'situacao' => $a['situacao'], 'total_centavos' => (int) $a['total_centavos'],
            'premio_centavos' => (int) $a['premio_centavos'], 'cancelada_em' => $a['cancelada_em'], 'brinde' => (bool) $a['brinde'], 'quantidade' => (int) $a['itens'], 'sorteios' => (int) $a['sorteios'],
            'jogos' => array_map([SiteJogoRestService::class, 'nome'], json_decode($a['jogos'])),
        ];
    }

    /**
     * @param array<string, mixed> $i
     * @return array<string, mixed>
     */
    private static function item(array $i): array
    {
        $palpites = explode(',', $i['palpites']);
        $jogo = (int) $i['filtro_banca'];
        // O resultado aparece junto com o prêmio, e não quando a banca lança.
        $apurado = $i['numeros_apurados'] !== null;
        $numeros = $apurado ? ResultadoSorteio::numeros($i['numeros_apurados'], $jogo) : [];
        return [
            'id' => (int) $i['jb_sorteio_id'], 'jogo' => $jogo, 'modalidade_id' => (int) $i['modalidade_id'], 'modalidade' => $i['apresentacao'], 'palpites' => $palpites,
            'colocacao_inicial' => (int) $i['colocao_inicial'], 'colocacao_final' => (int) $i['colocao_final'], 'rateado' => (bool) $i['rateado'],
            'total_centavos' => Dinheiro::de($i['total_sorteio'])->centavos(), 'brinde' => Dinheiro::de($i['total_sorteio'])->ehZero(),
            'previsao_centavos' => Dinheiro::de($i['previsao_premio'])->centavos(), 'premio_centavos' => (int) $i['premio_centavos'],
            'extracao' => $i['extracao'], 'limite' => $i['limite'], 'apurado' => $apurado, 'numeros' => $numeros,
            // Jogo do Bicho: o que ganhou e em qual prêmio. Cartela: dezenas marcadas que saíram, ganhando ou não.
            // Os acertos são da banca; os números, do crédito. Entre a correção e a diferença lançada, não combinam.
            'acertos' => $jogo === 1 && $apurado && $i['em_dia'] ? json_decode($i['acertos'] ?? '[]', true) : [],
            'dezenas_certas' => $jogo === 1 ? [] : array_values(array_intersect($palpites, array_column($numeros, 'numero'))),
        ];
    }

    private static function ganhou(): string
    {
        return implode(', ', array_map(fn (int $n) => sprintf("CASE WHEN b.ganhou_colocacao_%02d = 'S' THEN %d END", $n, $n), range(1, 10)));
    }

    /** @param array<mixed> $param */
    private static function id(array $param): int
    {
        return is_int($param['id'] ?? null) ? $param['id'] : throw new BusinessException('Aposta não encontrada.');
    }

    /** @param array<mixed> $param */
    private static function usuario(array $param): int
    {
        return (int) $param['_site']['usuario_id'];
    }
}
