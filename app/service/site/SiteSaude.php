<?php

/** Saúde do site: tarefas agendadas, erros por hora e o tempo das telas. Nada aqui identifica a pessoa. */
class SiteSaude
{
    /**
     * Tarefa: nome e quantos segundos sem rodar viram alerta. A apuração roda a cada minuto. O painel pergunta a cada
     * minuto e aceita uma leitura de até 25 segundos (`VALIDADE`): menos de 5 minutos no total.
     */
    private const TAREFAS = [
        'apurar-site' => ['Apuração das apostas', 210],
        'conferir-carteira' => ['Conferência da carteira', 900],
        'fechar-ranking' => ['Comunidade: pontos e ranking', 900],
    ];
    /** Segundos em que uma leitura serve a todos os painéis abertos. */
    public const VALIDADE = 25;
    /** Metas do percentil 75 (N01). */
    private const METAS = ['lcp_ms' => ['LCP', 2500], 'inp_ms' => ['INP', 200], 'cls' => ['CLS', 0.1]];
    private const GUARDA = '30 days';

    /** Linhas de cada lista guardadas com a tarefa. O total fica em `falhas`. */
    private const GUARDADAS = 200;

    /**
     * Chamada pelo script no fim de cada execução.
     *
     * @param array<string, list<string>> $resultado o que a tela mostra até a próxima execução
     */
    public static function bater(string $tarefa, int $falhas = 0, array $resultado = []): void
    {
        $guardar = json_encode(array_map(fn (array $l) => array_slice($l, 0, self::GUARDADAS), $resultado), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);
        SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
            $c,
            'INSERT INTO tarefa (nome, rodou_em, falhas, resultado) VALUES (?, now(), ?, ?)
             ON CONFLICT (nome) DO UPDATE SET rodou_em = now(), falhas = EXCLUDED.falhas, resultado = EXCLUDED.resultado',
            [$tarefa, $falhas, $guardar]
        ));
    }

    /** Conta um erro técnico da API ou do site. Sem banco, o log do PHP já tem o erro. */
    public static function erro(string $origem): void
    {
        try {
            SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
                $c,
                "INSERT INTO erro_hora AS e (hora, origem, contagem) VALUES (date_trunc('hour', now()), ?, 1)
                 ON CONFLICT (hora, origem) DO UPDATE SET contagem = e.contagem + 1",
                [mb_substr($origem, 0, 200)]
            ));
        } catch (Throwable $e) {
            error_log('SiteSaude: ' . SiteAuditoria::resumir($e));
        }
    }

    public static function medir(string $tela, ?int $lcp, ?int $inp, ?float $cls): void
    {
        SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar($c, 'INSERT INTO medicao (tela, lcp_ms, inp_ms, cls) VALUES (?, ?, ?, ?)', [$tela, $lcp, $inp, $cls]));
    }

    /** Apaga o que passou do prazo de guarda. */
    public static function limpar(): void
    {
        SiteBanco::transacao(function (PDO $c): void {
            $c->exec("DELETE FROM medicao WHERE criado_em < now() - interval '" . self::GUARDA . "'");
            $c->exec("DELETE FROM erro_hora WHERE hora < now() - interval '" . self::GUARDA . "'");
        });
    }

    /**
     * Guarda os alertas em aberto e, em cada um que surge, põe um aviso no sino do painel do Master, o único perfil com o sino.
     * Chamada pelas tarefas agendadas e pelo painel aberto: com as tarefas paradas, é o painel que percebe.
     *
     * @param int $validade segundos em que o resultado anterior ainda serve: vários painéis abertos dividem uma leitura
     * @return array<string, string> alertas em aberto
     */
    public static function vigiar(?DateTimeImmutable $agora = null, int $validade = 0): array
    {
        return SiteBanco::painel(function (PDO $c) use ($agora, $validade): array {
            $recentes = fn () => SiteBanco::linha($c, "SELECT 1 FROM tarefa WHERE nome = 'vigiar' AND rodou_em > clock_timestamp() - make_interval(secs => ?)", [$validade]) === null
                ? null : $c->query('SELECT chave, texto FROM alerta ORDER BY desde, chave')->fetchAll(PDO::FETCH_KEY_PAIR);
            if ($validade > 0 && ($guardados = $recentes()) !== null) {
                return $guardados;
            }
            $c->exec('LOCK TABLE alerta IN SHARE ROW EXCLUSIVE MODE'); // dois painéis abertos: um aviso só
            if ($validade > 0 && ($guardados = $recentes()) !== null) { // outro painel leu durante a espera
                return $guardados;
            }
            $alertas = self::ler($c, $agora ?? new DateTimeImmutable())['alertas'];
            SiteBanco::rodar($c, 'DELETE FROM alerta WHERE NOT chave = ANY (CAST(? AS text[]))', ['{' . implode(',', array_keys($alertas)) . '}']);
            foreach ($alertas as $chave => $texto) {
                $novo = SiteBanco::rodar(
                    $c,
                    'INSERT INTO alerta AS a (chave, texto) VALUES (?, ?) ON CONFLICT (chave) DO UPDATE SET texto = EXCLUDED.texto
                      WHERE a.texto <> EXCLUDED.texto RETURNING (xmax = 0)::int',
                    [$chave, $texto]
                )->fetchColumn();
                if ((int) $novo === 1) {
                    self::notificar($c, $texto);
                }
            }
            // now() é o começo da transação: a demora da leitura conta na validade.
            $c->exec("INSERT INTO tarefa (nome, rodou_em) VALUES ('vigiar', now()) ON CONFLICT (nome) DO UPDATE SET rodou_em = EXCLUDED.rodou_em");
            return $alertas;
        });
    }

    /** Alertas em aberto, cada um com o começo dele na chave: o que foi resolvido e voltou é outro. @return array<string, string> */
    public static function ocorrencias(): array
    {
        OperadorSite::exigir();
        self::vigiar(validade: self::VALIDADE);
        return SiteBanco::painel(fn (PDO $c) => $c->query("SELECT chave || ' ' || desde, texto FROM alerta ORDER BY desde, chave")->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    private static function notificar(PDO $c, string $texto): void
    {
        $c->exec('LOCK TABLE public.system_notification IN SHARE ROW EXCLUSIVE MODE'); // o id é o maior mais um, como no framework
        SiteBanco::rodar(
            $c,
            "INSERT INTO public.system_notification (id, system_user_to_id, subject, message, dt_message, action_url, action_label, icon, checked)
             SELECT (SELECT COALESCE(max(id), 0) FROM public.system_notification) + row_number() OVER (ORDER BY u.id), u.id, 'Alerta do site', ?, ?,
                    'class=SiteSaudeView&method=onReload', 'Abrir a saúde do site', 'fas:triangle-exclamation', 'N'
               FROM public.system_users u
              WHERE u.active = 'Y' AND EXISTS (SELECT 1 FROM public.system_user_group g WHERE g.system_user_id = u.id AND g.system_group_id = ?)",
            [$texto, date('Y-m-d H:i:s'), SystemGroup::MASTER_GROUP_ID]
        );
    }

    /**
     * Tudo o que a tela mostra.
     *
     * @return array{alertas: array<string, string>, tarefas: list<array<string, mixed>>, conferencia: array{conferida_em: ?string, diferencas: list<string>, pendencias: list<string>}, erros: list<array<string, mixed>>, medicoes: array<string, mixed>, avisos: array<string, mixed>}
     */
    public static function quadro(?DateTimeImmutable $agora = null): array
    {
        OperadorSite::exigir();
        return SiteBanco::painel(fn (PDO $c) => self::ler($c, $agora ?? new DateTimeImmutable()) + ['erros' => SiteBanco::rodar(
            $c,
            "SELECT hora, origem, contagem FROM erro_hora WHERE hora > now() - interval '24 hours' ORDER BY hora DESC, contagem DESC, origem LIMIT 50"
        )->fetchAll(PDO::FETCH_ASSOC)]);
    }

    /** @return array{alertas: array<string, string>, tarefas: list<array<string, mixed>>, conferencia: array{conferida_em: ?string, diferencas: list<string>, pendencias: list<string>}, medicoes: array<string, mixed>, avisos: array<string, mixed>} */
    private static function ler(PDO $c, DateTimeImmutable $agora): array
    {
        $rodaram = SiteBanco::rodar($c, 'SELECT nome, rodou_em, falhas, resultado FROM tarefa')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $alertas = $tarefas = [];
        foreach (self::TAREFAS as $nome => [$rotulo, $limite]) {
            $t = $rodaram[$nome] ?? null;
            $atraso = $t === null ? null : $agora->getTimestamp() - (new DateTimeImmutable($t['rodou_em']))->getTimestamp();
            $tarefas[] = ['rotulo' => $rotulo, 'rodou_em' => $t['rodou_em'] ?? null, 'falhas' => (int) ($t['falhas'] ?? 0)];
            if ($atraso === null) {
                $alertas[$nome] = "{$rotulo} nunca rodou: agende scripts/{$nome}.php";
            } elseif ($atraso > $limite) {
                $alertas[$nome] = "{$rotulo} parada há " . intdiv($atraso, 60) . ' minutos';
            }
        }
        if (($rodaram['apurar-site']['falhas'] ?? 0) > 0) {
            $alertas['apuracao-falhou'] = "Apuração das apostas: {$rodaram['apurar-site']['falhas']} sorteio(s) com falha, ou rodada(s) de jogo gráfico, na última execução";
        }
        if (($rodaram['fechar-ranking']['falhas'] ?? 0) > 0) {
            $alertas['ranking'] = "Comunidade: {$rodaram['fechar-ranking']['falhas']} falha(s) ou semana(s) esperando resultado há mais de um dia";
        }
        // Só o script lê os arquivos da InfinitePay: a conferência daqui não enxerga essas diferenças.
        foreach (['arquivo-estornados' => 'estornados', 'arquivo-recebidos' => 'recebidos'] as $nome => $rotulo) {
            if (($rodaram[$nome]['falhas'] ?? 0) > 0) {
                $alertas[$nome] = "Arquivo de pagamentos {$rotulo} da InfinitePay: {$rodaram[$nome]['falhas']} diferença(s); veja a saída de scripts/conferir-carteira.php";
            }
        }
        $feita = $rodaram['conferir-carteira'] ?? null;
        if (($feita['falhas'] ?? 0) > 0) {
            $alertas['carteira'] = "{$feita['falhas']} diferença(s) na carteira";
        }
        $achado = json_decode($feita['resultado'] ?? '{}', true);
        $conferencia = [
            'conferida_em' => $feita['rodou_em'] ?? null,
            'diferencas' => array_values($achado['diferencas'] ?? []),
            'pendencias' => array_values($achado['pendencias'] ?? []),
        ];
        $medicoes = (array) SiteBanco::linha($c, "
            SELECT count(*) AS visitas, percentile_disc(0.75) WITHIN GROUP (ORDER BY lcp_ms) AS lcp_ms,
                   percentile_disc(0.75) WITHIN GROUP (ORDER BY inp_ms) AS inp_ms, percentile_disc(0.75) WITHIN GROUP (ORDER BY cls) AS cls
              FROM medicao WHERE criado_em > now() - interval '7 days'");
        foreach (self::METAS as $campo => [$rotulo, $meta]) {
            $medicoes[$campo] = $medicoes[$campo] === null ? null : ($campo === 'cls' ? (float) $medicoes[$campo] : (int) $medicoes[$campo]);
            if ($medicoes[$campo] !== null && round($medicoes[$campo], 3) > $meta) {
                $alertas[$campo] = "{$rotulo} acima da meta nos últimos 7 dias";
            }
        }
        $avisos = (array) SiteBanco::linha($c, "
            SELECT count(*) FILTER (WHERE evento = 'email_falhou') AS email_falhou, count(*) FILTER (WHERE evento = 'entrada_recusada') AS entrada_recusada
              FROM auditoria WHERE criado_em > now() - interval '24 hours'");
        if ($avisos['email_falhou'] > 0) {
            $alertas['email'] = "{$avisos['email_falhou']} e-mail(s) não enviados nas últimas 24 horas";
        }
        return compact('alertas', 'tarefas', 'conferencia', 'medicoes', 'avisos');
    }
}
