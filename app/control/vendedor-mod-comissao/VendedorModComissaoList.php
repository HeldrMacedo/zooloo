<?php

use Adianti\Base\TStandardList;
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
use Adianti\Widget\Datagrid\TPageNavigation;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Dialog\TQuestion;
use Adianti\Widget\Form\TButton;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Util\TDropDown;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

class VendedorModComissaoList extends TStandardList
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $formgrid;
    protected $deleteButton;
    protected $transformCallback;
    protected $filter_label;

    public function __construct()
    {
        parent::__construct();

        parent::setDatabase('permission');
        parent::setActiveRecord('VendedorModComissao');
        parent::setDefaultOrder('vendedor_mod_comissao_id');
        parent::addFilterField('vendedor_mod_comissao_id', '=', 'vendedor_mod_comissao_id');
        parent::addFilterField('area_id', '=', 'area_id');
        parent::addFilterField('modalidade_id', '=', 'modalidade_id');
        parent::addFilterField('vendedor_id', '=', 'vendedor_id');

        parent::setAfterSearchCallback([$this, 'onAfterSearch']);

        parent::setLimit(TSession::getValue(__CLASS__.'_limit') ?? 10);

        // Formulário de busca
        $this->form = new BootstrapFormBuilder('form_search_vendedor_mod_comissao_list');
        $this->form->setFormTitle('Vendedor Comissão Modalidade');

        $id = new TEntry('vendedor_mod_comissao_id');
        $area_id = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao');
        $modalidade_id = new TDBCombo('modalidade_id', 'permission', 'Modalidade', 'modalidade_id', 'apresentacao', 'ordem', Modalidade::criteriaJb());
        $vendedor_id = new TDBCombo('vendedor_id', 'permission', 'Vendedor', 'vendedor_id', 'nome', 'nome');

        $this->form->addFields([new TLabel('Id')], [$id]);
        $this->form->addFields([new TLabel('Área')], [$area_id]);
        $this->form->addFields([new TLabel('Modalidade')], [$modalidade_id]);
        $this->form->addFields([new TLabel('Vendedor')], [$vendedor_id]);

        $id->setSize('30%');
        $area_id->setSize('100%');
        $modalidade_id->setSize('100%');
        $vendedor_id->setSize('100%');
        $vendedor_id->enableSearch();

        $this->form->setData(TSession::getValue(__CLASS__.'_filter_data'));

        $btn = $this->form->addAction(_t('Find'), new TAction(array($this, 'onSearch')), 'fa:search');
        $btn->class = 'btn btn-sm btn-primary';

        // Datagrid
        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';
        $this->datagrid->setHeight(320);

        $column_id = new TDataGridColumn('vendedor_mod_comissao_id', 'Id', 'center', 50);
        $column_area = new TDataGridColumn('area_id', 'Área', 'left');
        $column_modalidade = new TDataGridColumn('modalidade_id', 'Modalidade', 'left');
        $column_vendedor = new TDataGridColumn('vendedor_id', 'Vendedor', 'left');
        $column_comissao = new TDataGridColumn('comissao', 'Comissão', 'right');

        // Vazio = vale para todas as áreas/modalidades e todos os vendedores.
        $column_area->setTransformer(fn($value, $object) => $value ? $object->area->descricao : 'Todas');
        $column_modalidade->setTransformer(fn($value, $object) => $value ? $object->modalidade->apresentacao : 'Todas');
        $column_vendedor->setTransformer(fn($value, $object) => $value ? $object->vendedor->nome : 'Todos');

        $column_comissao->setTransformer(function($value, $object, $row) {
            return number_format((float) $value, 2, ',', '.') . '%';
        });

        $this->datagrid->addColumn($column_id);
        $this->datagrid->addColumn($column_area);
        $this->datagrid->addColumn($column_modalidade);
        $this->datagrid->addColumn($column_vendedor);
        $this->datagrid->addColumn($column_comissao);

        // Ordenação
        $order_id = new TAction(array($this, 'onReload'));
        $order_id->setParameter('order', 'vendedor_mod_comissao_id');
        $column_id->setAction($order_id);

        // Ações do datagrid
        $action_edit = new TDataGridAction(['VendedorModComissaoForm', 'onEdit'], ['register_state' => 'false']);
        $action_edit->setButtonClass('btn btn-default');
        $action_edit->setLabel(_t('Edit'));
        $action_edit->setImage('far:edit blue');
        $action_edit->setField('vendedor_mod_comissao_id');
        $this->datagrid->addAction($action_edit);

        $action_del = new TDataGridAction(array($this, 'onDelete'));
        $action_del->setButtonClass('btn btn-default');
        $action_del->setLabel(_t('Delete'));
        $action_del->setImage('far:trash-alt red');
        $action_del->setField('vendedor_mod_comissao_id');
        $this->datagrid->addAction($action_del);

        $this->datagrid->createModel();

        // Navegação de páginas
        $this->pageNavigation = new TPageNavigation;
        $this->pageNavigation->enableCounters();
        $this->pageNavigation->setAction(new TAction(array($this, 'onReload')));
        $this->pageNavigation->setWidth($this->datagrid->getWidth());

        // Panel principal
        $panel = new TPanelGroup();
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addFooter($this->pageNavigation);

        // Botões do header
        $panel->addHeaderActionLink('', new TAction(['VendedorModComissaoForm', 'onEdit'], ['register_state' => 'false']), 'fa:plus');
        $this->filter_label = $panel->addHeaderActionLink(_t('Filters'), new TAction([$this, 'onShowCurtainFilters']), 'fa:filter');

        // Dropdown de limite de registros
        $dropdown = new TDropDown(TSession::getValue(__CLASS__ . '_limit') ?? '10', '');
        $dropdown->style = 'height:37px';
        $dropdown->setPullSide('right');
        $dropdown->setButtonClass('btn btn-default waves-effect dropdown-toggle');
        foreach ([10, 20, 50, 100, 1000] as $limite)
        {
            $dropdown->addAction($limite, new TAction([$this, 'onChangeLimit'], ['register_state' => 'false', 'static'=>'1', 'limit' => (string) $limite]));
        }
        $panel->addHeaderWidget($dropdown);

        // Atualização do label de filtros
        if (TSession::getValue(get_class($this).'_filter_counter') > 0)
        {
            $this->filter_label->class = 'btn btn-primary';
            $this->filter_label->setLabel(_t('Filters') . ' ('. TSession::getValue(get_class($this).'_filter_counter').')');
        }

        // Container principal
        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $container->add($panel);

        parent::add($container);
    }

    public function onAfterSearch($datagrid, $options)
    {
        if (TSession::getValue(get_class($this).'_filter_counter') > 0)
        {
            $this->filter_label->class = 'btn btn-primary';
            $this->filter_label->setLabel(_t('Filters') . ' ('. TSession::getValue(get_class($this).'_filter_counter').')');
        }
        else
        {
            $this->filter_label->class = 'btn btn-default';
            $this->filter_label->setLabel(_t('Filters'));
        }
    }

    public static function onChangeLimit($param)
    {
        TSession::setValue(__CLASS__ . '_limit', $param['limit']);
        AdiantiCoreApplication::loadPage(__CLASS__, 'onReload');
    }

    public static function onShowCurtainFilters()
    {
        try
        {
            $page = TPage::create();
            $page->setTargetContainer('adianti_right_panel');
            $page->setProperty('override', 'true');
            $page->setPageName(__CLASS__);

            $btn_close = new TButton('closeCurtain');
            $btn_close->onClick = "Template.closeRightPanel();";
            $btn_close->setLabel("Fechar");
            $btn_close->setImage('fas:times');

            $embed = new self;
            $embed->form->addHeaderWidget($btn_close);

            $page->add($embed->form);
            $page->show();
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
        }
    }

    public function onDelete($param)
    {
        $action = new TAction(array($this, 'Delete'));
        $action->setParameters($param);

        new TQuestion('Deseja realmente excluir este registro?', $action);
    }

    public function Delete($param)
    {
        try
        {
            $key = $param['key'];
            TTransaction::open('permission');
            $object = new VendedorModComissao($key, FALSE);
            $object->delete();
            TTransaction::close();

            $this->onReload($param);
            new TMessage('info', 'Registro excluído com sucesso');
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }
}
