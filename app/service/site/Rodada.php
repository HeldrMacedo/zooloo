<?php

use Random\Randomizer;

/**
 * Rodada de jogo gráfico: o sorteio sai inteiro no início, fica gravado e não muda mais. A rodada segue até o fim com a regra, o
 * retorno e o teto do início. Ordem das travas: conta, rodada e, por último, carteira.
 */
class Rodada
{
    /** Trava só entre quem anota a parada e quem encerra: o encerramento espera a anotação em curso. Nada mais é travado enquanto ela é segurada por quem anota. */
    private const VEZ = "pg_advisory_xact_lock(hashtextextended('site.rodada_parada:' || ?::bigint, 0))";

    /** Entre a parada chegar e começar a ser gravada passam milésimos: por este tempo depois da explosão, quem consulta ainda não a dá por perdida. */
    private const FOLGA_MS = 300;

    private const COLUNAS = "*, (encerrado_em IS NULL) AS aberta, floor(extract(epoch FROM clock_timestamp() - criado_em) * 1000)::bigint AS ms,
        to_char(criado_em AT TIME ZONE 'America/Sao_Paulo', 'YYYY-MM-DD\"T\"HH24:MI:SS\"-03:00\"') AS criada";

    /** Debita, sorteia e grava. A mesma chave devolve a mesma rodada. Chamar com a conta travada. */
    public static function jogar(PDO $c, int $usuarioId, mixed $nome, mixed $entrada, mixed $aposta, mixed $versao, string $chave): array
    {
        $pedido = hash('sha256', json_encode([$nome, $entrada, $aposta], JSON_THROW_ON_ERROR));
        $feita = SiteBanco::linha($c, 'SELECT rodada_id, pedido FROM rodada WHERE usuario_id = ? AND chave = ?', [$usuarioId, $chave]);
        if ($feita !== null) {
            return $feita['pedido'] === $pedido ? self::seguir($c, $usuarioId, (int) $feita['rodada_id']) : throw new BusinessException('Esta rodada já foi enviada com outros dados.');
        }
        SiteConta::exigirLiberada($c, $usuarioId);
        $jogo = Jogos::de($nome);
        $config = JogoConfig::um($c, $nome);
        if (!$config['ativo']) {
            throw new BusinessException('Este jogo não está disponível no momento.');
        }
        if ($versao !== $config['versao']) {
            throw new BusinessException('As chances deste jogo mudaram. Confira as novas antes de jogar.', 409);
        }
        [$regra, $retorno, $teto] = [$config['regra'], $config['retorno'], $config['premio_maximo_centavos']];
        $entrada = $jogo->entrada($entrada, $regra);
        $aposta = self::valor($aposta, $config, $jogo->exposicao($entrada, $regra, $retorno), $jogo->unidades($entrada));
        // Encerra sozinha a que já acabou por tempo: sem isso ela impediria a nova.
        $aberta = SiteBanco::linha($c, 'SELECT rodada_id FROM rodada WHERE usuario_id = ? AND jogo = ? AND encerrado_em IS NULL', [$usuarioId, $nome]);
        if ($aberta !== null && self::seguir($c, $usuarioId, (int) $aberta['rodada_id'])['situacao'] === 'aberta') {
            throw new BusinessException('Você tem uma rodada em andamento neste jogo. Termine antes de começar outra.');
        }
        $segredo = $jogo->sortear(new Randomizer(), $entrada, $regra, $retorno); // sem motor informado, usa o gerador seguro do sistema, como random_int
        $lancamento = Carteira::lancar($c, $usuarioId, 'aposta', -$aposta, "rodada:{$chave}");
        $id = (int) SiteBanco::rodar(
            $c,
            'INSERT INTO rodada (usuario_id, jogo, versao, regra, chave, pedido, entrada, segredo, aposta_centavos, unidades, lancamento_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING rodada_id',
            [
                $usuarioId, $nome, $config['versao'], self::json(['retorno' => $retorno, 'premio_maximo_centavos' => $teto, 'regra' => $regra]), $chave, $pedido,
                self::json($entrada), self::json($segredo), $aposta, $jogo->unidades($entrada), $lancamento,
            ]
        )->fetchColumn();
        return self::seguir($c, $usuarioId, $id);
    }

    /**
     * Abre uma casa do Bicho Minado. Repetir a mesma casa não muda nada. Com `$abertas`, quantas a pessoa via abertas ao escolher: se já são
     * outras, a chance mudou, e a rodada volta como está, sem abrir. Chamar com a conta travada.
     */
    public static function abrir(PDO $c, int $usuarioId, mixed $id, mixed $casa, mixed $abertas = null): array
    {
        if (!is_int($casa) || $casa < 1 || $casa > JogoMinado::CASAS || ($abertas !== null && !is_int($abertas))) {
            throw new BusinessException('Escolha uma casa do tabuleiro.');
        }
        return self::seguir($c, $usuarioId, $id, function (array $r) use ($casa, $abertas): array {
            if ($r['jogo'] !== 'minado') {
                throw new BusinessException('Rodada não encontrada.');
            }
            $casas = $r['passos']['casas'] ?? [];
            return in_array($casa, $casas, true) || ($abertas ?? count($casas)) !== count($casas) ? $r['passos'] : ['casas' => [...$casas, $casa]] + $r['passos'];
        });
    }

    /**
     * Grava a hora do pedido numa transação só dela, antes de esperar a conta ou a rodada. Sem isso, uma consulta que pegasse a trava
     * primeiro daria por perdida a rodada que a pessoa parou a tempo.
     */
    public static function anotarParada(int $usuarioId, mixed $id): void
    {
        if (is_int($id)) {
            SiteBanco::transacao(function (PDO $c) use ($id, $usuarioId): void {
                $chegou = SiteBanco::rodar($c, 'SELECT clock_timestamp()::text, ' . self::VEZ, [$id])->fetchColumn();
                SiteBanco::rodar(
                    $c,
                    "INSERT INTO rodada_parada (rodada_id, chegou_em) SELECT rodada_id, ? FROM rodada
                      WHERE rodada_id = ? AND usuario_id = ? AND jogo = 'foguetinho' AND encerrado_em IS NULL ON CONFLICT DO NOTHING",
                    [$chegou, $id, $usuarioId]
                );
            });
        }
    }

    /** Para e recebe. No Foguetinho, `anotarParada` já disse a hora. Chamar com a conta travada. */
    public static function parar(PDO $c, int $usuarioId, mixed $id): array
    {
        return self::seguir($c, $usuarioId, $id, fn (array $r) => match (true) {
            $r['jogo'] === 'foguetinho' => $r['passos'],
            ($r['passos']['casas'] ?? []) === [] => throw new BusinessException('Abra pelo menos uma casa antes de parar.'),
            default => $r['passos'] + ['parou' => true],
        });
    }

    /**
     * Trava a rodada, aplica o passo se ela ainda estiver aberta, e a encerra e paga se acabou. De outra pessoa, é como se não existisse.
     *
     * @param null|callable(array<string, mixed>): array<string, mixed> $passo devolve os novos passos
     * @return array<string, mixed> a rodada como o site a vê
     */
    public static function seguir(PDO $c, int $usuarioId, mixed $id, ?callable $passo = null): array
    {
        $r = is_int($id) ? SiteBanco::linha($c, 'SELECT rodada_id FROM rodada WHERE rodada_id = ? AND usuario_id = ? FOR UPDATE', [$id, $usuarioId]) : null;
        if ($r === null) {
            throw new BusinessException('Rodada não encontrada.');
        }
        SiteBanco::rodar($c, 'SELECT ' . self::VEZ, [$id]);
        $r = self::ler($c, 'rodada_id = ?', [$id])[0];
        if (!$r['aberta']) {
            return self::mostrar($r);
        }
        $jogo = Jogos::de($r['jogo']);
        // Lida depois da trava: vale a parada que chegou enquanto esta chamada esperava.
        $parou = SiteBanco::rodar($c, 'SELECT floor(extract(epoch FROM p.chegou_em - r.criado_em) * 1000) FROM rodada_parada p JOIN rodada r USING (rodada_id) WHERE rodada_id = ?', [$id])->fetchColumn();
        $novos = match (true) {
            $parou !== false => ['parou_ms' => max(0, (int) $parou)],
            $passo !== null => $passo($r),
            default => $r['passos'],
        };
        if ($novos !== $r['passos']) {
            $r['passos'] = $novos;
            SiteBanco::rodar($c, 'UPDATE rodada SET passos = ? WHERE rodada_id = ?', [self::json($novos), $id]);
        }
        $situacao = self::situacao($jogo, ['ms' => max(0, $r['ms'] - self::FOLGA_MS)] + $r);
        if ($situacao['encerrada']) {
            $premio = intdiv($r['aposta_centavos'] * $situacao['multiplicador'], 100 * $r['unidades']);
            $lancamento = $premio > 0 ? Carteira::lancar($c, $usuarioId, 'premio', $premio, "rodada-premio:{$id}") : null;
            SiteBanco::rodar(
                $c,
                'UPDATE rodada SET multiplicador = ?, premio_centavos = ?, premio_lancamento_id = ?, encerrado_em = clock_timestamp() WHERE rodada_id = ?',
                [$situacao['multiplicador'], $premio, $lancamento, $id]
            );
            $r = ['aberta' => false, 'multiplicador' => $situacao['multiplicador'], 'premio_centavos' => $premio] + $r;
        }
        return self::mostrar($r);
    }

    /**
     * Foguetinho que já acabou e ninguém voltou para ver: quem marcou parada automática recebe sem abrir o site.
     *
     * @return array{encerradas: int, falhas: int}
     */
    public static function encerrarVencidas(): array
    {
        $abertas = SiteBanco::transacao(fn (PDO $c) => $c->query("SELECT rodada_id, usuario_id FROM rodada WHERE jogo = 'foguetinho' AND encerrado_em IS NULL ORDER BY rodada_id LIMIT 500")->fetchAll(PDO::FETCH_ASSOC));
        [$encerradas, $falhas] = [0, 0];
        foreach ($abertas as $a) {
            try {
                $encerradas += SiteBanco::transacao(function (PDO $c) use ($a): int {
                    SiteConta::travar($c, (int) $a['usuario_id']);
                    return self::seguir($c, (int) $a['usuario_id'], (int) $a['rodada_id'])['situacao'] === 'aberta' ? 0 : 1;
                });
            } catch (Throwable $e) {
                $falhas++;
                error_log("Rodada {$a['rodada_id']}: " . SiteAuditoria::resumir($e));
            }
        }
        return ['encerradas' => $encerradas, 'falhas' => $falhas];
    }

    /**
     * @param array<mixed> $parametros
     * @return list<array<string, mixed>>
     */
    public static function ler(PDO $c, string $onde, array $parametros): array
    {
        return array_map(function (array $r): array {
            foreach (['regra', 'entrada', 'segredo', 'passos'] as $campo) {
                $r[$campo] = json_decode($r[$campo], true, 16, JSON_THROW_ON_ERROR);
            }
            foreach (['rodada_id', 'aposta_centavos', 'premio_centavos', 'multiplicador', 'unidades', 'ms'] as $campo) {
                $r[$campo] = (int) $r[$campo];
            }
            return $r;
        }, SiteBanco::rodar($c, 'SELECT ' . self::COLUNAS . " FROM rodada WHERE {$onde}", $parametros)->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * O que o site recebe. O sorteio só vai com a rodada encerrada.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    public static function mostrar(array $r): array
    {
        $jogo = Jogos::de($r['jogo']);
        $andamento = null;
        if ($r['aberta'] && $jogo instanceof JogoEmPassos) {
            $andamento = $jogo->andamento($r['entrada'], $r['passos'], $r['regra']['regra'], $r['regra']['retorno'], $r['ms']);
            // Quanto sai parando agora, com o mesmo corte do pagamento: a tela não faz essa conta. No Foguetinho o valor corre com o tempo.
            if ($r['jogo'] === 'minado') {
                $andamento['premio_centavos'] = intdiv($r['aposta_centavos'] * (int) round($andamento['multiplicador'] * 100), 100);
            }
        }
        return [
            'id' => $r['rodada_id'], 'jogo' => $r['jogo'], 'situacao' => $r['aberta'] ? 'aberta' : 'encerrada', 'criada_em' => $r['criada'], 'versao' => $r['versao'],
            'entrada' => (object) $r['entrada'], 'passos' => (object) $r['passos'], 'aposta_centavos' => $r['aposta_centavos'], 'premio_centavos' => $r['premio_centavos'],
            'multiplicador' => $r['multiplicador'] / 100 / $r['unidades'],
            'andamento' => $andamento,
            'resultado' => $r['aberta'] ? null : $r['segredo'],
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array{encerrada: bool, multiplicador: int}
     */
    private static function situacao(JogoGrafico $jogo, array $r): array
    {
        ['regra' => $regra, 'retorno' => $retorno, 'premio_maximo_centavos' => $teto] = $r['regra'];
        if ($jogo instanceof JogoEmPassos) {
            return $jogo->situacao($r['entrada'], $r['segredo'], $r['passos'], $regra, $retorno, intdiv($teto * 100, $r['aposta_centavos']), $r['ms']);
        }
        assert($jogo instanceof JogoImediato);
        return ['encerrada' => true, 'multiplicador' => $jogo->multiplicador($r['entrada'], $r['segredo'], $regra, $retorno)];
    }

    /** @param array<string, mixed> $config */
    private static function valor(mixed $aposta, array $config, int $multiplicador, int $unidades): int
    {
        $aposta = Carteira::centavos($aposta);
        $maximo = JogoConfig::maximo($config, $multiplicador, $unidades);
        if (isset($config['regra']['valores']) && !in_array($aposta, $config['regra']['valores'], true)) {
            throw new BusinessException('Escolha um dos valores da cartela.');
        }
        if ($aposta < $config['minimo_centavos'] || $aposta > $maximo) {
            throw new BusinessException('Aposte de ' . Carteira::reais($config['minimo_centavos']) . ' a ' . Carteira::reais($maximo) . ' nesta opção.');
        }
        return $aposta;
    }

    /** @param array<string, mixed> $valor */
    private static function json(array $valor): string
    {
        return json_encode((object) $valor, JSON_THROW_ON_ERROR);
    }
}
