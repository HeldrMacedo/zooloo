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
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

class GeralFinanceiroList extends TPage
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $panel;
    protected $loaded;
    protected $totais = [];

    /** Itens do combo "Tipo" (`int_jogo.filtro_banca`); 0 = todos. */
    public const TIPOS = [
        0 => 'TODOS',
        1 => 'JOGOS',
        2 => 'QUININHA',
        3 => 'SENINHA',
        4 => 'LOTINHA',
        5 => 'MOD. INSTANTÂNEA',
    ];

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_geral_financeiro');
        $this->form->setFormTitle('Movimento Geral Financeiro');

        $data_ini = new TDate('data_ini');
        $data_fim = new TDate('data_fim');
        $tipo     = new TCombo('tipo');
        $area_id  = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao', EscopoAcesso::criteriaArea());

        $data_ini->setMask('dd/mm/yyyy');
        $data_ini->setDatabaseMask('yyyy-mm-dd');
        $data_ini->setValue(date('Y-m-d'));

        $data_fim->setMask('dd/mm/yyyy');
        $data_fim->setDatabaseMask('yyyy-mm-dd');
        $data_fim->setValue(date('Y-m-d'));

        $tipo->addItems(self::TIPOS);
        $tipo->setValue(0);
        $tipo->setDefaultOption(false);
        $tipo->setSize('100%');

        $area_id->setSize('100%');
        $area_id->setDefaultOption(true);

        $this->form->addFields(
            [new TLabel('Data Inicial:')], [$data_ini],
            [new TLabel('Data Final:')], [$data_fim]
        );
        $this->form->addFields(
            [new TLabel('Tipo:')], [$tipo],
            [new TLabel('Área:')], [$area_id]
        );

        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');
        $this->form->addAction('Limpar', new TAction([$this, 'onClear']), 'fa:eraser red');

        if ($filter_data = TSession::getValue(__CLASS__.'_filter_data')) {
            $this->form->setData($filter_data);
        }

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';

        // Colunas e rótulos do legado (geral-financeiro.component.html).
        $col_vendedor = new TDataGridColumn('vendedor', 'Vendedor', 'left', '20%');
        $colunas = [
            new TDataGridColumn('apurado', 'Apurado', 'right', '10%'),
            new TDataGridColumn('comissao', 'Comissão', 'right', '10%'),
            new TDataGridColumn('liquido', 'Líquido', 'right', '10%'),
            new TDataGridColumn('pagos', 'Prêmio Pago', 'right', '10%'),
            new TDataGridColumn('terceiros', 'P. Pago de Outros', 'right', '10%'),
            new TDataGridColumn('total_pagos', 'Total de P. Pagos', 'right', '10%'),
            new TDataGridColumn('diferenca', 'Total', 'right', '10%'),
        ];

        $fmt_brl = fn($v) => 'R$ ' . number_format((float)$v, 2, ',', '.');
        $this->datagrid->addColumn($col_vendedor);
        foreach ($colunas as $c) {
            $c->setTransformer($fmt_brl);
            $c->setTotalFunction(fn() => $this->totais[$c->getName()] ?? '0');
            $this->datagrid->addColumn($c);
        }
        $this->datagrid->createModel();

        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        $panel = new TPanelGroup();
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addFooter($this->pageNavigation);
        $this->panel = $panel;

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

        $data = (object) [
            'data_ini' => date('Y-m-d'),
            'data_fim' => date('Y-m-d'),
            'tipo'     => 0,
            'area_id'  => ''
        ];
        $this->form->setData($data);
    }

    public function onReload($param = [])
    {
        $filter = TSession::getValue(__CLASS__.'_filter');
        if (empty($filter)) {
            $filter = [
                'data_ini' => date('Y-m-d'),
                'data_fim' => date('Y-m-d'),
                'tipo'     => 0
            ];
        }

        try {
            $pag = RelatorioPaginacaoHelper::resolveParams($param);

            TTransaction::open('permission');
            $conn = TTransaction::get();

            $data_ini_val = !empty($filter['data_ini']) ? $filter['data_ini'] : date('Y-m-d');
            $data_fim_val = !empty($filter['data_fim']) ? $filter['data_fim'] : date('Y-m-d');

            $params = [
                ':data_inicio' => $data_ini_val . ' 00:00:00',
                ':data_fim'    => date('Y-m-d 00:00:00', strtotime($data_fim_val . ' +1 day')),
            ];

            // Tipo, área e escopo valem para as duas partes; cada parte tem os próprios parâmetros
            // (sufixo; o escopo já gera nomes novos a cada chamada).
            // `$apenasAtivos`: vendas ignoram bilhete cancelado; pagamento conta sempre (o dinheiro saiu).
            $filtros = function (array &$params, string $s, bool $apenasAtivos = true) use ($filter): array {
                $where = $apenasAtivos ? ["jb.cancelado = 'N'"] : ['TRUE'];
                if (!empty($filter['tipo']) && (int) $filter['tipo'] > 0) {
                    $where[] = "ij.filtro_banca = :filtro{$s}";
                    $params[":filtro{$s}"] = (int) $filter['tipo'];
                }
                if ($escopo = EscopoAcesso::condicaoArea('jb.area_id', $params)) {
                    $where[] = $escopo;
                }
                if (!empty($filter['area_id'])) {
                    $where[] = "jb.area_id = :area_id{$s}";
                    $params[":area_id{$s}"] = (int) $filter['area_id'];
                }
                return $where;
            };
            $where = implode(' AND ', $filtros($params, ''));

            // Legado (GeralFinanceiroService.java:38-82): vendas pela data da venda; prêmios pela
            // data do pagamento, na linha de quem pagou ('BANCA' se não foi um vendedor). "Pagos" é o
            // que o próprio vendedor pagou; "terceiros", o que pagou de bilhete de outro.
            // Desvio do legado (CR-12): pagamento sem data (histórico) conta no dia da venda, como no
            // CaixaResumo e na Coleta, em vez de sumir; e conta mesmo com o bilhete cancelado depois.
            // Agrupa por id (o legado compara nome): nome repetido não junta vendedores.
            $sql = "
                SELECT vendedor,
                       SUM(apurado) AS apurado,
                       SUM(comissao) AS comissao,
                       SUM(liquido) AS liquido,
                       SUM(pagos) AS pagos,
                       SUM(terceiros) AS terceiros,
                       SUM(pagos) + SUM(terceiros) AS total_pagos,
                       SUM(liquido) - SUM(pagos) - SUM(terceiros) AS diferenca
                FROM (
                    SELECT cv.vendedor_id, cv.nome AS vendedor,
                           js.total_sorteio AS apurado,
                           js.comissao_sorteio AS comissao,
                           js.total_sorteio - js.comissao_sorteio AS liquido,
                           0 AS pagos, 0 AS terceiros
                    FROM mov_jb jb
                    JOIN mov_jb_sorteio js ON js.jb_id = jb.jb_id
                    JOIN cad_vendedor cv ON cv.vendedor_id = jb.vendedor_id
                    JOIN cad_modalidade cm ON cm.modalidade_id = js.modalidade_id
                    JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id
                    WHERE jb.data_hora >= :data_inicio AND jb.data_hora < :data_fim AND {$where}
                    UNION ALL
                    SELECT pag.vendedor_id, COALESCE(pag.nome, 'BANCA'),
                           0, 0, 0,
                           CASE WHEN pag.vendedor_id = jb.vendedor_id THEN js.sorteado_valor_pago ELSE 0 END,
                           CASE WHEN pag.vendedor_id IS DISTINCT FROM jb.vendedor_id THEN js.sorteado_valor_pago ELSE 0 END
                    FROM mov_jb_sorteio js
                    JOIN mov_jb jb ON jb.jb_id = js.jb_id
                    JOIN cad_modalidade cm ON cm.modalidade_id = js.modalidade_id
                    JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id
                    -- usuario_id não é único em cad_vendedor: um pagador só por pagamento (o dono do bilhete, se
                    -- o usuário for dele; senão o menor id), para o valor nunca contar em duas linhas.
                    LEFT JOIN LATERAL (
                        SELECT p.vendedor_id, p.nome FROM cad_vendedor p WHERE p.usuario_id = js.pago_usuario_id
                        ORDER BY (p.vendedor_id = jb.vendedor_id) DESC, p.vendedor_id LIMIT 1
                    ) pag ON TRUE
                    WHERE js.sorteado_pago = 'S'
                      AND COALESCE(js.pago_em, jb.data_hora) >= :data_inicio2 AND COALESCE(js.pago_em, jb.data_hora) < :data_fim2
                      AND " . implode(' AND ', $filtros($params, '2', false)) . "
                ) x
                GROUP BY vendedor_id, vendedor
                ORDER BY vendedor, vendedor_id
            ";
            $params[':data_inicio2'] = $params[':data_inicio'];
            $params[':data_fim2']    = $params[':data_fim'];

            $result = RelatorioPaginacaoHelper::fetchPaginated($conn, $sql, $params, $pag['limit'], $pag['offset']);
            $this->totais = RelatorioPaginacaoHelper::fetchTotais($conn, $sql, $params, [
                'apurado'     => 'apurado',
                'comissao'    => 'comissao',
                'liquido'     => 'liquido',
                'pagos'       => 'pagos',
                'terceiros'   => 'terceiros',
                'total_pagos' => 'total_pagos',
                'diferenca'   => 'diferenca',
            ]);
            $rows   = $result['rows'];
            TTransaction::close();

            $this->datagrid->clear();
            foreach ($rows as $row) {
                $this->datagrid->addItem($row);
            }

            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $result['total'], $pag['param'], $pag['limit']);

            $this->loaded = true;

        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function show()
    {
        if (!$this->loaded && (!isset($_GET['method']) || !in_array($_GET['method'], ['onReload', 'onSearch', 'onClear']))) {
            $this->onReload();
        }
        parent::show();
    }
}
