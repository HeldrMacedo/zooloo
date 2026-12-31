<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Registry\TSession;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TLabel;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Site › Suporte: fila de chamados, o mais antigo primeiro. */
class SiteSuporteList extends TPage
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->form = new BootstrapFormBuilder('form_site_suporte');
        $this->form->setFormTitle('Suporte do site');
        $situacao = new TCombo('situacao');
        $situacao->addItems(SiteSuporte::SITUACOES);
        $situacao->setDefaultOption(false);
        $situacao->setSize('100%');
        $situacao->setValue(self::situacao());
        $this->form->addFields([new TLabel('Mostrar:')], [$situacao], [], []);
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');

        $this->datagrid = TelaSite::grade(['id' => 'Chamado', 'pessoa' => 'Pessoa', 'assunto' => 'Assunto', 'criado_em' => 'Aberto em', 'atualizado_em' => 'Última mudança', 'mensagens' => 'Mensagens']);
        $ver = new TDataGridAction(['SiteSuporteView', 'onVer']);
        $ver->setLabel('Abrir');
        $ver->setImage('far:comments blue');
        $ver->setField('id');
        $this->datagrid->addAction($ver);
        $this->datagrid->createModel();
        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        $quadro = new TPanelGroup();
        $quadro->add($this->datagrid)->style = 'overflow-x:auto';
        $quadro->addFooter($this->pageNavigation);
        $caixa = TelaSite::moldura(__CLASS__);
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
            $situacao = self::situacao();
            $r = SiteBanco::painel(fn (PDO $c) => RelatorioPaginacaoHelper::fetchPaginated(
                $c,
                "SELECT c.chamado_id AS id, u.nome || ' (' || u.login || ')' AS pessoa, c.assunto, c.criado_em, c.atualizado_em,
                        (SELECT count(*) FROM chamado_mensagem m WHERE m.chamado_id = c.chamado_id) AS mensagens
                   FROM chamado c JOIN usuario u USING (usuario_id) WHERE c.situacao = :situacao ORDER BY c.atualizado_em " . ($situacao === 'aberto' ? 'ASC' : 'DESC') . ', c.chamado_id',
                ['situacao' => $situacao],
                $pag['limit'],
                $pag['offset']
            ));
            $this->datagrid->clear();
            foreach ($r['rows'] as $l) {
                $l = (object) $l;
                $l->assunto = SiteSuporte::ASSUNTOS[$l->assunto];
                $l->criado_em = TelaSite::hora($l->criado_em);
                $l->atualizado_em = TelaSite::hora($l->atualizado_em);
                $this->datagrid->addItem($l);
            }
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $r['total'], $pag['param'], $pag['limit']);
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

    private static function situacao(): string
    {
        $situacao = TSession::getValue(__CLASS__ . '_situacao');
        return is_string($situacao) && isset(SiteSuporte::SITUACOES[$situacao]) ? $situacao : 'aberto';
    }
}
