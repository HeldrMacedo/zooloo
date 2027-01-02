<?php

/** Confere a carteira do site: saldo contra lançamentos, operações contra lançamentos e estornos feitos fora daqui. */
class CarteiraConferencia
{
    /** Consultas por execução. Sorteadas: aviso forjado em quantidade não deixa o verdadeiro sempre no fim da fila. */
    private const LOTE = 25;

    /** Diferença que só aparece com o arquivo de estornados. */
    public const SO_NO_ARQUIVO = 'Estornado na InfinitePay e não registrado aqui';

    /** Cada consulta devolve uma linha de texto por diferença. */
    private const DIFERENCAS = [
        'Ajuste sem aprovação ou com outro valor' => "
            SELECT 'lançamento ' || l.lancamento_id FROM carteira_lancamento l LEFT JOIN ajuste a ON a.lancamento_id = l.lancamento_id
             WHERE l.tipo = 'ajuste' AND (a.situacao, a.usuario_id, a.valor_centavos) IS DISTINCT FROM ('aprovado', l.usuario_id, l.valor_centavos)",
        'Saldo diferente da soma dos lançamentos' => "
            SELECT 'conta ' || c.usuario_id || ': saldo ' || (c.disponivel_centavos + c.reservado_centavos) || ', lançamentos ' || COALESCE(sum(l.valor_centavos), 0)
              FROM carteira c LEFT JOIN carteira_lancamento l ON l.usuario_id = c.usuario_id
             GROUP BY c.usuario_id HAVING c.disponivel_centavos + c.reservado_centavos <> COALESCE(sum(l.valor_centavos), 0)",
        'Reserva diferente dos saques e estornos em andamento' => "
            SELECT 'conta ' || c.usuario_id || ': reservado ' || c.reservado_centavos || ', em andamento ' || (s.total + e.total)
              FROM carteira c
              CROSS JOIN LATERAL (SELECT COALESCE(sum(valor_centavos), 0) AS total FROM saque WHERE usuario_id = c.usuario_id AND situacao IN ('solicitado', 'pagando')) s
              CROSS JOIN LATERAL (SELECT COALESCE(sum(p.retido_centavos), 0) AS total FROM deposito_pagamento p JOIN deposito d ON d.deposito_id = p.deposito_id
                                   WHERE d.usuario_id = c.usuario_id AND p.situacao = 'estornar') e
             WHERE c.reservado_centavos <> s.total + e.total",
        'Depósito pago sem o crédito certo' => "
            SELECT 'depósito ' || d.deposito_id FROM deposito d
              LEFT JOIN carteira_lancamento l ON l.usuario_id = d.usuario_id AND l.chave = 'deposito:' || d.deposito_id
              LEFT JOIN deposito_pagamento p ON p.lancamento_id = l.lancamento_id AND p.deposito_id = d.deposito_id
             WHERE (d.pago_em IS NOT NULL OR l.lancamento_id IS NOT NULL)
               AND (d.pago_em IS NULL OR p.pagamento_id IS NULL OR l.valor_centavos <> d.valor_centavos)",
        'Saque sem o débito certo' => "
            SELECT 'saque ' || s.saque_id FROM saque s
              LEFT JOIN carteira_lancamento l ON l.usuario_id = s.usuario_id AND l.chave = 'saque:' || s.saque_id
              LEFT JOIN carteira_lancamento e ON e.estorna_id = l.lancamento_id
             WHERE (s.situacao IN ('pago', 'devolvido')) <> (l.lancamento_id IS NOT NULL) OR l.valor_centavos <> -s.valor_centavos
                OR (s.situacao = 'devolvido') <> (e.lancamento_id IS NOT NULL)",
        'Estorno de depósito sem o débito certo' => "
            SELECT 'depósito ' || p.deposito_id FROM deposito_pagamento p
             WHERE p.lancamento_id IS NOT NULL AND CASE WHEN p.situacao = 'estornado' THEN p.retido_centavos ELSE 0 END
                   <> -(SELECT COALESCE(sum(e.valor_centavos), 0) FROM carteira_lancamento e WHERE e.estorna_id = p.lancamento_id)",
        'Aposta sem o débito certo' => "
            SELECT 'aposta ' || a.jb_id FROM aposta_usuario a JOIN mov_jb j ON j.jb_id = a.jb_id JOIN carteira_lancamento l ON l.lancamento_id = a.lancamento_id
             WHERE l.usuario_id <> a.usuario_id OR l.valor_centavos <> -round(j.total_bilhete * 100)
                OR (j.cancelado = 'S') <> EXISTS (SELECT 1 FROM carteira_lancamento e WHERE e.estorna_id = l.lancamento_id)",
        'Aposta sem débito e sem brinde' => "
            SELECT 'aposta ' || a.jb_id FROM aposta_usuario a JOIN mov_jb j ON j.jb_id = a.jb_id LEFT JOIN brinde b ON b.jb_id = a.jb_id
             WHERE a.lancamento_id IS NULL AND (j.total_bilhete <> 0 OR (j.cancelado = 'S') <> (b.brinde_id IS NULL) OR b.usuario_id <> a.usuario_id)",
        'Prêmio do ranking diferente do creditado' => "
            SELECT 'lançamento ' || l.lancamento_id FROM carteira_lancamento l LEFT JOIN ranking_semana r ON r.lancamento_id = l.lancamento_id
             WHERE l.tipo = 'premio' AND l.chave LIKE 'ranking:%'
               AND (r.usuario_id, r.premio_centavos, 'ranking:' || r.semana) IS DISTINCT FROM (l.usuario_id, l.valor_centavos, l.chave)",
        'Rodada sem o débito ou o prêmio certo' => "
            SELECT 'rodada ' || r.rodada_id FROM rodada r JOIN carteira_lancamento d ON d.lancamento_id = r.lancamento_id
              LEFT JOIN carteira_lancamento p ON p.lancamento_id = r.premio_lancamento_id
             WHERE d.usuario_id <> r.usuario_id OR d.tipo <> 'aposta' OR d.valor_centavos <> -r.aposta_centavos OR d.chave <> 'rodada:' || r.chave
                OR r.premio_centavos <> r.aposta_centavos * r.multiplicador / (100 * r.unidades) OR COALESCE(p.valor_centavos, 0) <> r.premio_centavos
                OR p.usuario_id <> r.usuario_id OR p.tipo <> 'premio' OR p.chave <> 'rodada-premio:' || r.rodada_id
                OR EXISTS (SELECT 1 FROM carteira_lancamento e WHERE e.estorna_id IN (r.lancamento_id, r.premio_lancamento_id))",
        'Lançamento de jogo gráfico sem rodada' => "
            SELECT 'lançamento ' || l.lancamento_id FROM carteira_lancamento l LEFT JOIN rodada r ON l.lancamento_id IN (r.lancamento_id, r.premio_lancamento_id)
             WHERE (l.chave LIKE 'rodada:%' OR l.chave LIKE 'rodada-premio:%') AND r.rodada_id IS NULL",
        'Bilhete do site sem dono' => "
            SELECT 'aposta ' || j.jb_id FROM mov_jb j LEFT JOIN aposta_usuario a ON a.jb_id = j.jb_id WHERE a.jb_id IS NULL",
        'Prêmio apurado diferente do creditado' => "
            SELECT 'aposta ' || a.jb_id || ', item ' || js.jb_sorteio_id FROM aposta_usuario a JOIN mov_jb_sorteio js ON js.jb_id = a.jb_id
              JOIN mov_sorteio s ON s.sorteio_id = js.sorteio_id LEFT JOIN sorteio_apurado ap ON ap.sorteio_id = js.sorteio_id
              LEFT JOIN aposta_premio p ON p.jb_sorteio_id = js.jb_sorteio_id
             WHERE (s.situacao = 'F' AND (ap.sorteio_id IS NULL OR ap.numeros = COALESCE(s.numeros_sorteados, ''))
                    AND round(js.sorteado_valor * 100) <> COALESCE(p.premio_centavos, 0))
                OR round(COALESCE(js.sorteado_valor_pago, 0) * 100) <> COALESCE(p.premio_centavos, 0)
                OR p.premio_centavos + p.falta_centavos <> (
                   SELECT COALESCE(sum(l.valor_centavos), 0) FROM carteira_lancamento l
                    WHERE l.usuario_id = p.usuario_id AND (l.chave = 'premio:' || p.jb_sorteio_id OR l.chave LIKE 'ajuste:' || p.jb_sorteio_id || ':%'))",
    ];

    /** Trabalho parado. Não é erro de conta, mas alguém está esperando. */
    private const PENDENCIAS = [
        'Pagamento avisado e não confirmado há mais de 1 hora' => "
            SELECT 'depósito ' || deposito_id FROM deposito_pagamento WHERE situacao = 'conferir' AND avisado_em < now() - interval '1 hour'",
        'Depósito aguardando estorno' => "SELECT 'depósito ' || deposito_id FROM deposito_pagamento WHERE situacao = 'estornar'",
        'Estorno maior que o saldo da pessoa' => "
            SELECT 'depósito ' || p.deposito_id || ': faltaram ' || (d.valor_centavos - p.retido_centavos) || ' centavos'
              FROM deposito_pagamento p JOIN deposito d ON d.deposito_id = p.deposito_id
             WHERE p.lancamento_id IS NOT NULL AND p.situacao IN ('estornar', 'estornado') AND p.retido_centavos < d.valor_centavos",
        'Sorteio encerrado e ainda não apurado no site' => "
            SELECT 'sorteio ' || a.sorteio_id FROM sorteio_apurado a JOIN mov_sorteio s USING (sorteio_id)
             WHERE s.situacao = 'F' AND a.numeros IS DISTINCT FROM COALESCE(s.numeros_sorteados, '')",
        'Prêmio corrigido depois de gasto' => "
            SELECT 'conta ' || usuario_id || ', item ' || jb_sorteio_id || ': faltam ' || falta_centavos || ' centavos' FROM aposta_premio WHERE falta_centavos > 0",
        'Conta excluída com saldo' => "
            SELECT 'conta ' || c.usuario_id || ': ' || (c.disponivel_centavos + c.reservado_centavos) || ' centavos'
              FROM carteira c JOIN usuario u ON u.usuario_id = c.usuario_id
             WHERE u.excluido_em IS NOT NULL AND c.disponivel_centavos + c.reservado_centavos > 0",
    ];

    /**
     * @param list<string> $estornadas transações que aparecem estornadas ou contestadas no extrato da InfinitePay
     * @return array{diferencas: list<string>, pendencias: list<string>}
     */
    public static function conferir(array $estornadas = [], ?DateTimeImmutable $agora = null): array
    {
        return SiteBanco::transacao(function (PDO $c) use ($estornadas, $agora): array {
            $c->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); // todas as contas sobre a mesma foto
            $diferencas = self::rodar($c, self::DIFERENCAS);
            // Avisado, sem crédito e já na lista de devolvidas: resolvido, porque não tem como virar saldo.
            $busca = $c->prepare("SELECT CASE WHEN situacao = 'conferir' AND EXISTS (SELECT 1 FROM transacao_estornada e WHERE e.transaction_nsu = p.transaction_nsu)
                                              THEN 'estornado' ELSE situacao END
                                    FROM deposito_pagamento p WHERE transaction_nsu = ? ORDER BY situacao = 'conferir' LIMIT 1");
            foreach ($estornadas as $transacao) {
                $busca->execute([$transacao]);
                if ($busca->fetchColumn() !== 'estornado') {
                    $diferencas[] = self::SO_NO_ARQUIVO . ": transação {$transacao}";
                }
            }
            $pendencias = self::rodar($c, self::PENDENCIAS);
            $dias = Carteira::parametro($c, 'saque_prazo_dias');
            foreach (SiteBanco::rodar($c, "SELECT saque_id, criado_em FROM saque WHERE situacao IN ('solicitado', 'pagando') ORDER BY saque_id")->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $prazo = Saque::prazo($s['criado_em'], $dias);
                $falta = $prazo->getTimestamp() - ($agora ?? new DateTimeImmutable())->getTimestamp();
                if ($falta < 86400) { // o prazo é o fim do dia: menos de um dia é hoje
                    $pendencias[] = ($falta < 0 ? 'Saque fora do prazo' : 'Saque vence hoje') . ": saque {$s['saque_id']}";
                }
            }
            return ['diferencas' => $diferencas, 'pendencias' => $pendencias];
        });
    }

    /**
     * Guarda as transações devolvidas na InfinitePay, que continua dizendo que estão pagas. `Deposito::conferir` consulta esta
     * lista antes de creditar, mesmo que o aviso do pagamento só chegue depois.
     *
     * @param list<string> $estornadas
     */
    public static function devolver(array $estornadas): void
    {
        foreach (preg_grep('/^[A-Za-z0-9._-]{1,100}$/D', $estornadas) ?: [] as $transacao) {
            SiteBanco::transacao(function (PDO $c) use ($transacao): void {
                Deposito::travarTransacao($c, $transacao);
                SiteBanco::rodar($c, 'INSERT INTO transacao_estornada (transaction_nsu) VALUES (?) ON CONFLICT DO NOTHING', [$transacao]);
            });
        }
    }

    /**
     * Pagamentos que aparecem recebidos no aplicativo da InfinitePay e aqui não. Cada um passa pela mesma consulta do aviso.
     *
     * @param list<string> $recebidos "order_nsu transaction_nsu slug" em cada linha
     * @return list<string> o que não foi resolvido
     */
    public static function receber(array $recebidos): array
    {
        $falhas = [];
        foreach ($recebidos as $linha) {
            [$pedido, $transacao, $slug] = array_pad(preg_split('/\s+/', $linha) ?: [], 3, null);
            if (!Deposito::avisar($pedido, $transacao, $slug, PHP_INT_MAX)) {
                $falhas[] = "Recebido na InfinitePay e não confirmado aqui: {$linha}";
            }
        }
        return $falhas;
    }

    /**
     * Pergunta de novo à InfinitePay pelos pagamentos avisados nos últimos 7 dias e ainda não confirmados. Só alcança o que
     * foi avisado: sem o aviso e sem a volta da pessoa, use `receber`.
     */
    public static function recuperar(): int
    {
        $ids = SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
            $c,
            "SELECT pagamento_id FROM deposito_pagamento WHERE situacao = 'conferir' AND avisado_em > now() - interval '7 days' ORDER BY random() LIMIT " . self::LOTE
        )->fetchAll(PDO::FETCH_COLUMN));
        return count(array_filter($ids, fn ($id) => Deposito::conferir((int) $id)));
    }

    /**
     * @param array<string, string> $consultas
     * @return list<string>
     */
    private static function rodar(PDO $c, array $consultas): array
    {
        $achados = [];
        foreach ($consultas as $titulo => $sql) {
            foreach (SiteBanco::rodar($c, $sql)->fetchAll(PDO::FETCH_COLUMN) as $linha) {
                $achados[] = "{$titulo}: {$linha}";
            }
        }
        return $achados;
    }
}
