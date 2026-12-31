<?php

use Adianti\Control\TPage;
use Adianti\Control\TAction;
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
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

class GeralCaixaJbList extends TPage
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $totais = [];

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_geral_caixa_jb');
        $this->form->setFormTitle('Movimento Geral Financeiro');

        $data_ini = new TDate('data_ini');
        $data_fim = new TDate('data_fim');
        $tipo     = new TCombo('tipo');
        $buscar_por = new TCombo('buscar_por');
        $area_id  = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao', EscopoAcesso::criteriaArea());

        $data_ini->setMask('dd/mm/yyyy'); $data_ini->setDatabaseMask('yyyy-mm-dd');
        $data_fim->setMask('dd/mm/yyyy'); $data_fim->setDatabaseMask('yyyy-mm-dd');
        $data_ini->setValue(date('d/m/Y'));
        $data_fim->setValue(date('d/m/Y'));
        $area_id->setSize('100%'); $area_id->setDefaultOption(true);
        $tipo->addItems(GeralFinanceiroList::TIPOS);
        $tipo->setDefaultOption(false);
        $tipo->setSize('100%');
        $tipo->setValue(0);
        $buscar_por->addItems(['pagamento' => 'Data do pagamento', 'venda' => 'Data da venda']);
        $buscar_por->setDefaultOption(false);
        $buscar_por->setSize('100%');
        $buscar_por->setValue('pagamento');

        $this->form->addFields([new TLabel('Data Ini:')], [$data_ini], [new TLabel('Data Fim:')], [$data_fim]);
        $this->form->addFields([new TLabel('Tipo:')], [$tipo], [new TLabel('Área:')], [$area_id]);
        $this->form->addFields([new TLabel('Prêmio pago por:')], [$buscar_por], [], []);

        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');
        $this->form->addAction('Limpar', new TAction([$this, 'onClear']), 'fa:eraser red');

        $this->form->setData(TSession::getValue(__CLASS__.'_filter_data'));

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';

        $col_area     = new TDataGridColumn('area', 'Área', 'left', '12%');
        $col_vendedor = new TDataGridColumn('vendedor', 'Vendedor', 'left', '15%');
        $col_apurado  = new TDataGridColumn('apurado', 'Apurado', 'right', '10%');
        $col_dinheiro = new TDataGridColumn('dinheiro', 'Dinheiro', 'right', '10%');
        $col_pix      = new TDataGridColumn('pix', 'Pix e saldo', 'right', '10%');
        $col_comissao = new TDataGridColumn('comissao', 'Comissão', 'right', '10%');
        $col_total    = new TDataGridColumn('total', 'Total', 'right', '10%');
        $col_premio   = new TDataGridColumn('premio', 'Valor Prêmio', 'right', '11%');
        $col_tgeral   = new TDataGridColumn('total_geral', 'Total Geral', 'right', '11%');
        $col_ppago    = new TDataGridColumn('premio_pago', 'Prêmio Pago', 'right', '10%');
        $col_diff     = new TDataGridColumn('diferenca', 'Diferença', 'right', '10%');

        $fmt_brl = fn($v) => Dinheiro::de($v)->formatar();
        foreach ([$col_apurado,$col_dinheiro,$col_pix,$col_comissao,$col_total,$col_premio,$col_tgeral,$col_ppago,$col_diff] as $c) {
            $c->setTransformer($fmt_brl);
            $c->setTotalFunction(fn() => $this->totais[$c->getName()] ?? '0');
        }

        foreach ([$col_area,$col_vendedor,$col_apurado,$col_dinheiro,$col_pix,$col_comissao,$col_total,$col_premio,$col_tgeral,$col_ppago,$col_diff] as $c) {
            $this->datagrid->addColumn($c);
        }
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

    public function onSearch($param)
    {
        $data = $this->form->getData();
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
        $this->datagrid->clear();
        RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, 0);
    }

    public function onReload($param = [])
    {
        $filter = TSession::getValue(__CLASS__.'_filter');
        if (empty($filter)) return;

        try {
            $pag = RelatorioPaginacaoHelper::resolveParams($param);

            TTransaction::open('permission');
            $conn = TTransaction::get();

            $params = [];
            // Período, tipo, área e escopo valem para as duas partes; cada uma com os próprios parâmetros.
            $filtros = function (string $data, string $s) use ($filter, &$params): string {
                $where = [];
                if (!empty($filter['data_ini'])) {
                    $where[] = "{$data} >= CAST(:data_ini{$s} AS date)";
                    $params[":data_ini{$s}"] = $filter['data_ini'];
                }
                if (!empty($filter['data_fim'])) {
                    $where[] = "{$data} < CAST(:data_fim{$s} AS date) + 1";
                    $params[":data_fim{$s}"] = $filter['data_fim'];
                }
                // Escopo do gerente: só as áreas dele, qualquer que seja o filtro enviado.
                if ($escopo = EscopoAcesso::condicaoArea('jb.area_id', $params)) {
                    $where[] = $escopo;
                }
                if (!empty($filter['tipo'])) {
                    $where[] = "ij.filtro_banca = :filtro{$s}";
                    $params[":filtro{$s}"] = (int) $filter['tipo'];
                }
                if (!empty($filter['area_id'])) {
                    $where[] = "jb.area_id = :area_id{$s}";
                    $params[":area_id{$s}"] = (int) $filter['area_id'];
                }
                return $where ? ' AND ' . implode(' AND ', $where) : '';
            };
            // "Data da venda" segue os prêmios dos bilhetes vendidos no período, pagos em qualquer dia.
            $dataPremio = ($filter['buscar_por'] ?? '') === 'venda' ? 'jb.data_hora' : 'COALESCE(js.pago_em, jb.data_hora)';
            $deVendas = 'FROM mov_jb_sorteio js
                    JOIN mov_jb jb ON jb.jb_id = js.jb_id
                    JOIN cad_modalidade cm ON cm.modalidade_id = js.modalidade_id
                    JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id';

            // Vendas ignoram bilhete cancelado; prêmio pago conta sempre (o dinheiro saiu), na linha de quem
            // pagou ('BANCA' se não foi um vendedor). Mesma política do GeralFinanceiroList, CaixaResumo e
            // Coleta: docs/product-specs/dominio.md, "Caixa e prêmio pago".
            $sql = "
                SELECT
                    a.descricao AS area,
                    COALESCE(v.nome, 'BANCA') AS vendedor,
                    SUM(x.apurado) AS apurado,
                    SUM(x.apurado - x.pix) AS dinheiro,
                    SUM(x.pix) AS pix,
                    SUM(x.comissao) AS comissao,
                    SUM(x.apurado - x.comissao) AS total,
                    SUM(x.premio) AS premio,
                    SUM(x.apurado - x.comissao) - SUM(x.premio) AS total_geral,
                    SUM(x.premio_pago) AS premio_pago,
                    SUM(x.premio) - SUM(x.premio_pago) AS diferenca
                FROM (
                    SELECT jb.area_id, jb.vendedor_id, js.total_sorteio AS apurado,
                           CASE WHEN jb.meio_pagamento = 'DINHEIRO' THEN 0 ELSE js.total_sorteio END AS pix, js.comissao_sorteio AS comissao,
                           js.sorteado_valor AS premio, 0 AS premio_pago
                    {$deVendas}
                    WHERE jb.cancelado = 'N'" . $filtros('jb.data_hora', '') . "
                    UNION ALL
                    SELECT jb.area_id, pag.vendedor_id, 0, 0, 0, 0, js.sorteado_valor_pago
                    {$deVendas}
                    " . PagamentoPremio::SQL_PAGADOR . "
                    WHERE js.sorteado_pago = 'S'" . $filtros($dataPremio, '2') . "
                ) x
                JOIN cad_area a ON a.area_id = x.area_id
                LEFT JOIN cad_vendedor v ON v.vendedor_id = x.vendedor_id
                GROUP BY a.area_id, a.descricao, v.vendedor_id, v.nome
                ORDER BY a.descricao, a.area_id, v.nome, v.vendedor_id
            ";

            $result = RelatorioPaginacaoHelper::fetchPaginated($conn, $sql, $params, $pag['limit'], $pag['offset']);
            $this->totais = RelatorioPaginacaoHelper::fetchTotais($conn, $sql, $params, [
                'apurado'     => 'apurado',
                'dinheiro'    => 'dinheiro',
                'pix'         => 'pix',
                'comissao'    => 'comissao',
                'total'       => 'total',
                'premio'      => 'premio',
                'total_geral' => 'total_geral',
                'premio_pago' => 'premio_pago',
                'diferenca'   => 'diferenca',
            ]);
            $rows   = $result['rows'];
            TTransaction::close();

            $this->datagrid->clear();
            foreach ($rows as $row) {
                $this->datagrid->addItem($row);
            }

            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $result['total'], $pag['param'], $pag['limit']);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }
}
