<?php

use Adianti\Base\TStandardList;
use Adianti\Control\TAction;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Datagrid\TPageNavigation;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Wrapper\BootstrapDatagridWrapper;

/**
 * Administração › Parâmetros do Sistema (só Master): lista a linha única de cfg_parametros com
 * o resumo dos campos de sistema; editar abre ParametrosSistemaForm. Não cria nem exclui: quem
 * cria a linha é Configurações › Parâmetros (dados da banca).
 */
class ParametrosSistemaList extends TStandardList
{
    protected $datagrid;
    protected $pageNavigation;

    private const JOGOS = [
        'ativo_jb'          => 'JB',
        'ativo_modalidade'  => 'Modalidades',
        'ativo_bilhetinho'  => 'Bilhetinho',
        'ativo_instantaneo' => 'Instantâneo',
        'ativo_quininha'    => 'Quininha',
        'ativo_seninha'     => 'Seninha',
        'ativo_lotinha'     => 'Lotinha',
    ];

    public function __construct()
    {
        parent::__construct();

        parent::setDatabase('permission');
        parent::setActiveRecord('Parametros');
        parent::setDefaultOrder('parametros_id');
        parent::setLimit(10);

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';

        $column_id     = new TDataGridColumn('parametros_id', 'ID', 'center', 50);
        $column_banca  = new TDataGridColumn('nome_banca', 'Banca', 'left');
        $column_jogos  = new TDataGridColumn('parametros_id', 'Jogos ligados', 'left');
        $column_prazo  = new TDataGridColumn('dias_prazo_premio', 'Prazo do prêmio (dias)', 'center');
        $column_versao = new TDataGridColumn('app_versao_atual', 'App (mínima / atual)', 'center');

        $column_jogos->setTransformer(function ($value, $object) {
            $ligados = [];
            foreach (self::JOGOS as $campo => $nome) {
                if (($object->$campo ?? 'N') === 'S') {
                    $ligados[] = $nome;
                }
            }
            return $ligados ? implode(', ', $ligados) : 'Nenhum';
        });
        $column_versao->setTransformer(function ($value, $object) {
            return ($object->app_versao_minima ?: '—') . ' / ' . ($value ?: '—');
        });

        foreach ([$column_id, $column_banca, $column_jogos, $column_prazo, $column_versao] as $column) {
            $this->datagrid->addColumn($column);
        }

        $action_edit = new TDataGridAction(['ParametrosSistemaForm', 'onEdit'], ['register_state' => 'false']);
        $action_edit->setButtonClass('btn btn-default');
        $action_edit->setLabel(_t('Edit'));
        $action_edit->setImage('far:edit blue');
        $action_edit->setField('parametros_id');
        $this->datagrid->addAction($action_edit);

        $this->datagrid->createModel();

        $this->pageNavigation = new TPageNavigation;
        $this->pageNavigation->setAction(new TAction([$this, 'onReload']));

        $panel = new TPanelGroup('Parâmetros do Sistema');
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addFooter($this->pageNavigation);

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $container->add($panel);

        parent::add($container);
    }

    /** Só existe uma linha; excluir quebraria o sistema. */
    public function onDelete($param)
    {
        new TMessage('error', 'Não é possível excluir o registro de parâmetros do sistema.');
    }

    /** Exclusão herdada de TStandardList (chamável pela URL): bloqueada nesta tela. */
    public function Delete($param)
    {
        new TMessage('error', 'Não é possível excluir o registro de parâmetros do sistema.');
    }
}
