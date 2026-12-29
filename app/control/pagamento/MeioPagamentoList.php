<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Core\AdiantiCoreApplication;
use Adianti\Database\TTransaction;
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
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Configurações › Meios de pagamento: bloqueios por banca, área ou vendedor (`MeioPagamento`). */
class MeioPagamentoList extends TPage
{
    protected $form;
    protected $datagrid;

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_meio_pagamento');
        $this->form->setFormTitle('Bloquear meio de pagamento');

        $meio        = new TCombo('meio');
        $area_id     = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao');
        $vendedor_id = new TDBCombo('vendedor_id', 'permission', 'Vendedor', 'vendedor_id', 'nome', 'nome');
        $meio->addItems(MeioPagamento::NOMES);
        $vendedor_id->enableSearch();
        foreach ([$meio, $area_id, $vendedor_id] as $campo) $campo->setSize('100%');

        $this->form->addFields([new TLabel('Meio:')], [$meio], [], []);
        $this->form->addFields([new TLabel('Área:')], [$area_id], [new TLabel('Vendedor:')], [$vendedor_id]);
        $this->form->addContent([new TLabel('Sem área e sem vendedor, o bloqueio vale para a banca inteira. Um bloqueio em qualquer nível esconde o meio no app.')]);
        $this->form->addAction('Bloquear', new TAction([$this, 'onSave']), 'fa:ban red');

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';
        $this->datagrid->addColumn(new TDataGridColumn('meio', 'Meio bloqueado', 'left', '30%'));
        $this->datagrid->addColumn(new TDataGridColumn('onde', 'Onde', 'left', '70%'));
        $liberar = new TDataGridAction([$this, 'onLiberar']);
        $liberar->setLabel('Liberar');
        $liberar->setImage('fa:unlock green');
        $liberar->setField('bloqueio_id');
        $this->datagrid->addAction($liberar);
        $this->datagrid->createModel();

        $panel = new TPanelGroup('Bloqueios');
        $panel->add($this->datagrid)->style = 'overflow-x:auto';

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        if (!InfinitePay::configurada()) {
            $container->add(new TLabel('<span class="text-danger">Pix indisponível: falta configurar o handle ou o endereço HTTPS da InfinitePay no servidor.</span>'));
        }
        $container->add($this->form);
        $container->add($panel);
        parent::add($container);
    }

    public function onSave($param)
    {
        try {
            $data = $this->form->getData();
            TTransaction::open('permission');
            MeioPagamento::bloquear(TTransaction::get(), $data->meio, (int) $data->area_id, (int) $data->vendedor_id);
            TTransaction::close();
            $this->form->clear();
            $this->carregar(); // a grade foi carregada antes deste método (TPage::show)
        } catch (Exception $e) {
            TTransaction::rollback();
            $this->form->setData($data);
            new TMessage('error', $e->getMessage());
        }
    }

    public static function onLiberar($param)
    {
        new TQuestion('Liberar este meio de pagamento?', new TAction([__CLASS__, 'onConfirmLiberar'], ['bloqueio_id' => (int) ($param['bloqueio_id'] ?? 0)]));
    }

    public static function onConfirmLiberar($param)
    {
        try {
            TTransaction::open('permission');
            MeioPagamento::liberar(TTransaction::get(), (int) ($param['bloqueio_id'] ?? 0));
            TTransaction::close();
            AdiantiCoreApplication::loadPage(__CLASS__);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    private function carregar(): void
    {
        try {
            TTransaction::open('permission');
            $linhas = TTransaction::get()->query(
                "SELECT b.bloqueio_id, b.meio, a.descricao AS area, v.nome AS vendedor
                   FROM cfg_meio_pagamento_bloqueio b
                   LEFT JOIN cad_area a ON a.area_id = b.area_id
                   LEFT JOIN cad_vendedor v ON v.vendedor_id = b.vendedor_id
                  ORDER BY b.meio, a.descricao NULLS FIRST, v.nome NULLS FIRST"
            )->fetchAll(PDO::FETCH_ASSOC);
            TTransaction::close();
            $this->datagrid->clear();
            foreach ($linhas as $l) {
                $this->datagrid->addItem((object) [
                    'bloqueio_id' => $l['bloqueio_id'],
                    'meio'        => MeioPagamento::NOMES[$l['meio']],
                    'onde'        => htmlspecialchars(match (true) {
                        $l['area'] !== null     => "Área: {$l['area']}",
                        $l['vendedor'] !== null => "Vendedor: {$l['vendedor']}",
                        default                 => 'Banca inteira',
                    }),
                ]);
            }
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function show()
    {
        $this->carregar();
        parent::show();
    }
}
