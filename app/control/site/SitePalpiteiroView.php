<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Util\TActionLink;

/** Site › Comunidade › um perfil: palpites, denúncias, contas iguais, ranking e as ações da moderação. */
class SitePalpiteiroView extends TPage
{
    use DialogoOperador;

    private const VOLTA = 'onVer';
    private const ACOES = [
        'nome' => ['Trocar nome', 'fas:pen blue', 'O nome novo aparece na hora em todos os palpites e no ranking.', ['nome' => 'Nome novo:', 'motivo' => 'Motivo:']],
        'bloquear' => ['Bloquear perfil', 'fas:ban red', 'O perfil sai do feed e do ranking e não publica mais. A conta continua funcionando.', ['motivo' => 'Motivo:']],
        'desbloquear' => ['Desbloquear perfil', 'fas:unlock green', 'O perfil volta ao feed e ao ranking.', ['motivo' => 'Motivo:']],
        'encerrar_denuncias' => ['Encerrar denúncias', 'fas:check green', 'Tira da fila as denúncias abertas deste perfil.', ['motivo' => 'O que foi decidido:']],
        'ocultar' => ['Ocultar palpite', 'far:eye-slash red', 'O palpite sai do feed e não conta mais para o ranking da semana aberta.', ['motivo' => 'Motivo:']],
        'mostrar' => ['Mostrar palpite', 'far:eye green', 'O palpite volta ao feed e ao ranking da semana aberta.', ['motivo' => 'Motivo:']],
    ];
    private const LIMITE = 30;

    protected $loaded;

    public function onVer($param)
    {
        if ($this->loaded) {
            return; // pelo endereço, o framework chama de novo ao mostrar
        }
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $id = (int) ($param['id'] ?? 0);
            $d = SiteBanco::painel(fn (PDO $c) => self::ler($c, $id));
            $p = $d['perfil'];
            $quadro = TelaSite::quadro(
                htmlspecialchars("{$p['nome']}: {$p['pessoa']}") . ($p['bloqueado_em'] === null ? '' : '. Perfil bloqueado'),
                'Desde ' . TelaSite::hora($p['criado_em']) . '. Denúncias abertas: ' . count(array_filter($d['denuncias'], fn (array $l) => $l['resolvida_em'] === '')) . '.'
            );
            $links = [];
            foreach (['nome', $p['bloqueado_em'] === null ? 'bloquear' : 'desbloquear', 'encerrar_denuncias'] as $nome) {
                $links[] = new TActionLink(self::ACOES[$nome][0], new TAction([__CLASS__, 'onAbrir'], ['acao' => $nome, 'id' => $id]), null, null, null, self::ACOES[$nome][1]);
            }
            $links[] = new TActionLink('Ver a pessoa', new TAction(['SiteUsuarioView', 'onVer'], ['id' => $id]), null, null, null, 'far:user blue');
            $links[] = new TActionLink('Voltar', new TAction(['SiteComunidadeList', 'onReload']), null, null, null, 'fas:arrow-left');
            $quadro->addFooter(TelaSite::rodape($links));

            $abrir = new TDataGridAction([__CLASS__, 'onVer']);
            $abrir->setLabel('Abrir');
            $abrir->setImage('far:user blue');
            $abrir->setField('id');
            $caixa = TelaSite::moldura('SiteComunidadeList');
            $caixa->add($quadro);
            $caixa->add(TelaSite::tabela('Denúncias', ['criado_em' => 'Recebida em', 'motivo' => 'Motivo', 'resolvida_em' => 'Encerrada em'], $d['denuncias']));
            $caixa->add(TelaSite::tabela('Contas com o mesmo endereço e o mesmo palpite', ['semana' => 'Semana de', 'nome' => 'Palpiteiro', 'pessoa' => 'Pessoa', 'vezes' => 'Palpites iguais'], $d['iguais'], $abrir));
            $caixa->add(self::palpites($id, $d['palpites']));
            $caixa->add(TelaSite::tabela('Ranking', ['semana' => 'Semana de', 'posicao' => 'Posição', 'pontos' => 'Pontos', 'premio' => 'Prêmio', 'situacao' => 'Situação'], $d['ranking']));
            parent::add($caixa);
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function show()
    {
        if (!$this->loaded) {
            $this->onVer($_GET);
        }
        parent::show();
    }

    private static function executar(string $acao, int $id, array $param): void
    {
        [$motivo, $alvo] = [(string) ($param['motivo'] ?? ''), (int) ($param['alvo'] ?? 0)];
        match ($acao) {
            'nome' => ModeracaoSite::trocarNome($id, (string) ($param['nome'] ?? ''), $motivo),
            'bloquear', 'desbloquear' => ModeracaoSite::bloquear($id, $acao === 'bloquear', $motivo),
            'encerrar_denuncias' => ModeracaoSite::encerrarDenuncias($id, $motivo),
            'ocultar', 'mostrar' => ModeracaoSite::ocultar($alvo, $acao === 'ocultar', $motivo),
        };
    }

    /** @param list<array<string, mixed>> $linhas */
    private static function palpites(int $id, array $linhas): \Adianti\Widget\Container\TPanelGroup
    {
        $grade = TelaSite::grade(['alvo' => 'Palpite', 'criado_em' => 'Publicado em', 'sorteio' => 'Sorteio', 'milhares' => 'Milhares', 'pontos' => 'Pontos', 'situacao' => 'Situação']);
        foreach (['ocultar' => false, 'mostrar' => true] as $nome => $oculto) {
            $acao = new TDataGridAction([__CLASS__, 'onAbrir'], ['acao' => $nome, 'id' => $id]);
            $acao->setLabel(self::ACOES[$nome][0]);
            $acao->setImage(self::ACOES[$nome][1]);
            $acao->setField('alvo');
            $acao->setDisplayCondition(fn ($l) => $l->oculto === $oculto);
            $grade->addAction($acao);
        }
        $grade->createModel();
        foreach ($linhas as $linha) {
            $grade->addItem((object) $linha);
        }
        return TelaSite::quadro('Palpites', $linhas === [] ? '<span class="text-muted">Nada para mostrar.</span>' : $grade);
    }

    /** @return array<string, mixed> */
    private static function ler(PDO $c, int $id): array
    {
        $perfil = SiteBanco::linha(
            $c,
            "SELECT q.nome, q.criado_em, q.bloqueado_em, u.nome || ' (' || u.login || ')' AS pessoa FROM palpiteiro q JOIN usuario u USING (usuario_id) WHERE q.usuario_id = ?",
            [$id]
        ) ?? throw new BusinessException('Perfil não encontrado.');
        $todas = fn (string $sql, callable $fn) => array_map($fn, SiteBanco::rodar($c, $sql . ' LIMIT ' . self::LIMITE, [$id])->fetchAll(PDO::FETCH_ASSOC));
        return [
            'perfil' => $perfil,
            // Quem denunciou não aparece: a decisão é sobre o perfil.
            'denuncias' => $todas('SELECT criado_em, motivo, resolvida_em FROM denuncia WHERE alvo_id = ? ORDER BY resolvida_em DESC NULLS FIRST, denuncia_id DESC', fn (array $l) => [
                'criado_em' => TelaSite::hora($l['criado_em']), 'motivo' => ModeracaoSite::MOTIVOS[$l['motivo']], 'resolvida_em' => TelaSite::hora($l['resolvida_em']),
            ]),
            'iguais' => $todas(
                "SELECT q.usuario_id AS id, date_trunc('week', ms.data_sorteio)::date AS semana, q.nome, u.nome || ' (' || u.login || ')' AS pessoa, count(*) AS vezes
                   FROM palpite p JOIN mov_sorteio ms USING (sorteio_id) JOIN palpite o ON o.sorteio_id = p.sorteio_id AND o.assinatura = p.assinatura AND o.endereco = p.endereco AND o.usuario_id <> p.usuario_id AND o.excluido_em IS NULL
                   JOIN palpiteiro q ON q.usuario_id = o.usuario_id JOIN usuario u ON u.usuario_id = q.usuario_id
                  WHERE p.usuario_id = ? AND p.excluido_em IS NULL GROUP BY 1, 2, 3, 4, p.usuario_id
                  ORDER BY EXISTS (SELECT 1 FROM ranking_semana r WHERE r.usuario_id = p.usuario_id AND r.semana = date_trunc('week', min(ms.data_sorteio))::date AND r.situacao = 'revisar') DESC,
                           semana DESC, vezes DESC, 1",
                fn (array $l) => ['semana' => date('d/m/Y', (int) strtotime($l['semana']))] + $l
            ),
            'palpites' => $todas(
                "SELECT p.palpite_id AS alvo, p.criado_em, COALESCE(e.descricao_mobile, e.descricao) || ' de ' || to_char(ms.data_sorteio, 'DD/MM/YYYY') AS sorteio, p.assinatura AS milhares, p.pontos,
                        p.oculto_em, p.excluido_em, p.repetido FROM palpite p JOIN mov_sorteio ms USING (sorteio_id) JOIN cad_extracao e USING (extracao_id) WHERE p.usuario_id = ? ORDER BY p.palpite_id DESC",
                fn (array $l) => [
                    'criado_em' => TelaSite::hora($l['criado_em']), 'milhares' => str_replace(',', ', ', $l['milhares']), 'pontos' => $l['pontos'] ?? 'Sem resultado',
                    'oculto' => $l['excluido_em'] !== null ? null : $l['oculto_em'] !== null, // apagado pela pessoa: sem ação
                    'situacao' => $l['excluido_em'] !== null ? 'Apagado pela pessoa' : ($l['oculto_em'] !== null ? 'Oculto' : 'No site') . ($l['repetido'] ? '. Igual ao de conta já excluída' : ''),
                ] + $l
            ),
            'ranking' => $todas('SELECT semana, posicao, pontos, premio_tipo, premio_centavos, situacao FROM ranking_semana WHERE usuario_id = ? ORDER BY semana DESC', fn (array $l) => [
                'semana' => date('d/m/Y', (int) strtotime($l['semana'])), 'premio' => SiteRankingList::premio($l), 'situacao' => ModeracaoSite::SITUACOES[$l['situacao']],
            ] + $l),
        ];
    }
}
