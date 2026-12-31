<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Util\TActionLink;

/** Site › Suporte › um chamado: a conversa, a resposta e o encerramento. */
class SiteSuporteView extends TPage
{
    use DialogoOperador;

    private const VOLTA = 'onVer';
    private const ACOES = [
        'responder' => ['Responder', 'fas:reply blue', 'A pessoa lê a resposta no site. Não peça senha nem código.', ['texto' => 'Mensagem:']],
        'encerrar' => ['Encerrar', 'fas:check green', 'Chamado encerrado não recebe mais mensagem. O motivo fica só na auditoria.', ['motivo' => 'Motivo:']],
    ];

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
            [$chamado, $mensagens] = SiteBanco::painel(fn (PDO $c) => [
                SiteBanco::linha($c, 'SELECT c.chamado_id, c.usuario_id, c.assunto, c.situacao, u.nome, u.login FROM chamado c JOIN usuario u USING (usuario_id) WHERE c.chamado_id = ?', [$id]),
                SiteBanco::rodar(
                    $c,
                    'SELECT m.texto, m.criado_em, m.operador_id, o.name AS operador FROM chamado_mensagem m LEFT JOIN public.system_users o ON o.id = m.operador_id
                      WHERE m.chamado_id = ? ORDER BY m.mensagem_id',
                    [$id]
                )->fetchAll(PDO::FETCH_ASSOC),
            ]);
            if ($chamado === null) {
                throw new BusinessException('Chamado não encontrado.');
            }
            $html = '<ul class="zoo-timeline">';
            foreach ($mensagens as $m) {
                $autor = $m['operador_id'] === null ? $chamado['nome'] : 'Equipe: ' . ($m['operador'] ?? $m['operador_id']);
                $html .= '<li class="zoo-timeline-item"><div class="zoo-timeline-title"><h4>' . htmlspecialchars($autor) . '</h4><small class="text-muted">' . TelaSite::hora($m['criado_em'])
                    . '</small></div><div class="zoo-timeline-body">' . nl2br(htmlspecialchars($m['texto'])) . '</div></li>';
            }
            $titulo = "Chamado {$id}: " . SiteSuporte::ASSUNTOS[$chamado['assunto']] . ', ' . htmlspecialchars("{$chamado['nome']} ({$chamado['login']})") . '. ' . SiteSuporte::SITUACOES[$chamado['situacao']];
            $quadro = TelaSite::quadro($titulo, $html . '</ul>');
            $links = [];
            if ($chamado['situacao'] !== 'encerrado') {
                foreach (self::ACOES as $nome => [$rotulo, $icone]) {
                    $links[] = new TActionLink($rotulo, new TAction([__CLASS__, 'onAbrir'], ['acao' => $nome, 'id' => $id]), null, null, null, $icone);
                }
            }
            $links[] = new TActionLink('Ver a pessoa', new TAction(['SiteUsuarioView', 'onVer'], ['id' => $chamado['usuario_id']]), null, null, null, 'far:user blue');
            $links[] = new TActionLink('Voltar', new TAction(['SiteSuporteList', 'onReload']), null, null, null, 'fas:arrow-left');
            $quadro->addFooter(TelaSite::rodape($links));
            $caixa = TelaSite::moldura('SiteSuporteList');
            $caixa->add($quadro);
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
        $acao === 'responder' ? SiteSuporte::atender($id, (string) ($param['texto'] ?? '')) : SiteSuporte::encerrar($id, (string) ($param['motivo'] ?? ''));
    }
}
