<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Registry\TSession;
use Adianti\Widget\Base\TElement;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Util\TActionLink;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Site › Ranking da semana: prêmios das semanas fechadas. O que espera revisão é liberado ou negado aqui. Os valores ficam em Parâmetros. */
class SiteRankingList extends TPage
{
    use DialogoOperador;

    private const VOLTA = 'onReload';
    private const ACOES = [
        'liberar' => ['Liberar prêmio', 'fas:check green', 'O prêmio é entregue agora. Confira antes as contas iguais no perfil.', ['motivo' => 'Motivo:']],
        'negar' => ['Negar prêmio', 'fas:ban red', 'A pessoa fica sem o prêmio, e a posição continua. Não dá para desfazer.', ['motivo' => 'Motivo:']],
        'fechar' => ['Fechar sem esperar', 'fas:lock orange', 'Os sorteios ainda abertos da semana contam como não realizados: zero ponto. Os prêmios são entregues agora. Não dá para desfazer.', ['motivo' => 'Motivo:']],
    ];

    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    /** Semanas que ainda não fecharam. */
    protected $esperando;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->form = new BootstrapFormBuilder('form_site_ranking');
        $this->form->setFormTitle('Ranking da semana');
        $situacao = new TCombo('situacao');
        $situacao->addItems(ModeracaoSite::SITUACOES);
        $situacao->setDefaultOption(false);
        $situacao->setSize('100%');
        $situacao->setValue(self::situacao());
        $this->form->addFields([new TLabel('Mostrar:')], [$situacao], [], []);
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');

        $this->datagrid = TelaSite::grade(['semana' => 'Semana de', 'posicao' => 'Posição', 'nome' => 'Palpiteiro', 'pontos' => 'Pontos', 'milhares' => 'Milhares', 'centenas' => 'Centenas', 'premio' => 'Prêmio']);
        foreach (['liberar', 'negar'] as $nome) {
            [$rotulo, $icone] = self::ACOES[$nome];
            $acao = new TDataGridAction([$this, 'onAbrir'], ['acao' => $nome]);
            $acao->setLabel($rotulo);
            $acao->setImage($icone);
            $acao->setField('id');
            $acao->setDisplayCondition(fn ($l) => $l->situacao === 'revisar');
            $this->datagrid->addAction($acao);
        }
        $ver = new TDataGridAction(['SitePalpiteiroView', 'onVer']);
        $ver->setLabel('Ver o perfil');
        $ver->setImage('far:user blue');
        $ver->setField('usuario_id');
        $ver->setParameter('id', '{usuario_id}');
        $ver->setDisplayCondition(fn ($l) => $l->tem_perfil);
        $this->datagrid->addAction($ver);
        $this->datagrid->createModel();
        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        $quadro = new TPanelGroup();
        $quadro->add($this->datagrid)->style = 'overflow-x:auto';
        $quadro->addFooter($this->pageNavigation);
        $this->esperando = new TElement('div');
        $caixa = TelaSite::moldura(__CLASS__);
        $caixa->add($this->esperando);
        $caixa->add($this->form);
        $caixa->add($quadro);
        parent::add($caixa);
    }

    public function onSearch($param)
    {
        TSession::setValue(__CLASS__ . '_situacao', $this->form->getData()->situacao);
        $this->form->setData((object) ['situacao' => self::situacao()]);
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $pag = RelatorioPaginacaoHelper::resolveParams($param);
            [$r, $esperando] = SiteBanco::painel(fn (PDO $c) => [RelatorioPaginacaoHelper::fetchPaginated(
                $c,
                "SELECT r.ranking_id AS id, r.usuario_id, r.semana, r.posicao, COALESCE(q.nome, 'Conta excluída') AS nome, q.usuario_id IS NOT NULL AS tem_perfil, r.pontos, r.milhares, r.centenas,
                        r.premio_tipo, r.premio_centavos, r.situacao
                   FROM ranking_semana r LEFT JOIN palpiteiro q USING (usuario_id) WHERE r.situacao = :situacao ORDER BY r.semana DESC, r.posicao, r.ranking_id",
                ['situacao' => self::situacao()],
                $pag['limit'],
                $pag['offset']
            ), Ranking::vencidas($c, new DateTimeImmutable())]);
            $this->datagrid->clear();
            foreach ($r['rows'] as $l) {
                $l = (object) $l;
                $l->premio = self::premio((array) $l);
                $l->semana = date('d/m/Y', (int) strtotime($l->semana));
                $this->datagrid->addItem($l);
            }
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $r['total'], $pag['param'], $pag['limit']);
            $this->esperando->clearChildren();
            if ($esperando !== []) {
                $aviso = TelaSite::quadro('Semana sem fechar', 'Fecha sozinha quando todos os sorteios com palpite tiverem resultado. Se um deles não aconteceu, feche por aqui. Com a comunidade fechada, nenhuma semana fecha.');
                $aviso->addFooter(TelaSite::rodape(array_map(
                    fn (string $s) => new TActionLink('Fechar a de ' . date('d/m/Y', (int) strtotime($s)), new TAction([__CLASS__, 'onAbrir'], ['acao' => 'fechar', 'id' => str_replace('-', '', $s)]), null, null, null, self::ACOES['fechar'][1]),
                    $esperando
                )));
                $this->esperando->add($aviso);
            }
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function show()
    {
        if (!$this->loaded) {
            $this->onReload();
        }
        parent::show();
    }

    /** @param array<string, mixed> $r linha de ranking_semana */
    public static function premio(array $r): string
    {
        return $r['premio_tipo'] === 'nenhum' ? '' : SiteParametro::PREMIOS[$r['premio_tipo']] . ', ' . Carteira::reais((int) $r['premio_centavos']);
    }

    private static function executar(string $acao, int $id, array $param): void
    {
        $motivo = (string) ($param['motivo'] ?? '');
        match ($acao) {
            'liberar' => ModeracaoSite::liberarPremio($id, $motivo),
            'negar' => ModeracaoSite::negarPremio($id, $motivo),
            'fechar' => ModeracaoSite::fecharSemana((string) preg_replace('/^(\d{4})(\d\d)(\d\d)$/', '$1-$2-$3', (string) $id), $motivo), // o id é a data
        };
    }

    private static function situacao(): string
    {
        $situacao = TSession::getValue(__CLASS__ . '_situacao');
        return is_string($situacao) && isset(ModeracaoSite::SITUACOES[$situacao]) ? $situacao : 'revisar';
    }
}
