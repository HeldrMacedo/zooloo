<?php

/**
 * Ranking de segunda a domingo, pela data do sorteio em São Paulo. A semana corrente é calculada; a fechada fica gravada, com o
 * prêmio, e uma correção de resultado depois disso muda só os pontos do palpite. Empate divide a posição, e cada um recebe o prêmio dela.
 */
final class Ranking
{
    private const TRAVA = 20270102;
    private const HORA_FECHA = 12;
    private const PREMIADAS = 3;
    private const NO_SITE = 50;

    /** Pontos da semana, só de sorteio encerrado: o que a banca reabriu perde os pontos antigos. Fica de fora quem não pontuou, perfil ou conta bloqueada e palpite apagado ou oculto. */
    private const SOMA = 'SELECT p.usuario_id, q.nome, sum(p.pontos)::int AS pontos, sum(p.milhares)::int AS milhares, sum(p.centenas)::int AS centenas,
            rank() OVER (ORDER BY sum(p.pontos) DESC, sum(p.milhares) DESC, sum(p.centenas) DESC)::int AS posicao
        FROM palpite p JOIN mov_sorteio ms USING (sorteio_id) ' . Palpiteiro::JOIN . '
       WHERE ms.data_sorteio >= CAST(:semana AS date) AND ms.data_sorteio < CAST(:semana AS date) + 7 AND ms.situacao = \'F\' AND p.excluido_em IS NULL AND p.oculto_em IS NULL
       GROUP BY p.usuario_id, q.nome HAVING sum(p.pontos) > 0';

    /** A segunda-feira da semana do instante. */
    public static function semana(DateTimeImmutable $agora): string
    {
        $dia = $agora->setTimezone(new DateTimeZone('America/Sao_Paulo'));
        return $dia->modify('-' . ((int) $dia->format('N') - 1) . ' days')->format('Y-m-d');
    }

    public static function fechaEm(string $semana): DateTimeImmutable
    {
        return (new DateTimeImmutable($semana, new DateTimeZone('America/Sao_Paulo')))->modify('+7 days')->setTime(self::HORA_FECHA, 0);
    }

    /** @return array<string, mixed> */
    public static function ler(PDO $c, string $semana, ?int $leitor): array
    {
        $fechada = SiteBanco::linha($c, 'SELECT 1 FROM ranking_fechamento WHERE semana = ? AND fechado_em IS NOT NULL', [$semana]) !== null;
        // Bloqueado depois do fechamento também sai da lista; a posição dos outros não muda.
        $base = $fechada
            ? 'SELECT p.usuario_id, q.nome, p.pontos, p.milhares, p.centenas, p.posicao, p.premio_tipo, p.premio_centavos, p.situacao FROM ranking_semana p ' . Palpiteiro::JOIN . ' WHERE p.semana = :semana'
            : self::SOMA;
        $linhas = SiteBanco::rodar(
            $c,
            "WITH r AS ({$base}) SELECT * FROM (SELECT r.*, row_number() OVER (ORDER BY posicao, lower(nome)) AS ordem FROM r) x
              WHERE ordem <= " . self::NO_SITE . ' OR usuario_id = CAST(:leitor AS integer) ORDER BY ordem',
            ['semana' => $semana, 'leitor' => $leitor]
        )->fetchAll(PDO::FETCH_ASSOC);
        $mostrar = fn (array $l) => ['nome' => $l['nome'], 'posicao' => (int) $l['posicao'], 'pontos' => (int) $l['pontos'], 'milhares' => (int) $l['milhares'], 'centenas' => (int) $l['centenas'],
            'proprio' => (int) $l['usuario_id'] === $leitor];
        $meu = array_values(array_filter($linhas, fn (array $l) => (int) $l['usuario_id'] === $leitor))[0] ?? null;
        return [
            'semana' => $semana,
            'ate' => (new DateTimeImmutable($semana))->modify('+6 days')->format('Y-m-d'),
            'fechada' => $fechada,
            'fecha_em' => self::fechaEm($semana)->format(DATE_ATOM),
            'premios' => $fechada ? [] : self::premios($c, $semana),
            'itens' => array_map($mostrar, array_values(array_filter($linhas, fn (array $l) => (int) $l['ordem'] <= self::NO_SITE))),
            // Só a própria pessoa vê se ganhou o quê, e se o prêmio espera revisão.
            'meu' => $meu === null ? null : $mostrar($meu) + ['premio' => !$fechada || $meu['situacao'] === 'sem_premio' ? null
                : ['tipo' => $meu['premio_tipo'], 'valor_centavos' => (int) $meu['premio_centavos'], 'situacao' => $meu['situacao']]],
        ];
    }

    /** @return array{posicao: int, pontos: int}|null */
    public static function posicao(PDO $c, string $semana, int $usuarioId): ?array
    {
        $l = SiteBanco::linha($c, 'SELECT posicao, pontos FROM (' . self::SOMA . ') r WHERE usuario_id = :usuario', ['semana' => $semana, 'usuario' => $usuarioId]);
        return $l === null ? null : ['posicao' => (int) $l['posicao'], 'pontos' => (int) $l['pontos']];
    }

    /**
     * Prêmio de cada posição, sem as que não têm: o configurado ou, na semana vencida que espera resultado, o que valia quando ela venceu.
     *
     * @return list<array{posicao: int, tipo: string, valor_centavos: int}>
     */
    public static function premios(PDO $c, string $semana): array
    {
        $guardado = SiteBanco::rodar($c, 'SELECT premios FROM ranking_fechamento WHERE semana = ?', [$semana])->fetchColumn();
        if (is_string($guardado)) {
            return json_decode($guardado, true, 512, JSON_THROW_ON_ERROR);
        }
        $p = $c->query("SELECT chave, valor FROM parametro WHERE chave LIKE 'premio\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
        $premios = [];
        foreach (range(1, self::PREMIADAS) as $posicao) {
            $tipo = $p["premio_{$posicao}_tipo"] ?? 'nenhum';
            if ($tipo !== 'nenhum') {
                $premios[] = ['posicao' => $posicao, 'tipo' => $tipo, 'valor_centavos' => (int) $p["premio_{$posicao}_valor"]];
            }
        }
        return $premios;
    }

    /**
     * Fecha as semanas vencidas, da mais antiga à mais nova, e premia. Repetível, e uma execução por vez. Espera a semana que ainda tem
     * sorteio aberto ou resultado sem pontuar. Com a comunidade fechada, não fecha nem premia.
     *
     * @return array{fechadas: list<string>, esperando: list<string>}
     */
    public static function fechar(?DateTimeImmutable $agora = null): array
    {
        $agora ??= new DateTimeImmutable();
        $semanas = SiteBanco::transacao(fn (PDO $c) => Palpite::ativa($c) ? self::vencidas($c, $agora) : []);
        $fechadas = $esperando = [];
        foreach ($semanas as $semana) {
            $ganhadores = SiteBanco::transacao(fn (PDO $c) => self::fecharSemana($c, $semana, $agora));
            if ($ganhadores === null) {
                $esperando[] = $semana;
                continue;
            }
            $fechadas[] = $semana;
            array_map(fn (int $id) => self::avisar($id, $semana), $ganhadores);
        }
        return ['fechadas' => $fechadas, 'esperando' => $esperando];
    }

    /** Semanas com palpite que já deviam ter fechado. @return list<string> */
    public static function vencidas(PDO $c, DateTimeImmutable $agora): array
    {
        $abertas = $c->query(
            "SELECT DISTINCT date_trunc('week', ms.data_sorteio)::date::text FROM palpite_sorteio s JOIN mov_sorteio ms USING (sorteio_id)
              WHERE NOT EXISTS (SELECT 1 FROM ranking_fechamento f WHERE f.semana = date_trunc('week', ms.data_sorteio)::date AND f.fechado_em IS NOT NULL) ORDER BY 1"
        )->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter($abertas, fn (string $s) => self::fechaEm($s) <= $agora));
    }

    /**
     * `$semEsperar`: sorteio ainda aberto conta como não realizado, por decisão do painel (`ModeracaoSite::fecharSemana`).
     *
     * @return list<int>|null quem recebeu; nulo quando falta resultado
     */
    public static function fecharSemana(PDO $c, string $semana, DateTimeImmutable $agora, bool $semEsperar = false): ?array
    {
        SiteBanco::rodar($c, 'SELECT pg_advisory_xact_lock(?)', [self::TRAVA]);
        if (SiteBanco::linha($c, 'SELECT 1 FROM ranking_fechamento WHERE semana = ? AND fechado_em IS NOT NULL', [$semana]) !== null) {
            return []; // outra execução fechou durante a espera
        }
        // Na primeira passagem depois do meio-dia: mudar os prêmios enquanto falta resultado vale só para a semana seguinte.
        $premios = array_column(self::premios($c, $semana), null, 'posicao');
        SiteBanco::rodar($c, 'INSERT INTO ranking_fechamento (semana, premios) VALUES (?, ?) ON CONFLICT DO NOTHING', [$semana, json_encode(array_values($premios), JSON_THROW_ON_ERROR)]);
        // Correção de resultado espera o fim do fechamento: os pontos lidos são os do resultado conferido.
        SiteAposta::travarSorteios($c, SiteBanco::rodar(
            $c,
            'SELECT s.sorteio_id FROM palpite_sorteio s JOIN mov_sorteio ms USING (sorteio_id) WHERE ms.data_sorteio >= CAST(:semana AS date) AND ms.data_sorteio < CAST(:semana AS date) + 7',
            ['semana' => $semana]
        )->fetchAll(PDO::FETCH_COLUMN));
        $falta = SiteBanco::linha(
            $c,
            "SELECT 1 FROM palpite_sorteio s JOIN mov_sorteio ms USING (sorteio_id)
              WHERE ms.data_sorteio >= CAST(:semana AS date) AND ms.data_sorteio < CAST(:semana AS date) + 7
                AND CASE WHEN ms.situacao = 'F' THEN s.numeros IS DISTINCT FROM COALESCE(ms.numeros_sorteados, '') ELSE CAST(:esperar AS boolean) END
                AND EXISTS (SELECT 1 FROM palpite p WHERE p.sorteio_id = s.sorteio_id AND p.excluido_em IS NULL) LIMIT 1",
            ['semana' => $semana, 'esperar' => $semEsperar ? 'f' : 't']
        );
        if ($falta !== null) {
            return null;
        }
        SiteBanco::rodar($c, 'UPDATE ranking_fechamento SET fechado_em = ? WHERE semana = ?', [$agora->format(DATE_ATOM), $semana]);
        $receberam = [];
        // Pela conta, a mesma ordem em qualquer execução: a carteira é a última trava.
        foreach (SiteBanco::rodar($c, 'SELECT * FROM (' . self::SOMA . ') r ORDER BY usuario_id', ['semana' => $semana])->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $premio = $premios[(int) $l['posicao']] ?? null;
            if ($premio !== null) { // a conta ou o perfil pode ter sido excluído ou bloqueado durante a leitura; os dois passam por esta trava
                $u = SiteConta::travar($c, (int) $l['usuario_id']);
                $perfil = SiteBanco::linha($c, 'SELECT 1 FROM palpiteiro WHERE usuario_id = ? AND bloqueado_em IS NULL', [$l['usuario_id']]);
                if ($u === null || $u['excluido_em'] !== null || $u['bloqueado_em'] !== null || $perfil === null) {
                    $premio = null;
                }
            }
            $situacao = $premio === null ? 'sem_premio' : (self::temIgual($c, (int) $l['usuario_id'], $semana) ? 'revisar' : 'premiado');
            $ranking = ['usuario_id' => (int) $l['usuario_id'], 'premio_tipo' => $premio['tipo'] ?? 'nenhum', 'premio_centavos' => $premio['valor_centavos'] ?? 0, 'semana' => $semana];
            $lancamento = $situacao === 'premiado' ? self::creditar($c, $ranking) : null;
            $ranking['ranking_id'] = (int) SiteBanco::rodar(
                $c,
                'INSERT INTO ranking_semana (semana, usuario_id, posicao, pontos, milhares, centenas, premio_tipo, premio_centavos, situacao, lancamento_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING ranking_id',
                [$semana, $l['usuario_id'], $l['posicao'], $l['pontos'], $l['milhares'], $l['centenas'], $ranking['premio_tipo'], $ranking['premio_centavos'], $situacao, $lancamento]
            )->fetchColumn();
            if ($situacao === 'premiado') {
                self::presentear($c, $ranking, $agora);
                $receberam[] = $ranking['usuario_id'];
            }
        }
        return $receberam;
    }

    /** Prêmio em créditos: entra no saldo como prêmio. A chave é da pessoa e da semana. @param array<string, mixed> $r @return ?int lançamento */
    public static function creditar(PDO $c, array $r): ?int
    {
        return $r['premio_tipo'] === 'credito' ? Carteira::lancar($c, (int) $r['usuario_id'], 'premio', (int) $r['premio_centavos'], "ranking:{$r['semana']}") : null;
    }

    /** @param array<string, mixed> $r linha de ranking_semana */
    public static function presentear(PDO $c, array $r, DateTimeImmutable $agora): void
    {
        if ($r['premio_tipo'] !== 'credito') {
            Brinde::conceder($c, (int) $r['ranking_id'], (int) $r['usuario_id'], $r['premio_tipo'], (int) $r['premio_centavos'], $agora);
        }
    }

    /** Já gravado: falha no aviso não desfaz o prêmio. O texto não traz valor: aparece na tela bloqueada. */
    public static function avisar(int $usuarioId, string $semana): void
    {
        try {
            EnvioPush::enviar($usuarioId, 'brinde', 'Você está entre os primeiros', 'Seu prêmio do ranking da semana chegou.', "/palpites/ranking?semana={$semana}");
        } catch (Throwable $e) {
            error_log('Ranking: ' . SiteAuditoria::resumir($e));
        }
    }

    /**
     * Outra conta, até uma já excluída, publicou na semana o mesmo palpite para o mesmo sorteio a partir do mesmo endereço. Só sinaliza:
     * quem mora junto também cai aqui.
     */
    private static function temIgual(PDO $c, int $usuarioId, string $semana): bool
    {
        return SiteBanco::linha(
            $c,
            'SELECT 1 FROM palpite p JOIN mov_sorteio ms USING (sorteio_id)
              WHERE p.usuario_id = :usuario AND p.excluido_em IS NULL AND ms.data_sorteio >= CAST(:semana AS date) AND ms.data_sorteio < CAST(:semana AS date) + 7
                AND (p.repetido OR EXISTS (SELECT 1 FROM palpite o WHERE o.sorteio_id = p.sorteio_id AND o.assinatura = p.assinatura AND o.endereco = p.endereco
                                              AND o.usuario_id <> p.usuario_id AND o.excluido_em IS NULL)) LIMIT 1',
            ['usuario' => $usuarioId, 'semana' => $semana]
        ) !== null;
    }
}
