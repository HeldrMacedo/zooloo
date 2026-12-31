<?php

use Adianti\Control\TPage;
use Adianti\Control\TAction;
use Adianti\Control\TWindow;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;
use Adianti\Widget\Base\TElement;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Dialog\TInputDialog;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

class ConsultaVendasList extends TPage
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $panel;
    protected $loaded;
    protected $totais = [];

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_consulta_vendas');
        $this->form->setFormTitle('Consulta de Vendas');

        $data_ini   = new TDate('data_ini');
        $data_fim   = new TDate('data_fim');
        $area_id    = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao', EscopoAcesso::criteriaArea());
        $extracao_id = new TDBCombo('extracao_id', 'permission', 'Extracao', 'extracao_id', 'descricao');
        $vendedor_id = new TDBCombo('vendedor_id', 'permission', 'Vendedor', 'vendedor_id', 'nome', 'nome', EscopoAcesso::criteriaVendedor());
        $situacao   = new TCombo('situacao');
        $tipo       = new TCombo('tipo');
        $nsu        = new TEntry('nsu');

        $data_ini->setMask('dd/mm/yyyy'); $data_ini->setDatabaseMask('yyyy-mm-dd');
        $data_fim->setMask('dd/mm/yyyy'); $data_fim->setDatabaseMask('yyyy-mm-dd');
        $data_ini->setValue(date('Y-m-d'));
        $data_fim->setValue(date('Y-m-d'));

        $situacao->addItems(['' => 'TODOS', 'ATIVO' => 'ATIVO', 'CANCELADO' => 'CANCELADO']);
        $situacao->setDefaultOption(false);
        $situacao->setSize('100%');
        $situacao->setValue('');

        $tipo->addItems(GeralFinanceiroList::TIPOS);
        $tipo->setDefaultOption(false);
        $tipo->setSize('100%');
        $tipo->setValue(0);

        foreach ([$area_id, $extracao_id, $vendedor_id] as $f) {
            $f->setSize('100%');
            $f->setDefaultOption(true);
        }
        $nsu->placeholder = 'Busca exclusiva por NSU';

        $this->form->addFields([new TLabel('Data Ini:')], [$data_ini], [new TLabel('Data Fim:')], [$data_fim]);
        $this->form->addFields([new TLabel('Área:')], [$area_id], [new TLabel('Extração:')], [$extracao_id]);
        $this->form->addFields([new TLabel('Vendedor:')], [$vendedor_id], [new TLabel('Situação:')], [$situacao]);
        $this->form->addFields([new TLabel('Tipo:')], [$tipo], [new TLabel('NSU (exclusivo):')], [$nsu]);

        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');
        $this->form->addAction('Limpar', new TAction([$this, 'onClear']), 'fa:eraser red');

        if ($filter_data = TSession::getValue(__CLASS__.'_filter_data')) {
            $this->form->setData($filter_data);
        }

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';

        $col_nsu       = new TDataGridColumn('nsu', 'NSU', 'center', '7%');
        $col_data      = new TDataGridColumn('data_hora', 'Data/Hora', 'center', '14%');
        $col_vendedor  = new TDataGridColumn('vendedor', 'Vendedor', 'left', '16%');
        $col_modalidade = new TDataGridColumn('apresentacao', 'Modalidade', 'left', '12%');
        $col_situacao  = new TDataGridColumn('situacao', 'Situação', 'center', '8%');
        $col_extracao  = new TDataGridColumn('extracao', 'Extração', 'left', '12%');
        $col_comissao  = new TDataGridColumn('comissao_sorteio', 'Comissão', 'right', '9%');
        $col_total     = new TDataGridColumn('total_sorteio', 'Total', 'right', '9%');
        $col_previsto  = new TDataGridColumn('previsao_premio', 'Prev. Prêmio', 'right', '9%');

        $fmt_brl   = fn($v) => Dinheiro::de($v)->formatar();
        $col_comissao->setTransformer($fmt_brl);
        $col_total->setTransformer($fmt_brl);
        $col_previsto->setTransformer($fmt_brl);
        // Total exclui cancelados (fetchTotais no onReload).
        $col_comissao->setTotalFunction(fn() => $this->totais['comissao_sorteio'] ?? '0');
        $col_total->setTotalFunction(fn() => $this->totais['total_sorteio'] ?? '0');
        $col_previsto->setTotalFunction(fn() => $this->totais['previsao_premio'] ?? '0');

        $col_data->setTransformer(fn($v) => $v ? date('d/m/Y H:i:s', strtotime($v)) : '');

        $col_nsu->setTransformer(function($v, $object) {
            $nsu_str = str_pad($v, 6, '0', STR_PAD_LEFT);
            return "<a generator='adianti' href='index.php?class=ConsultaVendasList&method=onView&jb_sorteio_id={$object->jb_sorteio_id}' class='text-primary font-weight-bold' style='text-decoration:underline; cursor:pointer;'>{$nsu_str}</a>";
        });

        $col_situacao->setTransformer(function($v) {
            return $v === 'CANCELADO'
                ? "<span class='label label-danger'>CANCELADO</span>"
                : "<span class='label label-success'>ATIVO</span>";
        });

        foreach ([$col_nsu,$col_data,$col_vendedor,$col_modalidade,$col_situacao,$col_extracao,$col_comissao,$col_total,$col_previsto] as $c) {
            $this->datagrid->addColumn($c);
        }

        $action_view = new TDataGridAction([$this, 'onView']);
        $action_view->setButtonClass('btn btn-default btn-sm');
        $action_view->setLabel('Detalhes');
        $action_view->setImage('fa:eye blue');
        $action_view->setField('jb_sorteio_id');
        $this->datagrid->addAction($action_view);

        $action_cancel = new TDataGridAction([$this, 'onCancelar']);
        $action_cancel->setButtonClass('btn btn-default btn-sm');
        $action_cancel->setLabel('Cancelar');
        $action_cancel->setImage('fa:ban red');
        $action_cancel->setField('nsu');
        $action_cancel->setDisplayCondition([$this, 'podeCancelar']);
        $this->datagrid->addAction($action_cancel);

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
            'situacao' => ''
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

            $where  = ['1=1'];
            $params = [];

            // Escopo do gerente: só as áreas dele, qualquer que seja o filtro enviado (inclusive NSU).
            if ($escopo = EscopoAcesso::condicaoArea('area_id', $params)) {
                $where[] = $escopo;
            }

            // Modo NSU exclusivo
            if (!empty($filter['nsu'])) {
                $where[] = 'nsu = :nsu';
                $params[':nsu'] = (int) $filter['nsu'];
            } else {
                if (!empty($filter['data_ini'])) {
                    $where[] = 'DATE(data_hora) >= :data_ini';
                    $params[':data_ini'] = $filter['data_ini'];
                }
                if (!empty($filter['data_fim'])) {
                    $where[] = 'DATE(data_hora) <= :data_fim';
                    $params[':data_fim'] = $filter['data_fim'];
                }
                if (!empty($filter['area_id'])) {
                    $where[] = 'area_id = :area_id';
                    $params[':area_id'] = $filter['area_id'];
                }
                if (!empty($filter['extracao_id'])) {
                    $where[] = 'extracao_id = :extracao_id';
                    $params[':extracao_id'] = $filter['extracao_id'];
                }
                if (!empty($filter['vendedor_id'])) {
                    $where[] = 'vendedor_id = :vendedor_id';
                    $params[':vendedor_id'] = $filter['vendedor_id'];
                }
                if (!empty($filter['tipo'])) {
                    $where[] = 'filtro_banca = :filtro';
                    $params[':filtro'] = (int) $filter['tipo'];
                }
                if (!empty($filter['situacao'])) {
                    $where[] = 'situacao ILIKE :situacao';
                    $params[':situacao'] = '%' . $filter['situacao'] . '%';
                }
            }

            $sql = 'SELECT * FROM vw_vendajb WHERE ' . implode(' AND ', $where) . ' ORDER BY data_hora DESC';
            $result = RelatorioPaginacaoHelper::fetchPaginated($conn, $sql, $params, $pag['limit'], $pag['offset']);
            $ativo = fn(string $c) => "CASE WHEN situacao <> 'CANCELADO' THEN {$c} ELSE 0 END";
            $this->totais = RelatorioPaginacaoHelper::fetchTotais($conn, $sql, $params, [
                'comissao_sorteio' => $ativo('comissao_sorteio'),
                'total_sorteio'    => $ativo('total_sorteio'),
                'previsao_premio'  => $ativo('previsao_premio'),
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

    public function onView($param)
    {
        try {
            // vw_vendajb tem uma linha por item (mov_jb_sorteio): o NSU se repete entre os itens
            if (empty($param['jb_sorteio_id'])) {
                throw new Exception('Item da venda não informado.');
            }

            TTransaction::open('permission');
            $conn = TTransaction::get();

            $sql = 'SELECT v.*, u.login AS login_site FROM vw_vendajb v LEFT JOIN site.aposta_usuario a ON a.jb_id = v.nsu
                      LEFT JOIN site.usuario u ON u.usuario_id = a.usuario_id WHERE jb_sorteio_id = :jb_sorteio_id';
            $stmt = $conn->prepare($sql);
            $stmt->execute([':jb_sorteio_id' => (int) $param['jb_sorteio_id']]);
            $venda = $stmt->fetch(\PDO::FETCH_OBJ);
            TTransaction::close();

            if (!$venda || !EscopoAcesso::podeArea($venda->area_id)) {
                throw new Exception('Venda não encontrada.');
            }

            // Status de pagamento conforme regra original
            if ($venda->sorteado === 'S') {
                $sorteado_valor      = Dinheiro::de($venda->sorteado_valor);
                $sorteado_valor_pago = Dinheiro::de($venda->sorteado_valor_pago);

                if (!$sorteado_valor_pago->ehPositivo()) {
                    $pago_html = "<span class='badge bg-warning text-dark'>Não foi pago!</span>";
                } elseif ($sorteado_valor->comparar($sorteado_valor_pago) === 0) {
                    $pago_html = "<span class='badge bg-success'>Pago totalmente!</span>";
                } elseif ($sorteado_valor->maiorQue($sorteado_valor_pago)) {
                    $pago_html = "<span class='badge bg-info text-white'>Pago parcialmente!</span>";
                } else {
                    $pago_html = "<span class='badge bg-success'>Pago!</span>";
                }
            } else {
                $pago_html = "<span class='text-muted'>Venda sem premiação!</span>";
            }

            $sorteado_badge = ($venda->sorteado === 'S')
                ? "<span class='badge bg-success'>SIM</span>"
                : "<span class='badge bg-secondary'>NÃO</span>";

            $situacao_badge = ($venda->situacao === 'CANCELADO')
                ? "<span class='badge bg-danger'>CANCELADO</span>"
                : "<span class='badge bg-success'>ATIVO</span>";

            $nsu_formatado = str_pad($venda->nsu, 6, '0', STR_PAD_LEFT);
            $data_hora     = $venda->data_hora ? date('d/m/Y H:i:s', strtotime($venda->data_hora)) : '—';
            $poule         = $venda->poule ?? $venda->pouple ?? '—';
            $palpites      = !empty($venda->palpites) ? str_replace(',', ' ', $venda->palpites) : (!empty($venda->palpite) ? str_replace(',', ' ', $venda->palpite) : '—');
            $total_fmt     = Dinheiro::de($venda->total_sorteio)->formatar();
            $comissao_fmt  = Dinheiro::de($venda->comissao_sorteio)->formatar();
            $previsto_fmt  = Dinheiro::de($venda->previsao_premio)->formatar();
            $coloc_ini     = $venda->colocao_inicial ?? $venda->colocacao_inicial ?? '1';
            $coloc_fim     = $venda->colocao_final ?? $venda->colocacao_final ?? '1';

            $reimpressao_info = ($venda->reimpressao ?? 0);
            if (!empty($venda->data_reimpressao)) {
                $reimpressao_info .= ' - ' . date('d/m/Y H:i', strtotime($venda->data_reimpressao));
            } else {
                $reimpressao_info .= ' - Sem Reimpressão';
            }

            $dono = $venda->login_site === null ? '' : '<br><strong>Usuário do site:</strong> ' . htmlspecialchars($venda->login_site);
            $content = new TElement('div');
            $content->style = 'padding: 15px; font-size: 14px;';
            $content->add("
                <div class='card mb-2'>
                    <div class='card-header bg-primary text-white d-flex justify-content-between align-items-center' style='padding: 10px 15px;'>
                        <strong><i class='fa fa-receipt'></i> Detalhes da Venda - NSU {$nsu_formatado}</strong>
                        <span>{$situacao_badge}</span>
                    </div>
                    <div class='card-body' style='line-height: 1.8; padding: 15px;'>
                        <div class='row'>
                            <div class='col-md-6'>
                                <strong>Cliente:</strong> " . ($venda->cliente ?: '—') . "<br>
                                <strong>Fone:</strong> " . ($venda->fone ?: '—') . "<br>
                                <strong>Data:</strong> {$data_hora}<br>
                                <strong>Bilhete/Poule:</strong> {$poule}<br>
                                <strong>Extração:</strong> {$venda->extracao}<br>
                                <strong>Vendedor:</strong> {$venda->vendedor}{$dono}
                            </div>
                            <div class='col-md-6'>
                                <strong>Modalidade:</strong> " . ($venda->apresentacao ?? $venda->modalidade) . "<br>
                                <strong>Sorteado:</strong> {$sorteado_badge}<br>
                                <strong>Pagamento:</strong> {$pago_html}<br>
                                <strong>Palpites (Qtde):</strong> " . ($venda->qtde_palpites ?? 1) . "<br>
                                <strong>Prêmios:</strong> {$coloc_ini}ºP ao {$coloc_fim}ºP<br>
                                <strong>Valor a pagar:</strong> <span class='text-primary font-weight-bold'>{$total_fmt}</span>
                            </div>
                        </div>

                        <hr style='margin: 12px 0;'>

                        <div>
                            <strong>Palpites:</strong>
                            <div class='zoo-note zoo-palpites'>
                                {$palpites}
                            </div>
                        </div>

                        <hr style='margin: 12px 0;'>

                        <div class='row text-muted'>
                            <div class='col-md-6'>
                                <strong>NSU:</strong> {$venda->nsu}<br>
                                <strong>MD5:</strong> " . ($venda->md5 ?: '—') . "
                            </div>
                            <div class='col-md-6'>
                                <strong>Comissão:</strong> {$comissao_fmt} | <strong>Prev. Prêmio:</strong> {$previsto_fmt}<br>
                                <strong>Reimpressão:</strong> {$reimpressao_info}
                            </div>
                        </div>
                    </div>
                </div>
            ");

            $window = TWindow::create('Detalhes da Venda', 680, null);
            $window->add($content);
            $window->show();

        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
        }
    }

    /** Mostra o botão; quem recusa de verdade é o CancelamentoPainel. */
    public function podeCancelar($object)
    {
        return (int) $object->filtro_banca === JogoInstantaneo::FILTRO_BANCA
            && $object->situacao !== 'CANCELADO'
            && CancelamentoPainel::permitido();
    }

    /** Pede o motivo. O cancelamento vale para o bilhete (NSU) inteiro. */
    public static function onCancelar($param)
    {
        $form = new BootstrapFormBuilder('form_cancelar_bilhete');
        $nsu = new THidden('nsu');
        $nsu->setValue((int) ($param['nsu'] ?? 0));
        $motivo = new TEntry('motivo');
        $motivo->setSize('100%');
        $motivo->setMaxLength(200);
        // Token por sessão: um formulário forjado em outro site não o conhece.
        if (!TSession::getValue(__CLASS__ . '_token_cancelar')) {
            TSession::setValue(__CLASS__ . '_token_cancelar', bin2hex(random_bytes(16)));
        }
        $token = new THidden('token');
        $token->setValue(TSession::getValue(__CLASS__ . '_token_cancelar'));
        $form->addFields([$nsu, $token]);
        $form->addFields([new TLabel('Motivo:')], [$motivo]);
        $form->addAction('Confirmar cancelamento', new TAction([__CLASS__, 'onConfirmarCancelamento']), 'fa:ban red');

        new TInputDialog('Cancelar bilhete ' . str_pad((string) (int) ($param['nsu'] ?? 0), 6, '0', STR_PAD_LEFT), $form);
    }

    public static function onConfirmarCancelamento($param)
    {
        try {
            // Só o POST do diálogo: link ou formulário de fora não cancela.
            $esperado = (string) TSession::getValue(__CLASS__ . '_token_cancelar');
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
                || $esperado === '' || !hash_equals($esperado, (string) ($param['token'] ?? ''))) {
                throw new BusinessException('Confirme o cancelamento pela Consulta de Vendas.');
            }
            CancelamentoPainel::cancelar((int) ($param['nsu'] ?? 0), $param['motivo'] ?? null);
            new TMessage('info', 'Bilhete cancelado.', new TAction([__CLASS__, 'onReload']));
        } catch (Exception $e) {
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
