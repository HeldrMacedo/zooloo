<?php

/** O que se pode jogar no site agora. Público. Contrato em docs/references/api-contract-site.md. */
class SiteJogoRestService
{
    /** Hora limite do sorteio, em São Paulo. */
    public const LIMITE = "to_char(ms.data_sorteio + e.hora_limite, 'YYYY-MM-DD\"T\"HH24:MI:SS\"-03:00\"')";

    /** Modalidade que o site oferece. `PS` e `DDCOMB` não são apurados. */
    private const ATIVA = "m.ativo = 'S' AND j.ativo = 'S' AND trim(j.abreviacao) NOT IN ('PS', 'DDCOMB')";

    /**
     * Jogos abertos e o próximo sorteio de cada um.
     *
     * @param array<mixed> $param
     * @return array{atualizado_em: string, jogos: list<array<string, mixed>>}
     */
    public static function catalogo($param): array
    {
        return self::responder('jogos', function (PDO $c, int $area, array $liberados): array {
            $jogos = [];
            $comModalidade = $c->query('SELECT DISTINCT j.filtro_banca FROM cad_modalidade m JOIN int_jogo j USING (jogo_id) WHERE ' . self::ATIVA)->fetchAll(PDO::FETCH_COLUMN);
            foreach (array_intersect($liberados, $comModalidade) as $jogo) {
                $sorteios = self::abertos($c, $area, $jogo);
                $jogos[] = ['jogo' => $jogo, 'nome' => self::nome($jogo), 'proximo' => $sorteios[0] ?? null];
            }
            return $jogos;
        });
    }

    /**
     * Sorteios que aceitam aposta, do mais próximo ao mais distante.
     *
     * @param array<mixed> $param `jogo`
     * @return array{atualizado_em: string, sorteios: list<array<string, mixed>>}
     */
    public static function sorteios($param): array
    {
        $jogo = self::jogo($param);
        return self::responder('sorteios', fn (PDO $c, int $area, array $liberados) => in_array($jogo, $liberados, true) ? self::abertos($c, $area, $jogo) : []);
    }

    /**
     * Modalidades ativas, com o que a tela precisa para montar a entrada. `multiplicador` é nulo quando muda conforme a extração.
     *
     * @param array<mixed> $param `jogo`
     * @return array{atualizado_em: string, modalidades: list<array<string, mixed>>}
     */
    public static function modalidades($param): array
    {
        $jogo = self::jogo($param);
        return self::responder('modalidades', function (PDO $c, int $area, array $liberados) use ($jogo): array {
            if (!in_array($jogo, $liberados, true)) {
                return [];
            }
            $linhas = SiteBanco::rodar(
                $c,
                "SELECT m.modalidade_id, m.apresentacao AS nome, j.descricao_grupo AS familia, trim(j.abreviacao) AS sigla, j.tamanho_max AS digitos,
                        COALESCE(j.qtd_colocacao_premio, 1) AS qtd_colocacao_premio, j.orientacao, m.multiplicador AS padrao, geral.multiplicador AS da_area,
                        EXISTS (SELECT 1 FROM cfg_area_cotacao x WHERE x.modalidade_id = m.modalidade_id AND x.area_id = :area AND x.extracao_id IS NOT NULL) AS por_extracao,
                        m.multiplicador_colocacao_01, m.multiplicador_colocacao_02, m.multiplicador_colocacao_03, m.qtd_dezenas_grade, m.qtd_max_palpites,
                        COALESCE(al.limite_palpite, m.limite_palpite) AS limite, m.valor_minimo_aposta, m.valor_minimo_premio,
                        (SELECT json_agg(em.extracao_id) FROM cfg_extracao_modalidade em WHERE em.modalidade_id = m.modalidade_id) AS so_nas,
                        (SELECT json_agg(DISTINCT em.extracao_id) FROM cfg_extracao_modalidade em) AS restritas
                   FROM cad_modalidade m JOIN int_jogo j USING (jogo_id)
                   LEFT JOIN LATERAL (SELECT ac.multiplicador FROM cfg_area_cotacao ac
                                       WHERE ac.modalidade_id = m.modalidade_id AND ac.area_id = :area AND ac.extracao_id IS NULL LIMIT 1) geral ON true
                   LEFT JOIN cfg_area_limite al ON al.modalidade_id = m.modalidade_id AND al.area_id = :area
                  WHERE " . self::ATIVA . " AND j.filtro_banca = :jogo
                  ORDER BY j.descricao_grupo, m.ordem, m.modalidade_id",
                ['area' => $area, 'jogo' => $jogo]
            )->fetchAll(PDO::FETCH_ASSOC);
            return array_map(fn (array $m) => [
                'modalidade_id' => (int) $m['modalidade_id'],
                'nome' => $m['nome'],
                'familia' => $m['familia'],
                'sigla' => $m['sigla'],
                'digitos' => (int) $m['digitos'],
                'qtd_colocacao_premio' => (int) $m['qtd_colocacao_premio'],
                'orientacao' => $m['orientacao'],
                // Na cartela, `multiplicador` guarda a quantidade de dezenas; o prêmio de cada faixa vem em `premios`.
                'dezenas' => $jogo === 1 ? null : ['marcar' => (int) $m['padrao'], 'grade' => (int) $m['qtd_dezenas_grade']],
                'multiplicador' => $jogo !== 1 || ($m['da_area'] === null && $m['por_extracao']) ? null : (float) ($m['da_area'] ?? $m['padrao']),
                'premios' => self::premios($jogo, $m),
                'max_palpites' => $m['qtd_max_palpites'] === null ? null : (int) $m['qtd_max_palpites'],
                'limite_centavos' => Dinheiro::de($m['limite'])->centavos() ?: null,
                'minimo_aposta_centavos' => Dinheiro::de($m['valor_minimo_aposta'])->centavos() ?: null,
                'minimo_premio_centavos' => Dinheiro::de($m['valor_minimo_premio'])->centavos() ?: null,
                // Extração com lista própria só aceita o que está nela; as demais aceitam tudo.
                'extracoes_recusadas' => array_values(array_diff(json_decode($m['restritas'] ?? '[]'), json_decode($m['so_nas'] ?? '[]'))),
                'cotados' => array_map(
                    fn (array $p) => ['palpite' => trim($p['palpite']), 'cotacao' => (float) $p['cotacao'], 'componente' => $p['componente']],
                    ModalidadeRestService::palpitesCotados($c, (int) $m['modalidade_id'], $m['sigla'])
                ),
            ], $linhas);
        });
    }

    /**
     * Multiplicador de cada faixa da cartela, do maior acerto para o menor. Com a 2ª zerada, a trigger paga a 3ª a quem acertou
     * todas menos uma (CartelaDezenas::pagaComAcertos).
     *
     * @param array<string, mixed> $m
     * @return list<float>
     */
    private static function premios(int $jogo, array $m): array
    {
        [$um, $dois, $tres] = array_map(fn (int $n) => (float) $m["multiplicador_colocacao_0{$n}"], [1, 2, 3]);
        return match ($jogo) {
            1 => [],
            4 => [$um],
            default => [$um, $dois ?: $tres, $tres],
        };
    }

    public static function nome(int $jogo): string
    {
        return $jogo === 1 ? 'Jogo do Bicho' : ModalidadeRestService::nomeDoJogo($jogo);
    }

    /** @param array<mixed> $param */
    public static function jogo(array $param): int
    {
        $jogo = $param['jogo'] ?? null;
        return is_int($jogo) && array_key_exists($jogo, SiteAposta::JOGOS) ? $jogo : throw new BusinessException('Jogo não encontrado.');
    }

    public static function agora(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format(DATE_ATOM);
    }

    /**
     * @param callable(PDO, int, list<int>): list<array<string, mixed>> $fn
     * @return array<string, mixed>
     */
    private static function responder(string $campo, callable $fn): array
    {
        return SiteBanco::transacao(function (PDO $c) use ($campo, $fn): array {
            [$area, $liberados] = [SiteAposta::area($c), SiteAposta::liberados($c)];
            return ['atualizado_em' => self::agora(), $campo => SiteAposta::lendoBanca($c, fn () => $fn($c, $area, $liberados))];
        });
    }

    /** @return list<array<string, mixed>> */
    private static function abertos(PDO $c, int $area, int $jogo): array
    {
        $lista = [];
        foreach (SorteioDisponibilidade::listarDatas($c, $area, $jogo) as $data) {
            foreach (SorteioDisponibilidade::listarAbertos($c, $area, $data, $jogo) as $s) {
                $lista[] = [
                    'sorteio_id' => (int) $s['sorteio_id'],
                    'extracao_id' => (int) $s['extracao_id'],
                    'extracao' => $s['extracao_descricao'],
                    'limite' => "{$s['data_sorteio']}T{$s['hora_limite']}-03:00",
                    'premios' => (int) $s['premiacao_maxima'],
                ];
            }
        }
        return $lista;
    }
}
