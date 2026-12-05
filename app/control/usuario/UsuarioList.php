<?php

use Adianti\Base\TStandardList;
use Adianti\Control\TAction;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;
use Adianti\Widget\Base\TElement;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Datagrid\TPageNavigation;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TButton;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TForm;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Wrapper\BootstrapDatagridWrapper;

/**
 * Configurações › Usuários (Master e Administrador). O Administrador não vê usuários Master.
 * Sem excluir (gerente/vendedor têm cadastro ligado ao usuário): desativar basta.
 */
class UsuarioList extends TStandardList
{
    protected $datagrid;
    protected $pageNavigation;
    protected $form;

    public function __construct()
    {
        parent::__construct();

        parent::setDatabase('permission');
        parent::setActiveRecord('SystemUser');
        parent::setDefaultOrder('name', 'asc');
        parent::addFilterField('name', 'like', 'name');
        parent::setCriteria(GestaoUsuarios::criteriaLista());
        parent::setLimit(20);

        $name = new TEntry('name');
        $name->placeholder = 'Nome';
        $name->setSize('100%');

        $this->form = new TForm('form_search_usuario');
        $this->form->style = 'float:left;display:flex';
        $btn = TButton::create('find', [$this, 'onSearch'], '', 'fa:search');
        $btn->style = 'height: 37px; margin-right:4px;';
        $this->form->add($name, true);
        $this->form->add($btn, true);
        $this->form->setData(TSession::getValue(__CLASS__ . '_filter_data'));

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';

        $column_id     = new TDataGridColumn('id', 'Id', 'center', 50);
        $column_name   = new TDataGridColumn('name', 'Nome', 'left');
        $column_login  = new TDataGridColumn('login', 'Login', 'left');
        $column_grupos = new TDataGridColumn('id', 'Perfis', 'left');
        $column_active = new TDataGridColumn('active', 'Ativo', 'center', 80);

        $column_grupos->setTransformer(function ($value) {
            $nomes = [];
            foreach (SystemUserGroup::where('system_user_id', '=', $value)->load() as $ug) {
                $grupo = SystemGroup::find($ug->system_group_id);
                if ($grupo) {
                    $nomes[] = $grupo->name;
                }
            }
            return implode(', ', $nomes);
        });
        $column_active->setTransformer(function ($value) {
            $span = new TElement('span');
            $span->class = 'label label-' . ($value === 'N' ? 'danger' : 'success');
            $span->add($value === 'N' ? 'Não' : 'Sim');
            return $span;
        });

        foreach ([$column_id, $column_name, $column_login, $column_grupos, $column_active] as $column) {
            $this->datagrid->addColumn($column);
        }

        $action_edit = new TDataGridAction(['UsuarioForm', 'onEdit'], ['register_state' => 'false']);
        $action_edit->setButtonClass('btn btn-default');
        $action_edit->setLabel(_t('Edit'));
        $action_edit->setImage('far:edit blue');
        $action_edit->setField('id');
        $this->datagrid->addAction($action_edit);

        $action_onoff = new TDataGridAction([$this, 'onTurnOnOff']);
        $action_onoff->setButtonClass('btn btn-default');
        $action_onoff->setLabel('Ativar/Desativar');
        $action_onoff->setImage('fa:power-off orange');
        $action_onoff->setField('id');
        $this->datagrid->addAction($action_onoff);

        $this->datagrid->createModel();

        $this->pageNavigation = new TPageNavigation;
        $this->pageNavigation->enableCounters();
        $this->pageNavigation->setAction(new TAction([$this, 'onReload']));

        $panel = new TPanelGroup('Usuários');
        $panel->addHeaderWidget($this->form);
        $panel->addHeaderActionLink('', new TAction(['UsuarioForm', 'onEdit'], ['register_state' => 'false']), 'fa:plus');
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addFooter($this->pageNavigation);

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $container->add($panel);
        parent::add($container);
    }

    public function onTurnOnOff($param)
    {
        try
        {
            TTransaction::open('permission');
            $id = (int) ($param['id'] ?? 0);
            GestaoUsuarios::exigirVisivel($id);
            if ($id === (int) TSession::getValue('userid')) {
                throw new BusinessException('Você não pode desativar o próprio usuário.');
            }
            $user = SystemUser::find($id);
            if ($user instanceof SystemUser) {
                $user->active = $user->active === 'Y' ? 'N' : 'Y';
                $user->store();
            }
            TTransaction::close();
            $this->onReload($param);
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    /** Sem exclusão nesta tela. */
    public function onDelete($param)
    {
        new TMessage('error', 'Para tirar o acesso, desative o usuário.');
    }

    /** Exclusão herdada de TStandardList (chamável pela URL): bloqueada nesta tela. */
    public function Delete($param)
    {
        new TMessage('error', 'Para tirar o acesso, desative o usuário.');
    }

    public function onDeleteCollection($param)
    {
        $this->Delete($param);
    }

    public function deleteCollection($param)
    {
        $this->Delete($param);
    }
}
