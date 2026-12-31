<?php

use Adianti\Control\TPage;
use Adianti\Control\TAction;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Relatórios › Coleta: saldo dos pontos e lançamentos do dia, só leitura. Os valores são os de
 * `Coleta` (os mesmos que o app recebe do ColetaRestService); aqui só há filtro, escopo e exibição.
 */
class ColetaList extends TPage
{
    protected $form;
    protected $datagrid;
    protected $gridLancamentos;
    protected $pageNavigation;
    protected $desde;
    protected $loaded;
    protected $totais = [];
    protected $totaisLancamentos = [];

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_coleta');
        $this->form->setFormTitle('Coleta');

        $criteriaColetor = new TCriteria;
        if (EscopoAcesso::restrito()) {
            $criteriaColetor->add(new TFilter('coletor_id', '=', EscopoAcesso::coletorId() ?? 0));
        }

        $data        = new TDate('data');
        $coletor_id  = new TDBCombo('coletor_id', 'permission', 'Gerente', 'coletor_id', 'nome', 'nome', $criteriaColetor);
        $vendedor_id = new TDBCombo('vendedor_id', 'permission', 'Vendedor', 'vendedor_id', 'nome', 'nome', EscopoAcesso::criteriaVendedor());

        $data->setMask('dd/mm/yyyy');
        $data->setDatabaseMask('yyyy-mm-dd');
        $data->setValue(date('Y-m-d'));
        $coletor_id->setSize('100%');
        $vendedor_id->setSize('100%');
        $vendedor_id->enableSearch();

        $this->form->addFields([new TLabel('Data:')], [$data], [new TLabel('Gerente:')], [$coletor_id]);
        $this->form->addFields([new TLabel('Ponto:')], [$vendedor_id]);
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');
        $this->form->addAction('Limpar', new TAction([$this, 'onClear']), 'fa:eraser red');

        if ($filter_data = TSession::getValue(__CLASS__.'_filter_data')) {
            $this->form->setData($filter_data);
        }

        $brl = fn($v) => Dinheiro::de($v)->formatar();

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';
        $this->datagrid->addColumn(new TDataGridColumn('ponto', 'Ponto', 'left', '28%'));
        $this->datagrid->addColumn(new TDataGridColumn('gerente', 'Gerente', 'left', '24%'));
        foreach (['saldo_dia' => 'A Recolher do Dia', 'acertado_dia' => 'Acertado no Dia', 'saldo_atual' => 'Saldo'] as $campo => $rotulo) {
            $coluna = new TDataGridColumn($campo, $rotulo, 'right', '16%');
            $coluna->setTransformer($brl);
            $coluna->setTotalFunction(fn() => $this->totais[$campo] ?? 0);
            $this->datagrid->addColumn($coluna);
        }
        $this->datagrid->createModel();
        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        // shortcut: lançamentos de um dia sem paginação; paginar se passarem de algumas centenas por dia.
        $this->gridLancamentos = new BootstrapDatagridWrapper(new TDataGrid);
        $this->gridLancamentos->style = 'width: 100%';
        $this->gridLancamentos->addColumn(new TDataGridColumn('hora', 'Hora', 'center', '10%'));
        $this->gridLancamentos->addColumn(new TDataGridColumn('vendedor_nome', 'Ponto', 'left', '22%'));
        $this->gridLancamentos->addColumn(new TDataGridColumn('coletor_nome', 'Lançado por', 'left', '20%'));
        $this->gridLancamentos->addColumn(new TDataGridColumn('observacao', 'Observação', 'left', '24%'));
        foreach (['coleta' => 'Coleta', 'pagamento' => 'Pagamento'] as $campo => $rotulo) {
            $coluna = new TDataGridColumn($campo, $rotulo, 'right', '12%');
            $coluna->setTransformer(fn($v) => $v === null ? '' : $brl($v));
            $coluna->setTotalFunction(fn() => $this->totaisLancamentos[$campo] ?? 0);
            $this->gridLancamentos->addColumn($coluna);
        }
        $this->gridLancamentos->createModel();

        $this->desde = new TLabel('');

        $panel = new TPanelGroup('Saldo dos pontos');
        $panel->add($this->desde);
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addFooter($this->pageNavigation);
        $panelLancamentos = new TPanelGroup('Lançamentos do dia');
        $panelLancamentos->add($this->gridLancamentos)->style = 'overflow-x:auto';

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $container->add($this->form);
        $container->add($panel);
        $container->add($panelLancamentos);
        parent::add($container);
    }

    public function onSearch($param)
    {
        $data = $this->form->getData();
        // TDate troca data impossível por outra (31/02 vira 03/03): confere com o que foi digitado.
        if (TDate::convertToMask($data->data, 'yyyy-mm-dd', 'dd/mm/yyyy') !== ($_POST['data'] ?? '')) {
            $this->form->setData($data);
            new TMessage('error', 'Data inválida.');
            return;
        }
        TSession::setValue(__CLASS__.'_filter_data', $data);
        TSession::setValue(__CLASS__.'_filter', (array) $data);
        $this->form->setData($data);
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onClear($param)
    {
        TSession::setValue(__CLASS__.'_filter_data', null);
        TSession::setValue(__CLASS__.'_filter', null);
        $this->form->clear();
        $this->form->setData((object) ['data' => date('Y-m-d')]);
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        $filter = (array) TSession::getValue(__CLASS__.'_filter');

        try {
            [$data] = CaixaResumo::periodo(empty($filter['data']) ? [] : ['data' => $filter['data']]);
            $pag = RelatorioPaginacaoHelper::resolveParams($param);

            TTransaction::open('permission');
            $conn = TTransaction::get();
            $gerentes = [];
            $pontos = $this->pontos($conn, $filter, $gerentes);
            $inicio = Coleta::dataInicio($conn);
            $saldos = Coleta::saldos($conn, $pontos, $data, $inicio);
            // Sem coletor: esta tela não exclui, então `permite_exclusao` não é usado.
            $lancamentos = Coleta::lancamentos($conn, ['coletor_id' => 0], $pontos, $data, date('Y-m-d'));
            TTransaction::close();

            $this->totais = Coleta::totaisSaldos($saldos);
            $this->totaisLancamentos = Coleta::totaisLancamentos($lancamentos);
            $this->desde->setValue('Saldo ' . ($inicio === null ? 'de todo o histórico' : 'desde ' . date('d/m/Y', strtotime($inicio)))
                . ', ou desde o início próprio do ponto. A coletar: ' . Dinheiro::de($this->totais['a_coletar'])->formatar()
                . '. A pagar: ' . Dinheiro::de($this->totais['a_pagar'])->formatar() . '.');

            $this->datagrid->clear();
            foreach (array_slice($saldos, $pag['offset'], $pag['limit'], true) as $id => $s) {
                $this->datagrid->addItem((object) ([
                    'ponto'   => htmlspecialchars($s['nome']) . ($s['ativo'] ? '' : ' (inativo)'),
                    'gerente' => htmlspecialchars($gerentes[$id] ?? 'Sem gerente'),
                ] + $s));
            }
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, count($saldos), $pag['param'], $pag['limit']);

            $this->gridLancamentos->clear();
            foreach ($lancamentos as $l) {
                $this->gridLancamentos->addItem((object) [
                    'hora'          => substr($l['data_hora'], 11, 5),
                    'vendedor_nome' => htmlspecialchars($l['vendedor_nome']),
                    'coletor_nome'  => htmlspecialchars($l['coletor_nome']),
                    'observacao'    => htmlspecialchars((string) $l['observacao']),
                    'coleta'        => $l['tipo'] === 'coleta' ? $l['valor'] : null,
                    'pagamento'     => $l['tipo'] === 'pagamento' ? $l['valor'] : null,
                ]);
            }
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    /**
     * Vendedores do filtro dentro do escopo do usuário. O gerente é o atual da área, como na
     * carteira do app; os nomes saem em `$gerentes` (vendedor_id => nome, sem os de área sem gerente).
     *
     * @return array<int,string> vendedor_id => nome
     */
    private function pontos(PDO $conn, array $filter, array &$gerentes): array
    {
        $params = [];
        $where = [Coleta::SEM_SITE];
        if ($escopo = EscopoAcesso::condicaoArea('v.area_id', $params)) {
            $where[] = $escopo;
        }
        foreach (['coletor_id' => 'c.coletor_id', 'vendedor_id' => 'v.vendedor_id'] as $campo => $coluna) {
            if (!empty($filter[$campo])) {
                $where[] = "{$coluna} = :{$campo}";
                $params[":{$campo}"] = (int) $filter[$campo];
            }
        }
        $stmt = $conn->prepare(
            'SELECT v.vendedor_id, v.nome, c.nome AS gerente
             FROM cad_vendedor v
             LEFT JOIN cfg_coletor_area ca ON ca.area_id = v.area_id AND ca.ativo
             LEFT JOIN cad_coletor c ON c.coletor_id = ca.coletor_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY v.nome, v.vendedor_id'
        );
        RelatorioPaginacaoHelper::bindParams($stmt, $params);
        $stmt->execute();

        $pontos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pontos[(int) $r['vendedor_id']] = (string) $r['nome'];
            if ($r['gerente'] !== null) {
                $gerentes[(int) $r['vendedor_id']] = (string) $r['gerente'];
            }
        }
        return $pontos;
    }

    public function show()
    {
        if (!$this->loaded && (!isset($_GET['method']) || !in_array($_GET['method'], ['onReload', 'onSearch', 'onClear']))) {
            $this->onReload();
        }
        parent::show();
    }
}
