<?php

/** Perfil público de quem publica palpites: só o nome escolhido. Nome real, e-mail, usuário e número da conta nunca saem. */
final class Palpiteiro
{
    /** Trechos barrados em qualquer lugar do nome, já no formato de `chave`. */
    private const BARRADOS = [
        'admin', 'zooloo', 'zoolo', 'oficial', 'suporte', 'atendimento', 'moderador', 'gerente', 'sistema', 'equipe', 'infinitepay', 'caralho', 'buceta', 'boceta',
        'arrombad', 'cuzao', 'foder', 'fodase', 'piroca', 'punheta', 'xoxota', 'xereca', 'crioulo', 'nazista', 'hitler', 'estupr', 'pedofil', 'traficante',
    ];
    /** Dentro de outra palavra são inocentes: disputa, enviado, bicharada. */
    private const BARRADOS_INTEIROS = ['cu', 'pau', 'pica', 'rola', 'porra', 'puta', 'puto', 'viado', 'bicha', 'nazi', 'banca', 'zoo', 'site'];

    private const VISIVEL = 'q.bloqueado_em IS NULL AND u.bloqueado_em IS NULL AND u.excluido_em IS NULL';
    /** `palpiteiro q` com a conta, só de quem aparece no site. */
    public const JOIN = 'JOIN palpiteiro q ON q.usuario_id = p.usuario_id JOIN usuario u ON u.usuario_id = q.usuario_id AND ' . self::VISIVEL;

    public static function nome(mixed $valor): string
    {
        $nome = is_string($valor) ? trim($valor) : '';
        if (!preg_match('/^[A-Za-z][A-Za-z0-9._]{2,19}$/D', $nome)) {
            throw new BusinessException('O nome de palpiteiro deve ter de 3 a 20 caracteres, começar com letra e usar só letras sem acento, números, ponto ou sublinhado.');
        }
        $chave = self::chave($nome);
        foreach (self::BARRADOS as $termo) {
            if (str_contains($chave, $termo)) {
                throw new BusinessException('Este nome não é permitido. Escolha outro.');
            }
        }
        $partes = array_map([self::class, 'chave'], preg_split('/[._]+/', $nome) ?: []);
        $semNumero = strtolower(rtrim($nome, '0123456789._'));
        if (strlen($chave) < 3 || array_intersect([...$partes, $chave, $semNumero], self::BARRADOS_INTEIROS) !== []) {
            throw new BusinessException('Este nome não é permitido. Escolha outro.');
        }
        return $nome;
    }

    /** O que faz dois nomes serem o mesmo: sem caixa, sem separador e com número no lugar de letra desfeito. */
    public static function chave(string $nome): string
    {
        return strtr(str_replace(['.', '_'], '', strtolower($nome)), '013457', 'oieast');
    }

    /** O nome é definitivo: só a moderação troca. Chamar com a conta travada. */
    public static function criar(PDO $c, int $usuarioId, mixed $nome): void
    {
        $nome = self::nome($nome);
        $atual = SiteBanco::linha($c, 'SELECT nome FROM palpiteiro WHERE usuario_id = ?', [$usuarioId]);
        if ($atual !== null) {
            if ($atual['nome'] === $nome) {
                return; // reenvio depois de uma resposta perdida
            }
            throw new BusinessException('Você já tem um nome de palpiteiro, e ele é definitivo.');
        }
        self::gravar($c, 'INSERT INTO palpiteiro (nome, chave, usuario_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING', $nome, $usuarioId);
        SiteAuditoria::registrar($c, $usuarioId, 'criou_palpiteiro');
    }

    /** `$sql` recebe nome, chave e usuário, e não grava nada quando outro já tem a chave. O nome é público e não pode entregar o usuário de entrada. */
    public static function gravar(PDO $c, string $sql, string $nome, int $usuarioId): void
    {
        $login = (string) SiteBanco::rodar($c, 'SELECT login FROM usuario WHERE usuario_id = ?', [$usuarioId])->fetchColumn();
        if (self::chave($login) === self::chave($nome)) {
            throw new BusinessException('Use um nome diferente do usuário de entrada: ele aparece para todos.');
        }
        if (SiteBanco::rodar($c, $sql, [$nome, self::chave($nome), $usuarioId])->rowCount() === 0) {
            throw new BusinessException('Este nome já está em uso, ou é parecido demais com outro. Escolha outro.');
        }
    }

    /** Número da conta de um perfil visível, pelo nome. */
    public static function id(PDO $c, mixed $nome): int
    {
        $linha = is_string($nome) ? SiteBanco::linha(
            $c,
            'SELECT q.usuario_id FROM palpiteiro q JOIN usuario u USING (usuario_id) WHERE lower(q.nome) = lower(?) AND ' . self::VISIVEL,
            [$nome]
        ) : null;
        return (int) ($linha['usuario_id'] ?? throw new BusinessException('Perfil não encontrado.'));
    }

    /** @return array<string, mixed> */
    public static function perfil(PDO $c, int $usuarioId, ?int $leitor, DateTimeImmutable $agora): array
    {
        $p = (array) SiteBanco::linha(
            $c,
            "SELECT q.nome, to_char(q.criado_em AT TIME ZONE 'America/Sao_Paulo', 'YYYY-MM-DD') AS desde, q.bloqueado_em IS NOT NULL AS bloqueado,
                    (SELECT count(*) FROM seguidor s WHERE s.seguido_id = q.usuario_id) AS seguidores,
                    (SELECT count(*) FROM seguidor s WHERE s.usuario_id = q.usuario_id) AS seguindo,
                    EXISTS (SELECT 1 FROM seguidor s WHERE s.seguido_id = q.usuario_id AND s.usuario_id = CAST(:leitor AS integer)) AS seguido,
                    t.palpites, t.acertos, t.pontos
               FROM palpiteiro q CROSS JOIN LATERAL (
                    SELECT count(*) AS palpites, count(*) FILTER (WHERE p.pontos > 0) AS acertos, COALESCE(sum(p.pontos), 0) AS pontos
                      FROM palpite p WHERE p.usuario_id = q.usuario_id AND p.excluido_em IS NULL AND p.oculto_em IS NULL) t
              WHERE q.usuario_id = :id",
            ['id' => $usuarioId, 'leitor' => $leitor]
        );
        return ['proprio' => $usuarioId === $leitor, 'semana' => Ranking::posicao($c, Ranking::semana($agora), $usuarioId)] + $p;
    }

    /** Segue ou deixa de seguir. Repetir não muda nada. */
    public static function seguir(PDO $c, int $usuarioId, int $seguido, bool $seguir): void
    {
        if ($usuarioId === $seguido) {
            throw new BusinessException('Você não pode seguir a si mesmo.');
        }
        SiteBanco::rodar($c, $seguir ? 'INSERT INTO seguidor (usuario_id, seguido_id) VALUES (?, ?) ON CONFLICT DO NOTHING' : 'DELETE FROM seguidor WHERE usuario_id = ? AND seguido_id = ?', [$usuarioId, $seguido]);
    }

    /** Uma denúncia aberta por pessoa e perfil: repetir não enche a fila. */
    public static function denunciar(PDO $c, int $usuarioId, int $alvo, mixed $motivo): void
    {
        if (!is_string($motivo) || !isset(ModeracaoSite::MOTIVOS[$motivo])) {
            throw new BusinessException('Escolha o motivo da denúncia.');
        }
        if ($usuarioId === $alvo) {
            throw new BusinessException('Você não pode denunciar a si mesmo.');
        }
        SiteBanco::rodar($c, 'INSERT INTO denuncia (usuario_id, alvo_id, motivo) VALUES (?, ?, ?) ON CONFLICT DO NOTHING', [$usuarioId, $alvo, $motivo]);
    }
}
