<?php

/** Moderação da comunidade pelo painel. Toda ação pede motivo e entra na auditoria do operador. */
class ModeracaoSite
{
    public const MOTIVOS = ['nome' => 'Nome ofensivo ou que imita outro', 'fraude' => 'Fraude ou várias contas', 'outro' => 'Outro'];
    public const SITUACOES = ['sem_premio' => 'Sem prêmio', 'premiado' => 'Premiado', 'revisar' => 'Espera revisão', 'negado' => 'Negado'];

    public static function ocultar(int $palpiteId, bool $ocultar, string $motivo): void
    {
        self::agir($motivo, function (PDO $c, string $motivo) use ($palpiteId, $ocultar): void {
            $p = SiteBanco::linha($c, 'SELECT usuario_id, oculto_em FROM palpite WHERE palpite_id = ? FOR UPDATE', [$palpiteId]) ?? throw new BusinessException('Palpite não encontrado.');
            if (($p['oculto_em'] !== null) === $ocultar) {
                throw new BusinessException($ocultar ? 'Este palpite já está oculto.' : 'Este palpite já aparece.');
            }
            SiteBanco::rodar($c, 'UPDATE palpite SET oculto_em = ' . ($ocultar ? 'now()' : 'NULL') . ' WHERE palpite_id = ?', [$palpiteId]);
            OperadorSite::registrar($c, $ocultar ? 'palpite_oculto' : 'palpite_visivel', (int) $p['usuario_id'], "palpite {$palpiteId}", null, null, $motivo);
        });
    }

    public static function trocarNome(int $usuarioId, string $nome, string $motivo): void
    {
        self::agir($motivo, function (PDO $c, string $motivo) use ($usuarioId, $nome): void {
            $atual = self::travar($c, $usuarioId)['nome'];
            $nome = Palpiteiro::nome($nome);
            if ($nome === $atual) {
                throw new BusinessException('O nome já é este.');
            }
            Palpiteiro::gravar(
                $c,
                'UPDATE palpiteiro q SET nome = n.nome, chave = n.chave FROM (SELECT CAST(? AS varchar) AS nome, CAST(? AS varchar) AS chave, CAST(? AS integer) AS id) n
                  WHERE q.usuario_id = n.id AND NOT EXISTS (SELECT 1 FROM palpiteiro o WHERE o.chave = n.chave AND o.usuario_id <> n.id)',
                $nome,
                $usuarioId
            );
            OperadorSite::registrar($c, 'palpiteiro_nome', $usuarioId, null, $atual, $nome, $motivo);
        });
    }

    /** O perfil some do feed e do ranking. A conta continua: para ela, use Site › Usuários. */
    public static function bloquear(int $usuarioId, bool $bloquear, string $motivo): void
    {
        self::agir($motivo, function (PDO $c, string $motivo) use ($usuarioId, $bloquear): void {
            if ((self::travar($c, $usuarioId)['bloqueado_em'] !== null) === $bloquear) {
                throw new BusinessException($bloquear ? 'Este perfil já está bloqueado.' : 'Este perfil não está bloqueado.');
            }
            SiteBanco::rodar($c, 'UPDATE palpiteiro SET bloqueado_em = ' . ($bloquear ? 'now()' : 'NULL') . ' WHERE usuario_id = ?', [$usuarioId]);
            OperadorSite::registrar($c, $bloquear ? 'palpiteiro_bloqueado' : 'palpiteiro_desbloqueado', $usuarioId, null, null, null, $motivo);
        });
    }

    /** Tira da fila as denúncias abertas do perfil, com ou sem outra ação. */
    public static function encerrarDenuncias(int $usuarioId, string $motivo): void
    {
        self::agir($motivo, function (PDO $c, string $motivo) use ($usuarioId): void {
            self::travar($c, $usuarioId);
            $quantas = SiteBanco::rodar($c, 'UPDATE denuncia SET resolvida_em = now() WHERE alvo_id = ? AND resolvida_em IS NULL', [$usuarioId])->rowCount();
            if ($quantas === 0) {
                throw new BusinessException('Este perfil não tem denúncia aberta.');
            }
            OperadorSite::registrar($c, 'denuncias_encerradas', $usuarioId, "{$quantas} denúncia(s)", null, null, $motivo);
        });
    }

    /** Prêmio que esperava revisão: a validade do brinde conta da liberação. */
    public static function liberarPremio(int $rankingId, string $motivo): void
    {
        Ranking::avisar(...self::decidir($rankingId, 'premiado', 'premio_liberado', $motivo));
    }

    public static function negarPremio(int $rankingId, string $motivo): void
    {
        self::decidir($rankingId, 'negado', 'premio_negado', $motivo);
    }

    /** Fecha a semana vencida sem esperar sorteio que não aconteceu: o painel não encerra sorteio sem números. */
    public static function fecharSemana(string $semana, string $motivo): void
    {
        $receberam = self::agir($motivo, function (PDO $c, string $motivo) use ($semana): array {
            $agora = new DateTimeImmutable();
            Palpite::exigirAtiva($c);
            if (!in_array($semana, Ranking::vencidas($c, $agora), true)) {
                throw new BusinessException('Esta semana já fechou ou ainda não terminou. Atualize a lista.');
            }
            $receberam = Ranking::fecharSemana($c, $semana, $agora, true) ?? throw new BusinessException('Há resultado ainda sem pontuar. Tente de novo em um minuto.');
            OperadorSite::registrar($c, 'semana_fechada', null, "semana {$semana}", null, null, $motivo);
            return $receberam;
        });
        array_map(fn (int $id) => Ranking::avisar($id, $semana), $receberam);
    }

    /** @return array{int, string} dono do prêmio e semana */
    private static function decidir(int $rankingId, string $situacao, string $evento, string $motivo): array
    {
        return self::agir($motivo, function (PDO $c, string $motivo) use ($rankingId, $situacao, $evento): array {
            $dono = SiteBanco::linha($c, 'SELECT usuario_id FROM ranking_semana WHERE ranking_id = ?', [$rankingId]) ?? throw new BusinessException('Prêmio não encontrado.');
            $u = (array) SiteConta::travar($c, (int) $dono['usuario_id']);
            $r = (array) SiteBanco::linha($c, 'SELECT * FROM ranking_semana WHERE ranking_id = ? FOR UPDATE', [$rankingId]);
            if ($r['situacao'] !== 'revisar') {
                throw new BusinessException('Este prêmio já foi decidido. Atualize a lista.');
            }
            $lancamento = null;
            if ($situacao === 'premiado') {
                $perfil = SiteBanco::linha($c, 'SELECT bloqueado_em FROM palpiteiro WHERE usuario_id = ?', [$r['usuario_id']]);
                if ($u['excluido_em'] !== null || $u['bloqueado_em'] !== null || $perfil === null || $perfil['bloqueado_em'] !== null) {
                    throw new BusinessException('A conta ou o perfil está bloqueado ou foi excluído. Negue o prêmio ou desbloqueie antes.');
                }
                $lancamento = Ranking::creditar($c, $r);
                Ranking::presentear($c, $r, new DateTimeImmutable());
            }
            SiteBanco::rodar($c, 'UPDATE ranking_semana SET situacao = ?, lancamento_id = ? WHERE ranking_id = ?', [$situacao, $lancamento, $rankingId]);
            $premio = SiteParametro::PREMIOS[$r['premio_tipo']] . ', ' . Carteira::reais((int) $r['premio_centavos']);
            OperadorSite::registrar($c, $evento, (int) $r['usuario_id'], "semana {$r['semana']}, {$r['posicao']}º lugar", null, $premio, $motivo);
            return [(int) $r['usuario_id'], $r['semana']];
        });
    }

    /**
     * @template T
     * @param callable(PDO, string): T $fn
     * @return T
     */
    private static function agir(string $motivo, callable $fn)
    {
        OperadorSite::exigir();
        $motivo = OperadorSite::texto($motivo, 300, 'Informe o motivo.');
        return SiteBanco::painel(fn (PDO $c) => $fn($c, $motivo));
    }

    /** A conta primeiro, como em `Ranking::fecharSemana`: bloqueio e prêmio não se cruzam. @return array<string, mixed> */
    private static function travar(PDO $c, int $usuarioId): array
    {
        SiteConta::travar($c, $usuarioId);
        return SiteBanco::linha($c, 'SELECT nome, bloqueado_em FROM palpiteiro WHERE usuario_id = ? FOR UPDATE', [$usuarioId]) ?? throw new BusinessException('Perfil não encontrado.');
    }
}
