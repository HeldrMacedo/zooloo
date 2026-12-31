<?php

/**
 * Leva o resultado encerrado da banca para o schema `site`, onde as triggers apuram, e lança os prêmios na carteira.
 * Repetível: só trabalha no sorteio cujo resultado ainda difere do da banca. Não trava nada em `public`.
 */
final class SiteApuracao
{
    private const TRAVA = 20261231;
    /** Sorteios por consulta, na reserva da tarefa agendada: a pessoa não espera o acumulado. */
    private const RESERVA = 2;

    /** Sorteios com aposta do site encerrados na banca e ainda não copiados, ou corrigidos depois. @return list<int> */
    public static function pendentes(PDO $c, ?int $sorteio = null): array
    {
        return array_map('intval', SiteBanco::rodar(
            $c,
            "SELECT s.sorteio_id FROM site.mov_sorteio s JOIN public.mov_sorteio p USING (sorteio_id)
              WHERE p.situacao = 'F' AND (s.situacao <> 'F' OR s.numeros_sorteados <> COALESCE(p.numeros_sorteados, ''))
                AND (CAST(:id AS integer) IS NULL OR s.sorteio_id = :id) ORDER BY s.sorteio_id",
            ['id' => $sorteio]
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Apura na transação de quem chamou, uma apuração por vez. @return int sorteios apurados */
    public static function sincronizar(PDO $c, ?int $sorteio = null): int
    {
        SiteBanco::rodar($c, 'SELECT pg_advisory_xact_lock(?)', [self::TRAVA]);
        $ids = self::pendentes($c, $sorteio); // depois da trava: quem estava na frente pode já ter feito
        foreach ($ids as $id) {
            SiteBanco::rodar(
                $c,
                "UPDATE site.mov_sorteio s SET situacao = 'F', numeros_sorteados = COALESCE(p.numeros_sorteados, '')
                   FROM public.mov_sorteio p WHERE p.sorteio_id = s.sorteio_id AND s.sorteio_id = ? AND p.situacao = 'F'",
                [$id]
            );
            $itens = SiteBanco::rodar(
                $c,
                'SELECT js.jb_sorteio_id, a.usuario_id, js.sorteado_valor, p.lancamento_id, p.premio_centavos, p.versao
                   FROM mov_jb_sorteio js JOIN aposta_usuario a USING (jb_id) LEFT JOIN aposta_premio p USING (jb_sorteio_id)
                  WHERE js.sorteio_id = ? AND (js.sorteado_valor > 0 OR p.jb_sorteio_id IS NOT NULL)
                  ORDER BY a.usuario_id, js.jb_sorteio_id',
                [$id]
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($itens as $i) {
                self::creditar($c, $i, Dinheiro::de($i['sorteado_valor'])->centavos());
            }
        }
        return count($ids);
    }

    /**
     * Um sorteio por transação: a falha de um não segura os outros. Com `$esperar` falso, desiste se outra apuração estiver
     * em curso e faz poucos: é a reserva das consultas, que não podem demorar nem falhar por causa dela.
     *
     * @return array{apurados: int, falhas: int}
     */
    public static function rodar(bool $esperar = true): array
    {
        $apurados = $falhas = 0;
        $ids = SiteBanco::transacao(fn (PDO $c) => self::pendentes($c));
        if (!$esperar) {
            shuffle($ids); // sorteio que falha sempre não ocupa a vez dos outros
            $ids = array_slice($ids, 0, self::RESERVA);
        }
        foreach ($ids as $id) {
            try {
                $apurados += SiteBanco::transacao(function (PDO $c) use ($esperar, $id): int {
                    if (!$esperar) {
                        $c->exec("SET LOCAL lock_timeout = '1s'"); // carteira em uso: fica para a próxima
                        if (!SiteBanco::rodar($c, 'SELECT pg_try_advisory_xact_lock(?)', [self::TRAVA])->fetchColumn()) {
                            return 0;
                        }
                    }
                    return self::sincronizar($c, $id);
                });
            } catch (Throwable $e) {
                $falhas++;
                error_log("SiteApuracao sorteio {$id}: " . SiteAuditoria::resumir($e));
            }
        }
        return ['apurados' => $apurados, 'falhas' => $falhas];
    }

    /**
     * Avisa quem pediu, uma vez por aposta, quando o último sorteio dela foi apurado. A aposta é marcada antes do envio:
     * duas execuções não avisam em dobro, e o que cair no meio do envio não é reenviado.
     */
    public static function avisar(): int
    {
        $enviados = 0;
        do {
            $lote = SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
                $c,
                "UPDATE aposta_usuario a SET avisado_em = now()
                  WHERE jb_id IN (SELECT x.jb_id FROM aposta_usuario x WHERE x.avisado_em IS NULL
                                     AND NOT EXISTS (SELECT 1 FROM mov_jb_sorteio js JOIN mov_sorteio s USING (sorteio_id) WHERE js.jb_id = x.jb_id AND s.situacao <> 'F')
                                   ORDER BY x.jb_id LIMIT 50 FOR UPDATE SKIP LOCKED)
                RETURNING a.jb_id, a.usuario_id, EXISTS (SELECT 1 FROM push_inscricao p WHERE p.usuario_id = a.usuario_id AND p.resultado) AS pediu"
            )->fetchAll(PDO::FETCH_ASSOC));
            foreach ($lote as $a) {
                if (!$a['pediu']) {
                    continue;
                }
                try {
                    EnvioPush::enviar((int) $a['usuario_id'], 'resultado', 'Saiu o resultado', 'Veja como ficou a sua aposta.', "/apostas/{$a['jb_id']}");
                    $enviados++;
                } catch (Throwable $e) {
                    error_log("SiteApuracao aviso {$a['jb_id']}: " . SiteAuditoria::resumir($e));
                }
            }
        } while ($lote !== []);
        return $enviados;
    }

    /**
     * Deixa o que o item creditou igual ao prêmio apurado. Correção para menos tira do disponível; o que já foi gasto vira
     * `falta_centavos`, paga pelos próximos créditos.
     *
     * @param array<string, mixed> $item
     */
    private static function creditar(PDO $c, array $item, int $premio): void
    {
        [$id, $usuario] = [(int) $item['jb_sorteio_id'], (int) $item['usuario_id']];
        if ($item['lancamento_id'] === null) {
            $lancamento = Carteira::lancar($c, $usuario, 'premio', $premio, "premio:{$id}");
            SiteBanco::rodar($c, 'INSERT INTO aposta_premio (jb_sorteio_id, usuario_id, lancamento_id, premio_centavos) VALUES (?, ?, ?, ?)', [$id, $usuario, $lancamento, $premio]);
            return;
        }
        $diferenca = $premio - (int) $item['premio_centavos'];
        if ($diferenca === 0) {
            return;
        }
        // Com a carteira travada: outro crédito, até o de um item deste mesmo sorteio, pode ter pago parte da dívida.
        Carteira::travar($c, $usuario);
        $devendo = (int) SiteBanco::rodar($c, 'SELECT falta_centavos FROM aposta_premio WHERE jb_sorteio_id = ?', [$id])->fetchColumn();
        $versao = (int) $item['versao'] + 1;
        $chave = "ajuste:{$id}:{$versao}";
        // A dívida deste item é abatida antes: só o que passar dela entra na carteira.
        $falta = $diferenca > 0
            ? -min($diferenca, $devendo)
            : -$diferenca - Carteira::descontar($c, $usuario, -$diferenca, $chave, (int) $item['lancamento_id']);
        SiteBanco::rodar(
            $c,
            'UPDATE aposta_premio SET premio_centavos = ?, falta_centavos = falta_centavos + ?, versao = ? WHERE jb_sorteio_id = ?',
            [$premio, $falta, $versao, $id]
        );
        if ($diferenca + $falta > 0) {
            Carteira::lancar($c, $usuario, 'premio', $diferenca + $falta, $chave);
        }
    }
}
