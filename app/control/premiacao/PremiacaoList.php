<?php

use Adianti\Control\TPage;
use Adianti\Control\TAction;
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
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

class PremiacaoList extends TPage
{
    // jogo_id de Quininha e Seninha para exibição especial de colocação (int_jogo)
    const JOGO_QUININHA = 25;
    const JOGO_SENINHA  = 27;

    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $panel;
    protected $loaded;
    protected $totais = [];

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_premiacao');
        $this->form->setFormTitle('Premiações');

        $data_ini    = new TDate('data_ini');
        $data_fim    = new TDate('data_fim');
        $area_id     = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao', EscopoAcesso::criteriaArea());
        $extracao_id = new TDBCombo('extracao_id', 'permission', 'Extracao', 'extracao_id', 'descricao');
        $vendedor_id = new TDBCombo('vendedor_id', 'permission', 'Vendedor', 'vendedor_id', 'nome', 'nome', EscopoAcesso::criteriaVendedor());
        $pago        = new TCombo('pago');
        $nsu         = new TEntry('nsu');

        $data_ini->setMask('dd/mm/yyyy'); $data_ini->setDatabaseMask('yyyy-mm-dd');
        $data_fim->setMask('dd/mm/yyyy'); $data_fim->setDatabaseMask('yyyy-mm-dd');
        $data_ini->setValue(date('Y-m-d'));
        $data_fim->setValue(date('Y-m-d'));

        $pago->addItems(['' => 'TODOS', 'N' => 'Não Pagos', 'S' => 'Pagos']);
        $pago->setDefaultOption(false);
        $pago->setSize('100%');
        $pago->setValue('N');

        foreach ([$area_id, $extracao_id, $vendedor_id] as $f) {
            $f->setSize('100%');
            $f->setDefaultOption(true);
        }
        $nsu->placeholder = 'Busca exclusiva por NSU';

        $this->form->addFields([new TLabel('Data Ini:')], [$data_ini], [new TLabel('Data Fim:')], [$data_fim]);
        $this->form->addFields([new TLabel('Área:')], [$area_id], [new TLabel('Extração:')], [$extracao_id]);
        $this->form->addFields([new TLabel('Vendedor:')], [$vendedor_id], [new TLabel('Pago:')], [$pago]);
        $this->form->addFields([new TLabel('NSU (exclusivo):')], [$nsu]);

        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');
        $this->form->addAction('Limpar', new TAction([$this, 'onClear']), 'fa:eraser red');

        if ($filter_data = TSession::getValue(__CLASS__.'_filter_data')) {
            $this->form->setData($filter_data);
        }

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';

        $col_extracao  = new TDataGridColumn('extracao', 'Extração', 'left', '12%');
        $col_data      = new TDataGridColumn('data_hora', 'Data/Hora', 'center', '13%');
        $col_vendedor  = new TDataGridColumn('vendedor', 'Vendedor', 'left', '14%');
        $col_nsu       = new TDataGridColumn('nsu', 'NSU', 'center', '7%');
        $col_palpites  = new TDataGridColumn('palpites', 'Palpite', 'left', '10%');
        $col_modalidade = new TDataGridColumn('apresentacao', 'Modalidade', 'left', '10%');
        $col_apostado  = new TDataGridColumn('total_sorteio', 'Apostado', 'right', '8%');
        $col_premio    = new TDataGridColumn('sorteado_valor', 'Prêmio', 'right', '8%');
        $col_colocacao = new TDataGridColumn('sorteado_colocacao', 'Colocação', 'center', '7%');
        $col_pago      = new TDataGridColumn('sorteado_pago', 'Pago', 'center', '7%');

        $fmt_brl = fn($v) => Dinheiro::de($v)->formatar();
        $col_apostado->setTransformer($fmt_brl);
        $col_premio->setTransformer($fmt_brl);
        $col_apostado->setTotalFunction(fn() => $this->totais['total_sorteio'] ?? '0');
        $col_premio->setTotalFunction(fn() => $this->totais['sorteado_valor'] ?? '0');
        $col_data->setTransformer(fn($v) => $v ? date('d/m/Y H:i', strtotime($v)) : '');
        $col_nsu->setTransformer(fn($v) => str_pad($v, 6, '0', STR_PAD_LEFT));
        $col_pago->setTransformer(function($v) {
            return $v === 'S'
                ? "<span class='badge bg-success'>Sim</span>"
                : "<span class='badge bg-warning text-dark'>Não</span>";
        });

        foreach ([$col_extracao,$col_data,$col_vendedor,$col_nsu,$col_palpites,$col_modalidade,$col_apostado,$col_premio,$col_colocacao,$col_pago] as $c) {
            $this->datagrid->addColumn($c);
        }

        $action_pagar = new TDataGridAction([$this, 'onPagar']);
        $action_pagar->setButtonClass('btn btn-success btn-sm');
        $action_pagar->setLabel('Pagar');
        $action_pagar->setImage('fa:dollar-sign');
        $action_pagar->setField('jb_sorteio_id');
        $this->datagrid->addAction($action_pagar);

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
            'pago'     => 'N'
        ];
        $this->form->setData($data);
    }

    public function onReload($param = [])
    {
        $filter = TSession::getValue(__CLASS__.'_filter');
        if (empty($filter)) return;

        try {
            $pag = RelatorioPaginacaoHelper::resolveParams($param);

            TTransaction::open('permission');
            $conn = TTransaction::get();

            $where  = ["v.sorteado = 'S'", "v.cancelado = 'N'"];
            $params = [];

            // Escopo do gerente: só as áreas dele, qualquer que seja o filtro enviado (inclusive NSU).
            if ($escopo = EscopoAcesso::condicaoArea('v.area_id', $params)) {
                $where[] = $escopo;
            }

            if (!empty($filter['nsu'])) {
                $where[] = 'v.nsu = :nsu';
                $params[':nsu'] = (int) $filter['nsu'];
            } else {
                if (!empty($filter['data_ini'])) {
                    $where[] = 'DATE(v.data_hora) >= :data_ini';
                    $params[':data_ini'] = $filter['data_ini'];
                }
                if (!empty($filter['data_fim'])) {
                    $where[] = 'DATE(v.data_hora) <= :data_fim';
                    $params[':data_fim'] = $filter['data_fim'];
                }
                if (!empty($filter['area_id'])) {
                    $where[] = 'v.area_id = :area_id';
                    $params[':area_id'] = $filter['area_id'];
                }
                if (!empty($filter['extracao_id'])) {
                    $where[] = 'v.extracao_id = :extracao_id';
                    $params[':extracao_id'] = $filter['extracao_id'];
                }
                if (!empty($filter['vendedor_id'])) {
                    $where[] = 'v.vendedor_id = :vendedor_id';
                    $params[':vendedor_id'] = $filter['vendedor_id'];
                }
                if ($filter['pago'] !== '') {
                    $where[] = 'v.sorteado_pago = :pago';
                    $params[':pago'] = $filter['pago'];
                }
            }

            // vw_vendajb não expõe jogo_id; o join com cad_modalidade traz o jogo
            // necessário para a exibição de colocação de Quininha/Seninha.
            $sql = 'SELECT v.*, m.jogo_id FROM vw_vendajb v'
                 . ' LEFT JOIN cad_modalidade m ON m.modalidade_id = v.modalidade_id'
                 . ' WHERE ' . implode(' AND ', $where)
                 . ' ORDER BY v.data_hora DESC';

            $result = RelatorioPaginacaoHelper::fetchPaginated($conn, $sql, $params, $pag['limit'], $pag['offset']);
            $this->totais = RelatorioPaginacaoHelper::fetchTotais($conn, $sql, $params, [
                'total_sorteio' => 'total_sorteio',
                'sorteado_valor' => 'sorteado_valor',
            ]);
            $rows   = $result['rows'];
            TTransaction::close();

            $this->datagrid->clear();
            foreach ($rows as $row) {
                // Substituição de colocação para Quininha/Seninha
                $row->sorteado_colocacao = $this->formatarColocacao($row->sorteado_colocacao, $row->jogo_id ?? 0);
                $this->datagrid->addItem($row);
            }

            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $result['total'], $pag['param'], $pag['limit']);

            $this->loaded = true;
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    private function formatarColocacao($colocacao, $jogo_id)
    {
        if (empty($colocacao)) return '';
        $map_qui = ['01' => 'QUI', '02' => 'QUA', '03' => 'TER'];
        $map_sen = ['01' => 'SEN', '02' => 'QUI', '03' => 'QUA'];
        $partes = explode(',', $colocacao);
        if ($jogo_id == self::JOGO_QUININHA) {
            return implode(' ', array_map(fn($p) => $map_qui[trim($p)] ?? $p, $partes));
        }
        if ($jogo_id == self::JOGO_SENINHA) {
            return implode(' ', array_map(fn($p) => $map_sen[trim($p)] ?? $p, $partes));
        }
        return $colocacao;
    }

    public function onPagar($param)
    {
        try {
            $jb_sorteio_id = (int) ($param['jb_sorteio_id'] ?? 0);
            if (empty($jb_sorteio_id)) {
                throw new Exception('Registro não informado.');
            }

            TTransaction::open('permission');
            $item = new MovJbSorteio($jb_sorteio_id);
            $jb   = !empty($item->jb_id) ? new MovJb($item->jb_id) : null;
            $situacao = null;
            if ($item && $jb && EscopoAcesso::podeArea($jb->area_id) && $item->sorteado_pago !== 'S' && Dinheiro::de($item->sorteado_valor)->ehPositivo()) {
                // Consulta do que será pago: o operador confirma este total e esta versão.
                $situacao = PagamentoPremio::situacao(
                    TTransaction::get(), (int) $jb->jb_id, (int) $jb->vendedor_id,
                    (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d')
                );
            }
            TTransaction::close();

            if (!$item || empty($item->jb_sorteio_id) || !$jb || !EscopoAcesso::podeArea($jb->area_id)) {
                throw new Exception('Premiação não encontrada.');
            }

            if ($item->sorteado_pago === 'S') {
                new TMessage('info', 'Este bilhete já foi pago!');
                return;
            }

            if (!Dinheiro::de($item->sorteado_valor)->ehPositivo()) {
                new TMessage('warning', 'Não há prêmio para este jogo.');
                return;
            }

            $aguardam = array_column(array_filter($situacao['itens'], fn ($i) => $i['aguarda_encerramento']), 'jb_sorteio_id');
            if (in_array($jb_sorteio_id, $aguardam, true)) {
                new TMessage('warning', PagamentoPremio::AGUARDA_ENCERRAMENTO);
                return;
            }

            if (!$situacao['pode_pagar']) {
                new TMessage('warning', $situacao['motivo']);
                return;
            }

            $action = new TAction([$this, 'onConfirmPagar']);
            $action->setParameter('jb_sorteio_id', $jb_sorteio_id);
            $action->setParameter('versao_pagamento', $situacao['versao_pagamento']);
            new TQuestion('Deseja pagar todos os prêmios deste bilhete? Total a pagar: '
                . Dinheiro::de($situacao['total_a_pagar'])->formatar()
                . ($aguardam ? '. Fica de fora o prêmio de sorteio ainda aberto.' : ''), $action);

        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function onConfirmPagar($param)
    {
        try {
            TTransaction::open('permission');
            $item = new MovJbSorteio($param['jb_sorteio_id']);
            $jb   = new MovJb($item->jb_id);
            EscopoAcesso::exigirArea($jb->area_id);

            // Mesma regra do app (prazo, cancelado, já pago); paga todos os premiados do bilhete, se
            // ainda forem os que o operador viu na confirmação (`versao_pagamento`). O painel sempre
            // envia a versão: não depende do modo compatível do app.
            $comprovante = PagamentoPremio::pagar(
                TTransaction::get(),
                (int) $jb->jb_id,
                (int) $jb->vendedor_id,
                (int) TSession::getValue('userid'),
                'web-' . bin2hex(random_bytes(12)),
                (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s'),
                false,
                (string) ($param['versao_pagamento'] ?? ''),
                true
            );
            TTransaction::close();

            new TMessage('info', 'Prêmio pago: ' . Dinheiro::de($comprovante['total_pago'])->formatar());
            $this->onReload([]);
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
