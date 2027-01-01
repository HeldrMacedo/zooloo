<?php

/**
 * Brinde do ranking: uma aposta sem custo no 1º prêmio, na extração que a pessoa escolhe. O bilhete tem total zero e o valor de palpite do
 * brinde, e a apuração da banca o paga como qualquer outro. Só entra onde o Jogo do Bicho do site aceita aposta (`SiteAposta::liberados`).
 */
final class Brinde
{
    /** Tipo do brinde => sigla da modalidade. */
    public const TIPOS = ['milhar' => 'M', 'centena' => 'C', 'dezena' => 'D'];
    private const ISO = 'YYYY-MM-DD"T"HH24:MI:SS"-03:00"';

    public static function conceder(PDO $c, int $rankingId, int $usuarioId, string $tipo, int $centavos, DateTimeImmutable $agora): void
    {
        $vence = $agora->modify('+' . Carteira::parametro($c, 'brinde_validade_dias') . ' days');
        SiteBanco::rodar(
            $c,
            'INSERT INTO brinde (ranking_id, usuario_id, tipo, valor_centavos, criado_em, vence_em) VALUES (?, ?, ?, ?, ?, ?)',
            [$rankingId, $usuarioId, $tipo, $centavos, $agora->format(DATE_ATOM), $vence->format(DATE_ATOM)]
        );
    }

    /** @return list<array<string, mixed>> do mais novo ao mais antigo */
    public static function lista(PDO $c, int $usuarioId, DateTimeImmutable $agora): array
    {
        $linhas = SiteBanco::rodar(
            $c,
            "SELECT brinde_id AS id, tipo, valor_centavos, to_char(vence_em AT TIME ZONE 'America/Sao_Paulo', '" . self::ISO . "') AS vence_em, jb_id AS aposta_id,
                    CASE WHEN jb_id IS NOT NULL THEN 'usado' WHEN vence_em < CAST(? AS timestamptz) THEN 'vencido' ELSE 'disponivel' END AS situacao
               FROM brinde WHERE usuario_id = ? ORDER BY brinde_id DESC LIMIT 50",
            [$agora->format(DATE_ATOM), $usuarioId]
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn (array $b) => ['id' => (int) $b['id'], 'valor_centavos' => (int) $b['valor_centavos'], 'aposta_id' => $b['aposta_id'] === null ? null : (int) $b['aposta_id']] + $b, $linhas);
    }

    /**
     * Troca o brinde por um bilhete. A mesma chave devolve a aposta que já existe. Chamar com a conta travada. Travas: conta, brinde e
     * depois as de `SiteAposta::gravar`.
     */
    public static function usar(PDO $c, int $usuarioId, mixed $id, mixed $sorteio, mixed $palpite, string $chave): int
    {
        if (!is_int($id) || !is_int($sorteio) || !is_string($palpite)) {
            throw new BusinessException('Escolha o brinde, o número e a extração.');
        }
        $pedido = hash('sha256', json_encode(['brinde', $id, $sorteio, $palpite], JSON_THROW_ON_ERROR));
        $feita = SiteAposta::daChave($c, $usuarioId, $chave, $pedido);
        if ($feita !== null) {
            return $feita;
        }
        SiteConta::exigirLiberada($c, $usuarioId);
        $b = SiteBanco::linha($c, 'SELECT tipo, valor_centavos, vence_em, jb_id FROM brinde WHERE brinde_id = ? AND usuario_id = ? FOR UPDATE', [$id, $usuarioId]);
        if ($b === null) {
            throw new BusinessException('Brinde não encontrado.');
        }
        if ($b['jb_id'] !== null) {
            throw new BusinessException('Este brinde já foi usado.');
        }
        $modalidade = self::modalidade($c, $b['tipo']) ?? throw new BusinessException('Este jogo não está disponível no site.');
        SiteAposta::travarSorteios($c, [$sorteio]);
        $area = SiteAposta::area($c);
        $item = SiteAposta::conferir($c, [
            'modalidade_id' => (int) $modalidade['modalidade_id'], 'sorteio_id' => $sorteio, 'palpites' => [$palpite], 'colocacao_inicial' => 1, 'colocacao_final' => 1,
            'valor_palpite' => Dinheiro::deCentavos((int) $b['valor_centavos'])->paraBanco(), 'rateado' => true,
        ], $area);
        // Depois das regras: o sorteio existe e está aberto. Vale a hora limite dele, e não a de agora.
        $serve = SiteBanco::linha(
            $c,
            "SELECT 1 FROM mov_sorteio ms JOIN cad_extracao e USING (extracao_id) WHERE ms.sorteio_id = ?
                AND (ms.data_sorteio + e.hora_limite) AT TIME ZONE 'America/Sao_Paulo' <= CAST(? AS timestamptz)",
            [$sorteio, $b['vence_em']]
        );
        if ($serve === null) {
            $vence = (new DateTimeImmutable($b['vence_em']))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y \à\s H:i');
            throw new BusinessException("Este brinde vale para extrações até {$vence}.");
        }
        // Sem custo e sem valor digitado: não soma na venda nem pode ser repetido.
        $aposta = SiteAposta::gravar($c, [['total_jogo' => 0, 'valor_digitado' => null] + $item], $area);
        SiteBanco::rodar($c, 'UPDATE brinde SET jb_id = ? WHERE brinde_id = ?', [$aposta, $id]);
        SiteBanco::rodar($c, 'INSERT INTO aposta_usuario (jb_id, usuario_id, chave, pedido) VALUES (?, ?, ?, ?)', [$aposta, $usuarioId, $chave, $pedido]);
        SiteAuditoria::registrar($c, $usuarioId, 'usou_brinde', "brinde {$id}, aposta {$aposta}");
        return $aposta;
    }

    /** Aposta cancelada: o brinde volta, com o vencimento que tinha. */
    public static function devolver(PDO $c, int $aposta): void
    {
        SiteBanco::rodar($c, 'UPDATE brinde SET jb_id = NULL WHERE jb_id = ?', [$aposta]);
    }

    /** O brinde precisa servir para quem ganhar: o Jogo do Bicho do site aberto e um valor que a modalidade aceita hoje na área dele. */
    public static function validarValor(PDO $c, string $tipo, int $centavos): void
    {
        if (!in_array(1, SiteAposta::liberados($c), true)) {
            throw new BusinessException('Prêmio em brinde: o Jogo do Bicho do site ainda não aceita apostas neste ambiente, e quem ganhasse não conseguiria usar. Escolha créditos ou sem prêmio.');
        }
        $m = self::modalidade($c, $tipo) ?? throw new BusinessException("Prêmio {$tipo}: a modalidade não está ativa.");
        $minimo = max(Dinheiro::de($m['valor_minimo_aposta'])->centavos(), Dinheiro::de($m['valor_minimo_premio'])->centavos(), 1);
        if ($centavos < $minimo) {
            throw new BusinessException("Prêmio {$tipo}: o valor mínimo da modalidade é " . Carteira::reais($minimo) . '.');
        }
        ApostaRegras::validarLimitePalpite($c, $m['modalidade_id'], SiteAposta::area($c), Dinheiro::deCentavos($centavos)->paraBanco());
    }

    /**
     * Avisa uma vez quem tem brinde que vence em um dia. Um por transação, marcado antes do envio: interrompida no meio, a tarefa perde no
     * máximo o aviso que estava enviando.
     *
     * @return int avisos
     */
    public static function avisar(?DateTimeImmutable $agora = null): int
    {
        $agora = ($agora ?? new DateTimeImmutable())->format(DATE_ATOM);
        $avisos = 0;
        while (true) {
            $usuario = SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
                $c,
                "UPDATE brinde SET avisado_em = CAST(:agora AS timestamptz) WHERE brinde_id = (
                    SELECT brinde_id FROM brinde WHERE jb_id IS NULL AND avisado_em IS NULL AND vence_em > CAST(:agora AS timestamptz)
                       AND vence_em <= CAST(:agora AS timestamptz) + interval '1 day' ORDER BY brinde_id LIMIT 1 FOR UPDATE SKIP LOCKED)
                 RETURNING usuario_id",
                ['agora' => $agora]
            )->fetchColumn());
            if ($usuario === false) {
                return $avisos;
            }
            try {
                EnvioPush::enviar((int) $usuario, 'brinde', 'Seu brinde está para vencer', 'Use até amanhã, na extração que você escolher.', '/palpites/brindes');
                $avisos++;
            } catch (Throwable $e) {
                error_log('Brinde aviso: ' . SiteAuditoria::resumir($e));
            }
        }
    }

    /** @return array<string, mixed>|null */
    private static function modalidade(PDO $c, string $tipo): ?array
    {
        return SiteBanco::linha(
            $c,
            "SELECT m.modalidade_id, m.valor_minimo_aposta, m.valor_minimo_premio FROM cad_modalidade m JOIN int_jogo j USING (jogo_id)
              WHERE trim(j.abreviacao) = ? AND j.filtro_banca = 1 AND m.ativo = 'S' AND j.ativo = 'S' ORDER BY m.modalidade_id LIMIT 1",
            [self::TIPOS[$tipo]]
        );
    }
}
