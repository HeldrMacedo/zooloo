<?php

/**
 * Palpite público: 5 milhares diferentes para um sorteio do Jogo do Bicho. Não é aposta e não tem edição. Os prazos vêm de
 * `site.parametro`; o instante, de quem chama.
 */
final class Palpite
{
    public const MILHARES = 5;
    public const FILTROS = ['em_alta', 'novos', 'acertaram', 'seguindo'];
    public const FECHADA = 'A comunidade está fechada no momento.';

    private const POR_PAGINA = 20;
    /** Palpite mais antigo não disputa o Em alta. */
    private const EM_ALTA = '48 hours';
    private const ISO = 'YYYY-MM-DD"T"HH24:MI:SS"-03:00"';
    private const HORA = "(ms.data_sorteio + e.hora_limite) AT TIME ZONE 'America/Sao_Paulo'";
    /** Sorteio do Jogo do Bicho aberto na área do site. O instantâneo não tem hora para palpitar. */
    private const ABERTOS = "FROM mov_sorteio ms JOIN cad_extracao e USING (extracao_id) JOIN cfg_area_extracao ae ON ae.extracao_id = e.extracao_id AND ae.area_id = :area AND ae.ativo
        WHERE ms.situacao = 'A' AND trim(COALESCE(ms.numeros_sorteados, '')) = '' AND e.ativo = 'S' AND e.filtro_banca = 1 AND e.extracao_instantanea <> 'S'
          AND " . self::HORA . ' >= CAST(:agora AS timestamptz) + make_interval(mins => CAST(:antes AS integer))';

    public static function exigirAtiva(PDO $c): void
    {
        if (!self::ativa($c)) {
            throw new BusinessException(self::FECHADA);
        }
    }

    public static function ativa(PDO $c): bool
    {
        return SiteBanco::linha($c, "SELECT 1 FROM parametro WHERE chave = 'comunidade_ativa' AND valor = 'S'") !== null;
    }

    /** Conta que participa: site e comunidade abertos, sem pausa nem bloqueio. A pausa também vale aqui: palpite chama para jogar. */
    public static function exigirParticipante(PDO $c, int $usuarioId): void
    {
        SiteConta::exigirAberto($c);
        self::exigirAtiva($c);
        $u = (array) SiteBanco::linha(
            $c,
            'SELECT u.confirmado_em IS NOT NULL AND u.bloqueado_em IS NULL AND u.excluido_em IS NULL AS ativa, u.pausado_ate > now() AS pausada, q.bloqueado_em IS NOT NULL AS bloqueado
               FROM usuario u LEFT JOIN palpiteiro q USING (usuario_id) WHERE u.usuario_id = ?',
            [$usuarioId]
        );
        if (!($u['ativa'] ?? false)) {
            throw new BusinessException('Confirme sua conta para participar.');
        }
        if ($u['pausada']) {
            throw new BusinessException('Sua conta está em pausa. A comunidade volta quando ela acabar.');
        }
        if ($u['bloqueado']) {
            throw new BusinessException('Seu perfil de palpiteiro está bloqueado. Fale com o suporte.');
        }
    }

    /**
     * Sorteios que aceitam palpite, do mais próximo ao mais distante. `limite` é a última hora para publicar.
     *
     * @return list<array<string, mixed>>
     */
    public static function sorteios(PDO $c, ?int $usuarioId, DateTimeImmutable $agora): array
    {
        $antes = Carteira::parametro($c, 'palpite_antecedencia_min');
        $linhas = SiteBanco::rodar(
            $c,
            "SELECT ms.sorteio_id, COALESCE(e.descricao_mobile, e.descricao) AS extracao, ms.data_sorteio::text AS data,
                    to_char(ms.data_sorteio + e.hora_limite - make_interval(mins => CAST(:antes AS integer)), '" . self::ISO . "') AS limite,
                    EXISTS (SELECT 1 FROM palpite p WHERE p.sorteio_id = ms.sorteio_id AND p.usuario_id = CAST(:usuario AS integer) AND p.excluido_em IS NULL) AS publicado
               " . self::ABERTOS . ' ORDER BY ms.data_sorteio, e.hora_limite, ms.sorteio_id',
            ['area' => SiteAposta::area($c), 'agora' => $agora->format(DATE_ATOM), 'antes' => $antes, 'usuario' => $usuarioId]
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn (array $s) => ['sorteio_id' => (int) $s['sorteio_id'], 'publicado' => (bool) $s['publicado']] + $s, $linhas);
    }

    /** Grava o palpite. O mesmo envio repetido devolve o que já existe. Chamar com a conta travada: o segundo envio espera ali. */
    public static function publicar(PDO $c, int $usuarioId, mixed $sorteio, mixed $milhares, DateTimeImmutable $agora): int
    {
        $milhares = self::milhares($milhares);
        self::exigirParticipante($c, $usuarioId);
        if (SiteBanco::linha($c, 'SELECT 1 FROM palpiteiro WHERE usuario_id = ?', [$usuarioId]) === null) {
            throw new BusinessException('Escolha seu nome de palpiteiro antes de publicar.');
        }
        if (!is_int($sorteio)) {
            throw new BusinessException('Escolha o sorteio.');
        }
        $ordenadas = $milhares;
        sort($ordenadas, SORT_STRING);
        $assinatura = implode(',', $ordenadas);
        $existe = SiteBanco::linha($c, 'SELECT palpite_id, assinatura FROM palpite WHERE usuario_id = ? AND sorteio_id = ? AND excluido_em IS NULL', [$usuarioId, $sorteio]);
        if ($existe !== null) {
            return $existe['assinatura'] === $assinatura ? (int) $existe['palpite_id'] : throw new BusinessException('Você já publicou um palpite para este sorteio.');
        }
        SiteAposta::travarSorteios($c, [$sorteio]);
        $aberto = SiteBanco::linha(
            $c,
            'SELECT 1 ' . self::ABERTOS . ' AND ms.sorteio_id = :sorteio',
            ['area' => SiteAposta::area($c), 'agora' => $agora->format(DATE_ATOM), 'antes' => Carteira::parametro($c, 'palpite_antecedencia_min'), 'sorteio' => $sorteio]
        );
        if ($aberto === null) {
            throw new BusinessException('Este sorteio não recebe mais palpites.');
        }
        // Palpite novo em sorteio já pontuado e reaberto pela banca: pontua de novo.
        SiteBanco::rodar($c, 'INSERT INTO palpite_sorteio AS s (sorteio_id) VALUES (?) ON CONFLICT (sorteio_id) DO UPDATE SET numeros = NULL WHERE s.numeros IS NOT NULL', [$sorteio]);
        $id = (int) SiteBanco::rodar(
            $c,
            // Apagar e publicar de novo o mesmo não tira o sinal de conta igual.
            'INSERT INTO palpite (usuario_id, sorteio_id, assinatura, endereco, criado_em, repetido)
             SELECT n.*, EXISTS (SELECT 1 FROM palpite p WHERE p.usuario_id = n.usuario_id AND p.sorteio_id = n.sorteio_id AND p.assinatura = n.assinatura AND p.repetido)
               FROM (SELECT CAST(? AS integer) AS usuario_id, CAST(? AS integer) AS sorteio_id, CAST(? AS char(24)) AS assinatura, CAST(? AS varchar) AS endereco, CAST(? AS timestamptz) AS criado_em) n
             RETURNING palpite_id',
            [$usuarioId, $sorteio, $assinatura, SiteLimite::endereco() ?: null, $agora->format(DATE_ATOM)]
        )->fetchColumn();
        foreach ($milhares as $i => $milhar) {
            SiteBanco::rodar($c, 'INSERT INTO palpite_milhar (palpite_id, ordem, milhar) VALUES (?, ?, ?)', [$id, $i + 1, $milhar]);
        }
        return $id;
    }

    /** Apaga o próprio palpite, dentro do prazo e do limite do dia. Chamar com a conta travada. */
    public static function excluir(PDO $c, int $usuarioId, mixed $id, DateTimeImmutable $agora): void
    {
        $p = is_int($id) ? SiteBanco::linha($c, 'SELECT criado_em, excluido_em FROM palpite WHERE palpite_id = ? AND usuario_id = ? FOR UPDATE', [$id, $usuarioId]) : null;
        if ($p === null) {
            throw new BusinessException('Palpite não encontrado.');
        }
        if ($p['excluido_em'] !== null) {
            return;
        }
        $minutos = Carteira::parametro($c, 'palpite_apagar_min');
        if ($agora->getTimestamp() - (new DateTimeImmutable($p['criado_em']))->getTimestamp() > $minutos * 60) {
            throw new BusinessException("O palpite só pode ser apagado até {$minutos} " . ($minutos === 1 ? 'minuto' : 'minutos') . ' depois de publicado.');
        }
        $maximo = Carteira::parametro($c, 'palpite_apagar_dia');
        $hoje = $agora->setTimezone(new DateTimeZone('America/Sao_Paulo'))->setTime(0, 0);
        $apagados = (int) SiteBanco::rodar($c, 'SELECT count(*) FROM palpite WHERE usuario_id = ? AND excluido_em >= ?', [$usuarioId, $hoje->format(DATE_ATOM)])->fetchColumn();
        if ($apagados >= $maximo) {
            throw new BusinessException("Você já apagou {$maximo} " . ($maximo === 1 ? 'palpite' : 'palpites') . ' hoje.');
        }
        SiteBanco::rodar($c, 'UPDATE palpite SET excluido_em = ? WHERE palpite_id = ?', [$agora->format(DATE_ATOM), $id]);
    }

    /** Antes de a conta sair, com os palpites: quem publicou igual do mesmo endereço continua sinalizado, sem guardar com quem. */
    public static function sinalizarIguais(PDO $c, int $usuarioId): void
    {
        SiteBanco::rodar(
            $c,
            'UPDATE palpite o SET repetido = true FROM palpite p WHERE p.usuario_id = ? AND p.excluido_em IS NULL AND o.sorteio_id = p.sorteio_id AND o.assinatura = p.assinatura
                AND o.endereco = p.endereco AND o.usuario_id <> p.usuario_id',
            [$usuarioId]
        );
    }

    /** Curte ou descurte. Repetir não muda nada. */
    public static function curtir(PDO $c, int $usuarioId, mixed $id, bool $curtir): void
    {
        $existe = is_int($id) && SiteBanco::linha($c, 'SELECT 1 FROM palpite p ' . Palpiteiro::JOIN . ' WHERE p.palpite_id = ? AND p.excluido_em IS NULL AND p.oculto_em IS NULL', [$id]) !== null;
        if (!$existe) {
            throw new BusinessException('Palpite não encontrado.');
        }
        SiteBanco::rodar($c, $curtir ? 'INSERT INTO curtida (palpite_id, usuario_id) VALUES (?, ?) ON CONFLICT DO NOTHING' : 'DELETE FROM curtida WHERE palpite_id = ? AND usuario_id = ?', [$id, $usuarioId]);
    }

    /**
     * Vinte por vez, do mais novo para o mais antigo. O Em alta é uma página só, por curtidas.
     *
     * @param ?int $autor só os deste perfil
     * @return array{itens: list<array<string, mixed>>, proxima: ?int}
     */
    public static function feed(PDO $c, string $filtro, ?int $leitor, ?int $depois, ?int $autor, DateTimeImmutable $agora): array
    {
        $onde = ['p.excluido_em IS NULL', 'p.oculto_em IS NULL'];
        $valores = [];
        if ($autor !== null) {
            $onde[] = 'p.usuario_id = :autor';
            $valores['autor'] = $autor;
        }
        if ($filtro === 'acertaram') {
            $onde[] = 'p.pontos > 0';
        } elseif ($filtro === 'seguindo') {
            $onde[] = 'EXISTS (SELECT 1 FROM seguidor s WHERE s.seguido_id = p.usuario_id AND s.usuario_id = :leitor)';
            $valores['leitor'] = $leitor;
        }
        $ordem = 'p.palpite_id DESC';
        if ($filtro === 'em_alta') {
            $onde[] = "p.criado_em > CAST(:agora AS timestamptz) - interval '" . self::EM_ALTA . "'";
            $valores['agora'] = $agora->format(DATE_ATOM);
            $ordem = '(SELECT count(*) FROM curtida k WHERE k.palpite_id = p.palpite_id) DESC, p.palpite_id DESC';
        } elseif ($depois !== null) {
            $onde[] = 'p.palpite_id < :depois';
            $valores['depois'] = $depois;
        }
        $ids = SiteBanco::rodar(
            $c,
            'SELECT p.palpite_id FROM palpite p ' . Palpiteiro::JOIN . ' WHERE ' . implode(' AND ', $onde) . " ORDER BY {$ordem} LIMIT " . (self::POR_PAGINA + 1),
            $valores
        )->fetchAll(PDO::FETCH_COLUMN);
        $pagina = array_map('intval', array_slice($ids, 0, self::POR_PAGINA));
        return ['itens' => self::ler($c, $pagina, $leitor, $agora), 'proxima' => $filtro !== 'em_alta' && count($ids) > self::POR_PAGINA ? end($pagina) : null];
    }

    /**
     * Palpites na ordem dos números, como o site mostra.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public static function ler(PDO $c, array $ids, ?int $leitor, DateTimeImmutable $agora): array
    {
        if ($ids === []) {
            return [];
        }
        $lista = implode(',', $ids);
        $linhas = SiteBanco::rodar(
            $c,
            "SELECT p.palpite_id AS id, p.usuario_id, q.nome AS palpiteiro, p.sorteio_id, COALESCE(e.descricao_mobile, e.descricao) AS extracao, ms.data_sorteio::text AS data,
                    to_char(p.criado_em AT TIME ZONE 'America/Sao_Paulo', '" . self::ISO . "') AS criado_em, extract(epoch FROM p.criado_em)::bigint AS criado, p.pontos, x.numeros,
                    ms.situacao = 'A' AND " . self::HORA . " > CAST(:agora AS timestamptz) AS aberto,
                    (SELECT json_agg(json_build_object('milhar', m.milhar, 'nivel', m.nivel, 'colocacao', m.colocacao, 'vezes', m.vezes) ORDER BY m.ordem)
                       FROM palpite_milhar m WHERE m.palpite_id = p.palpite_id) AS milhares,
                    (SELECT count(*) FROM curtida k WHERE k.palpite_id = p.palpite_id) AS curtidas,
                    EXISTS (SELECT 1 FROM curtida k WHERE k.palpite_id = p.palpite_id AND k.usuario_id = CAST(:leitor AS integer)) AS curtido
               FROM palpite p JOIN palpiteiro q USING (usuario_id) JOIN mov_sorteio ms USING (sorteio_id) JOIN cad_extracao e USING (extracao_id) LEFT JOIN palpite_sorteio x USING (sorteio_id)
              WHERE p.palpite_id IN ({$lista}) ORDER BY array_position(ARRAY[{$lista}]::bigint[], p.palpite_id)",
            ['agora' => $agora->format(DATE_ATOM), 'leitor' => $leitor]
        )->fetchAll(PDO::FETCH_ASSOC);
        $prazo = Carteira::parametro($c, 'palpite_apagar_min') * 60;
        return array_map(function (array $p) use ($leitor, $agora, $prazo): array {
            $proprio = (int) $p['usuario_id'] === $leitor;
            return [
                'id' => (int) $p['id'], 'palpiteiro' => $p['palpiteiro'], 'proprio' => $proprio, 'sorteio_id' => (int) $p['sorteio_id'], 'extracao' => $p['extracao'], 'data' => $p['data'],
                'criado_em' => $p['criado_em'], 'aberto' => (bool) $p['aberto'], 'milhares' => array_map(self::detalhar(...), json_decode($p['milhares'], true)),
                // Nulo: sem resultado. Falso: o sorteio foi encerrado sem números, e não vale ponto.
                'realizado' => $p['pontos'] === null ? null : trim((string) $p['numeros']) !== '', 'pontos' => $p['pontos'] === null ? null : (int) $p['pontos'],
                'curtidas' => (int) $p['curtidas'], 'curtido' => (bool) $p['curtido'], 'pode_apagar' => $proprio && $agora->getTimestamp() - (int) $p['criado'] <= $prazo,
            ];
        }, $linhas);
    }

    /** @param array{milhar: string, nivel: ?string, colocacao: ?int, vezes: int} $m @return array<string, mixed> */
    private static function detalhar(array $m): array
    {
        return $m + ['grupo' => ResultadoSorteio::grupo($m['milhar']), 'pontos' => Pontuacao::PONTOS[$m['nivel']] ?? 0];
    }

    /** @return list<string> */
    private static function milhares(mixed $valor): array
    {
        $certas = is_array($valor) ? array_filter($valor, fn ($m) => is_string($m) && preg_match('/^\d{4}$/D', $m)) : [];
        if (count($certas) !== self::MILHARES || count((array) $valor) !== self::MILHARES || count(array_unique($certas)) !== self::MILHARES) {
            throw new BusinessException('Informe 5 milhares diferentes, com 4 números cada uma.');
        }
        return array_values($certas);
    }
}
