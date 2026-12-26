<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Core\AdiantiCoreApplication;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Dialog\TQuestion;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Relatórios › Cobranças Pix: abre nas pagas a estornar. O estorno é feito no app da InfinitePay e só registrado aqui. */
class CobrancaPixList extends TPage
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_cobranca_pix');
        $this->form->setFormTitle('Cobranças Pix');
        $status = new TCombo('status');
        $status->addItems(CobrancaPix::STATUS);
        $status->setDefaultOption(false);
        $status->setSize('100%');
        $status->setValue(self::status());
        $this->form->addFields([new TLabel('Situação:')], [$status], [], []);
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';
        $colunas = [
            'pago_em' => 'Pago em', 'criado_em' => 'Criada em', 'vendedor' => 'Vendedor', 'valor' => 'Valor', 'valor_pago' => 'Valor pago',
            'capture_method' => 'Meio', 'motivo' => 'Motivo', 'jb_id' => 'Bilhete', 'transaction_nsu' => 'Transação InfinitePay',
            'estorno' => 'Estorno',
        ];
        foreach ($colunas as $campo => $rotulo) {
            $this->datagrid->addColumn(new TDataGridColumn($campo, $rotulo, 'left'));
        }
        $estornar = new TDataGridAction([$this, 'onEstornar']);
        $estornar->setLabel('Marcar como estornada');
        $estornar->setImage('fa:undo green');
        $estornar->setField('cobranca_id');
        $estornar->setDisplayCondition(fn ($c) => $c->status === 'ESTORNAR');
        $this->datagrid->addAction($estornar);
        $this->datagrid->createModel();
        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        $panel = new TPanelGroup();
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addFooter($this->pageNavigation);

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $container->add($this->form);
        $container->add($panel);
        parent::add($container);
    }

    private static function status(): string
    {
        $status = TSession::getValue(__CLASS__ . '_status');
        return isset(CobrancaPix::STATUS[$status]) ? $status : 'ESTORNAR';
    }

    public function onSearch($param)
    {
        $data = $this->form->getData();
        TSession::setValue(__CLASS__ . '_status', $data->status);
        $this->form->setData((object) ['status' => self::status()]);
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            $pag = RelatorioPaginacaoHelper::resolveParams($param);
            TTransaction::open('permission');
            $r = RelatorioPaginacaoHelper::fetchPaginated(
                TTransaction::get(),
                'SELECT c.cobranca_id, c.status, c.criado_em, c.pago_em, v.nome AS vendedor, c.valor, c.valor_pago, c.capture_method,
                        c.motivo, c.jb_id, c.transaction_nsu, c.estornado_em, u.name AS estornado_por
                   FROM mov_pix_cobranca c
                   JOIN cad_vendedor v ON v.vendedor_id = c.vendedor_id
                   LEFT JOIN system_users u ON u.id = c.estornado_usuario_id
                  WHERE c.status = :status
                  ORDER BY c.cobranca_id DESC',
                [':status' => self::status()],
                $pag['limit'],
                $pag['offset']
            );
            TTransaction::close();

            $quando = fn ($v) => $v ? date('d/m/Y H:i', strtotime($v)) : '';
            $this->datagrid->clear();
            foreach ($r['rows'] as $c) {
                $c = (object) $c;
                $c->estorno    = $c->estornado_em ? $quando($c->estornado_em) . ' ' . htmlspecialchars((string) $c->estornado_por) : '';
                $c->pago_em    = $quando($c->pago_em);
                $c->criado_em  = $quando($c->criado_em);
                $c->valor      = Dinheiro::de($c->valor)->formatar();
                $c->valor_pago = $c->valor_pago === null ? '' : Dinheiro::de($c->valor_pago)->formatar();
                foreach (['vendedor', 'motivo', 'capture_method', 'transaction_nsu'] as $campo) $c->$campo = htmlspecialchars((string) $c->$campo);
                $this->datagrid->addItem($c);
            }
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $r['total'], $pag['param'], $pag['limit']);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public static function onEstornar($param)
    {
        new TQuestion(
            'O estorno já foi feito no app da InfinitePay? Esta ação só registra; não devolve o dinheiro.',
            new TAction([__CLASS__, 'onConfirmEstornar'], ['cobranca_id' => (int) ($param['cobranca_id'] ?? 0)])
        );
    }

    public static function onConfirmEstornar($param)
    {
        try {
            CobrancaPix::marcarEstornada((int) ($param['cobranca_id'] ?? 0));
            AdiantiCoreApplication::loadPage(__CLASS__, 'onReload');
        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
        }
    }

    public function show()
    {
        if (!$this->loaded) $this->onReload();
        parent::show();
    }
}
