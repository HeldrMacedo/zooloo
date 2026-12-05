<?php

use Adianti\Base\TStandardList;
use Adianti\Control\TAction;
use Adianti\Database\TTransaction;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Wrapper\BootstrapDatagridWrapper;

/**
 * JB > Instantânea: modalidades dos jogos instantâneos (MINST, CINST, DINST, GINST). Vendidas na
 * extração instantânea, com o sorteio feito na hora da venda.
 */
class InstantaneaModalidadeList extends TStandardList
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';

        $dinheiro = fn ($value) => $value === null || $value === '' ? '' : number_format((float) $value, 2, ',', '.');

        $colunas = [
            ['jogo_id',                             'Jogo',                 'left',   fn ($value, $object) => $object->jogo->abreviacao ?? $value],
            ['apresentacao',                        'Apresentação',         'left',   null],
            ['multiplicador',                       'Multiplicador',        'right',  $dinheiro],
            ['qtd_premios',                         'Qtd prêmios',          'center', null],
            ['qtd_max_palpites',                    'Máx. palpites',        'center', fn ($value) => $value ?: 'Sem limite'],
            ['limite_palpite',                      'Limite palpite',       'right',  $dinheiro],
            ['limite_descarga',                     'Limite descarga',      'right',  $dinheiro],
            ['limite_min_sorteio_diario',           'Máx. prêmios diários', 'right',  $dinheiro],
            ['limite_min_sorteio_colocacao_diario', 'Máx. por poule',       'right',  $dinheiro],
            ['ativo',                               'Ativo',                'center', fn ($value) => $value == 'S'
                ? "<span class='label label-success'>Sim</span>"
                : "<span class='label label-danger'>Não</span>"],
        ];
        foreach ($colunas as [$nome, $titulo, $alinhamento, $transformer]) {
            $coluna = new TDataGridColumn($nome, $titulo, $alinhamento);
            if ($transformer) {
                $coluna->setTransformer($transformer);
            }
            $this->datagrid->addColumn($coluna);
        }

        $action_edit = new TDataGridAction(['InstantaneaModalidadeForm', 'onEdit'], ['key' => '{modalidade_id}', 'register_state' => 'false']);
        $action_edit->setButtonClass('btn btn-default');
        $action_edit->setLabel('Editar');
        $action_edit->setImage('far:edit blue');
        $this->datagrid->addAction($action_edit);

        $this->datagrid->createModel();

        $panel = new TPanelGroup('Modalidades instantâneas');
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addHeaderActionLink('Nova', new TAction(['InstantaneaModalidadeForm', 'onEdit'], ['register_state' => 'false']), 'fa:plus green');

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $container->add($panel);

        parent::add($container);
    }

    /** @return Modalidade[] modalidades listadas (usado pelos testes) */
    public function onReload($param = null)
    {
        try {
            TTransaction::open('permission');

            $filtro = IntJogo::FILTRO_BANCA_INSTANTANEO;
            $modalidades = Modalidade::where('jogo_id', 'in', "(SELECT jogo_id FROM int_jogo WHERE filtro_banca = :[{$filtro}]:)")
                ->orderBy('jogo_id')
                ->load();

            $this->datagrid->clear();
            foreach ($modalidades as $modalidade) {
                $this->datagrid->addItem($modalidade);
            }

            TTransaction::close();
            $this->loaded = true;
            return $modalidades;
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
            return [];
        }
    }

    public function show()
    {
        if (!$this->loaded AND (!isset($_GET['method']) OR !(in_array($_GET['method'], ['onReload'])))) {
            $this->onReload();
        }
        parent::show();
    }
}
