<?php

use Adianti\Core\AdiantiCoreApplication;
use Adianti\Control\TPage;
use Adianti\Control\TAction;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;
use Adianti\Widget\Base\TElement;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Dialog\TQuestion;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Descarrego do JB: apostas que passaram do limite de descarga por palpite/colocação.
 * Paridade com o legado allsystem (DescarregojbService / DescarregojbResource / descarrego-jb).
 * Regras: docs/exec-plans/completed/2026-12-05-descarrego-paridade-legado.md
 */
class DescarregoList extends TPage
{
    const MODO_PENDENTE_DETALHADA     = 'pendente_detalhada';
    const MODO_PENDENTE_AGRUPADA      = 'pendente_agrupada';
    const MODO_DESCARREGADA_DETALHADA = 'descarregada_detalhada';
    const MODO_DESCARREGADA_AGRUPADA  = 'descarregada_agrupada';

    const MSG_ERRO_PROCESSAR    = 'Erro ao processar!';
    const MSG_SORTEIO_ENCERRADO = 'Sorteio encerrado: o descarrego não pode mais ser processado.';

    /** Colocação jogada => coluna "processado" correspondente. */
    const COLUNAS_PROCESSADO = [
        'jogou_colocacao_01' => 'processado_colocacao_01',
        'jogou_colocacao_02' => 'processado_colocacao_02',
        'jogou_colocacao_03' => 'processado_colocacao_03',
        'jogou_colocacao_04' => 'processado_colocacao_04',
        'jogou_colocacao_05' => 'processado_colocacao_05',
        'jogou_colocacao_06' => 'processado_colocacao_06',
        'jogou_colocacao_07' => 'processado_colocacao_07',
        'jogou_colocacao_08' => 'processado_colocacao_08',
        'jogou_colocacao_09' => 'processado_colocacao_09',
        'jogou_colocacao_10' => 'processado_colocacao_10',
    ];

    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $panel;
    protected $loaded;
    protected $modo;
    protected $contador;
    protected $totalGeral = '0';

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_descarrego');
        $this->form->setFormTitle('Descarrego');

        // Legado: só extrações ativas (ExtracaoRepository.findAllExtracaoJb); aqui, ativas do JB.
        $criteria_extracao = new TCriteria;
        $criteria_extracao->add(new TFilter('ativo', '=', 'S'));
        $criteria_extracao->add(new TFilter('filtro_banca', '=', 1));

        $data          = new TDate('data');
        $area_id       = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao', EscopoAcesso::criteriaArea());
        $extracao_id   = new TDBCombo('extracao_id', 'permission', 'Extracao', 'extracao_id', 'descricao', 'descricao', $criteria_extracao);
        $tipo_consulta = new TCombo('tipo_consulta');

        $data->setMask('dd/mm/yyyy');
        $data->setDatabaseMask('yyyy-mm-dd');
        $data->setValue(date('Y-m-d'));

        foreach ([$area_id, $extracao_id] as $f) {
            $f->setSize('100%');
            $f->setDefaultOption(true);
        }

        $tipo_consulta->addItems([
            self::MODO_PENDENTE_DETALHADA     => 'Pendentes [Detalhada]',
            self::MODO_PENDENTE_AGRUPADA      => 'Pendentes [Agrupada]',
            self::MODO_DESCARREGADA_DETALHADA => 'Descarregadas [Detalhada]',
            self::MODO_DESCARREGADA_AGRUPADA  => 'Descarregadas [Agrupada]'
        ]);
        $tipo_consulta->setDefaultOption(false);
        $tipo_consulta->setValue(self::MODO_PENDENTE_DETALHADA);
        $tipo_consulta->setSize('100%');

        $this->form->addFields(
            [new TLabel('Data:')], [$data],
            [new TLabel('Área:')], [$area_id]
        );
        $this->form->addFields(
            [new TLabel('Extração:*')], [$extracao_id],
            [new TLabel('Tipo de Consulta:')], [$tipo_consulta]
        );

        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');
        $this->form->addAction('Limpar', new TAction([$this, 'onClear']), 'fa:eraser red');

        if ($filter_data = TSession::getValue(__CLASS__.'_filter_data')) {
            $this->form->setData($filter_data);
            $this->modo = $filter_data->tipo_consulta ?? self::MODO_PENDENTE_DETALHADA;
        } else {
            $this->modo = self::MODO_PENDENTE_DETALHADA;
        }

        // Legado: Processar, Processar Todas e PDF só com o sorteio aberto (situacao 'A').
        // O gerente só consulta (EscopoAcesso::SOMENTE_LEITURA_GERENTE): os botões somem.
        $pode_processar = $this->isPendente()
            && EscopoAcesso::metodoLiberado(__CLASS__, 'onProcessarTodas')
            && self::sorteioAbertoDoFiltro(TSession::getValue(__CLASS__.'_filter'));

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';

        $this->buildDatagridColumns($pode_processar);

        $this->datagrid->createModel();

        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        $this->contador = new TElement('span');
        $this->contador->{'class'} = 'badge bg-warning text-dark';

        $this->panel = new TPanelGroup();
        $this->panel->addHeaderWidget($this->contador);
        $this->panel->add($this->datagrid)->style = 'overflow-x:auto';
        $this->panel->addFooter($this->pageNavigation);

        if ($pode_processar) {
            $btn_pdf = $this->panel->addHeaderActionLink('Download PDF', new TAction([$this, 'onGerarPdf'], ['register_state' => 'false']), 'far:file-pdf');
            $btn_pdf->class = 'btn btn-sm btn-default';
            $btn_proc_todas = $this->panel->addHeaderActionLink('Processar Todas', new TAction([$this, 'onConfirmProcessarTodas']), 'fa:cogs');
            $btn_proc_todas->class = 'btn btn-sm btn-warning';
        }

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $container->add($this->form);
        $container->add($this->panel);
        parent::add($container);
    }

    private function isPendente(): bool
    {
        return in_array($this->modo, [self::MODO_PENDENTE_DETALHADA, self::MODO_PENDENTE_AGRUPADA], true);
    }

    private function buildDatagridColumns(bool $pode_processar)
    {
        $col_idx      = new TDataGridColumn('idx', '#', 'center', '5%');
        $col_apostado = new TDataGridColumn('apostado', 'Apostado', 'right', '18%');
        $col_jogou    = new TDataGridColumn('jogou', 'Jogo', 'left', '40%');

        $col_apostado->setTransformer(fn($v) => Dinheiro::de($v)->formatar());
        // Legado soma todas as linhas da consulta, não só a página exibida.
        $col_apostado->setTotalFunction(fn($values) => $this->totalGeral);

        if (!$this->isPendente()) {
            $col_data    = new TDataGridColumn('data_hora', 'Data/Hora', 'center', '17%');
            $col_usuario = new TDataGridColumn('nome', 'Usuário', 'left', '20%');
            $col_data->setTransformer(fn($v) => $v ? date('d/m/Y H:i:s', strtotime($v)) : '');

            foreach ([$col_idx, $col_data, $col_usuario, $col_apostado, $col_jogou] as $c) {
                $this->datagrid->addColumn($c);
            }
            return;
        }

        $col_data = new TDataGridColumn('data_sorteio', 'Data', 'center', '12%');
        $col_data->setTransformer(fn($v) => $v ? date('d/m/Y', strtotime($v)) : '');

        foreach ([$col_idx, $col_data, $col_apostado, $col_jogou] as $c) {
            $this->datagrid->addColumn($c);
        }

        if ($pode_processar) {
            $action_proc = new TDataGridAction([$this, 'onConfirmProcessarItem']);
            $action_proc->setButtonClass('btn btn-info btn-sm');
            $action_proc->setLabel('Processar');
            $action_proc->setImage('fa:check');
            $action_proc->setField('palpite');
            $action_proc->setField('mod_abreviacao');
            $action_proc->setField('colocacao');
            $action_proc->setField('data_sorteio');
            $action_proc->setField('extracao');
            $action_proc->setField('jogou');
            $action_proc->setDisplayCondition(fn($obj) => trim((string) ($obj->situacao ?? '')) === 'A');
            $this->datagrid->addAction($action_proc);
        }
    }

    public function onSearch($param)
    {
        $data = $this->form->getData();
        $this->modo = $data->tipo_consulta ?? self::MODO_PENDENTE_DETALHADA;
        TSession::setValue(__CLASS__.'_modo', $this->modo);
        TSession::setValue(__CLASS__.'_filter_data', $data);
        $this->form->setData($data);

        if (empty($data->extracao_id)) {
            TSession::setValue(__CLASS__.'_filter', null);
            $this->datagrid->clear();
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, 0);
            $this->loaded = true;
            new TMessage('info', 'Selecione uma extração!');
            return;
        }

        TSession::setValue(__CLASS__.'_filter', (array) $data);

        // Colunas (pendente x descarregada) e botões (sorteio aberto) saem do construtor, que rodou
        // com o filtro anterior: recarrega a tela já com o filtro novo.
        $this->loaded = true;
        AdiantiCoreApplication::loadPage(__CLASS__, 'onReload', RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onClear($param)
    {
        TSession::setValue(__CLASS__.'_filter_data', null);
        TSession::setValue(__CLASS__.'_filter', null);
        TSession::setValue(__CLASS__.'_modo', self::MODO_PENDENTE_DETALHADA);
        $this->form->clear();
        $this->datagrid->clear();
        RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, 0);

        $data = (object) [
            'data'          => date('Y-m-d'),
            'area_id'       => '',
            'extracao_id'   => '',
            'tipo_consulta' => self::MODO_PENDENTE_DETALHADA
        ];
        $this->form->setData($data);
    }

    public function onReload($param = [])
    {
        $filter = TSession::getValue(__CLASS__.'_filter');
        if (empty($filter) || empty($filter['extracao_id'])) {
            $this->datagrid->clear();
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, 0);
            $this->loaded = true;
            return;
        }

        $this->modo = $filter['tipo_consulta'] ?? (TSession::getValue(__CLASS__.'_modo') ?? self::MODO_PENDENTE_DETALHADA);

        try {
            $pag = RelatorioPaginacaoHelper::resolveParams($param);

            TTransaction::open('permission');
            $conn = TTransaction::get();

            [$sql, $params] = $this->consultaDoFiltro($filter);

            $result = RelatorioPaginacaoHelper::fetchPaginated($conn, $sql, $params, $pag['limit'], $pag['offset']);

            $stmtTotal = $conn->prepare("SELECT COALESCE(SUM(apostado), 0) FROM ({$sql}) AS _total");
            RelatorioPaginacaoHelper::bindParams($stmtTotal, $params);
            $stmtTotal->execute();
            $this->totalGeral = (string) $stmtTotal->fetchColumn();

            $stmtHora = $conn->prepare('SELECT hora_limite FROM cad_extracao WHERE extracao_id = :e');
            $stmtHora->execute([':e' => (int) $filter['extracao_id']]);
            $hora_limite = (string) $stmtHora->fetchColumn();
            TTransaction::close();

            $this->datagrid->clear();
            $idx = $pag['offset'] + 1;

            foreach ($result['rows'] as $row) {
                $row->idx = $idx++;
                $this->datagrid->addItem($row);
            }

            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $result['total'], $pag['param'], $pag['limit']);

            $this->mostrarContagem($params[':dataSorteio'], $hora_limite);

            $this->loaded = true;

        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    /**
     * SQL e parâmetros da consulta da tela para o filtro salvo (respeita o escopo do gerente).
     * @return array{0:string, 1:array<string,mixed>}
     */
    private function consultaDoFiltro(array $filter): array
    {
        $data_sorteio = !empty($filter['data']) ? $filter['data'] : date('Y-m-d');
        $area_id      = !empty($filter['area_id']) ? (int) $filter['area_id'] : null;

        // Escopo do gerente: a consulta filtra uma área só; tem de ser uma das dele.
        if (EscopoAcesso::restrito()) {
            $areas = EscopoAcesso::areaIds();
            if (!$area_id && count($areas) === 1) {
                $area_id = $areas[0];
            }
            if (!$area_id || !EscopoAcesso::podeArea($area_id)) {
                throw new Exception('Escolha uma das suas áreas.');
            }
        }

        $consultar_processados = in_array($this->modo, [self::MODO_DESCARREGADA_DETALHADA, self::MODO_DESCARREGADA_AGRUPADA], true);
        $consulta_agrupados    = in_array($this->modo, [self::MODO_PENDENTE_AGRUPADA, self::MODO_DESCARREGADA_AGRUPADA], true);

        $params = [
            ':dataSorteio' => $data_sorteio,
            ':extracao'    => (int) $filter['extracao_id'],
        ];
        if ($area_id) {
            $params[':area'] = $area_id;
        }

        return [self::getDescarregoQuery($consultar_processados, $consulta_agrupados, (bool) $area_id), $params];
    }

    /** Legado: "Xh Ym Zs para encerrar" até a hora limite da extração, só no dia do sorteio. */
    private function mostrarContagem(string $data_sorteio, string $hora_limite): void
    {
        $segundos = self::segundosParaEncerrar($data_sorteio, $hora_limite, new DateTimeImmutable('now'));
        if ($segundos === null) {
            return;
        }

        $this->contador->{'id'} = 'descarrego_contador';
        $this->contador->{'data-encerra-em'} = $segundos;
        $this->contador->add(self::formatarContagem($segundos));

        $script = new TElement('script');
        $script->add(
            "(function(){var el=document.getElementById('descarrego_contador');if(!el)return;"
            . "var fim=Date.now()+parseInt(el.getAttribute('data-encerra-em'),10)*1000;"
            . "clearInterval(window.__descarregoContador);"
            . "window.__descarregoContador=setInterval(function(){var d=Math.floor((fim-Date.now())/1000);"
            . "if(d<=0||!document.body.contains(el)){el.textContent='';clearInterval(window.__descarregoContador);return;}"
            . "el.textContent=Math.floor(d/3600)+'h '+Math.floor(d%3600/60)+'m '+(d%60)+'s para encerrar';},1000);})();"
        );
        $this->contador->add($script);
    }

    /** Segundos até data + hora limite (HH:MM, segundos zerados como no legado); null se não for hoje ou já passou. */
    public static function segundosParaEncerrar(string $data_sorteio, string $hora_limite, DateTimeImmutable $agora): ?int
    {
        if ($hora_limite === '' || $data_sorteio !== $agora->format('Y-m-d')) {
            return null;
        }
        [$h, $m] = array_map('intval', explode(':', $hora_limite) + [0, 0]);
        $limite = $agora->setTime($h, $m, 0);
        $segundos = $limite->getTimestamp() - $agora->getTimestamp();
        return $segundos > 0 ? $segundos : null;
    }

    public static function formatarContagem(int $segundos): string
    {
        return sprintf('%dh %dm %ds para encerrar', intdiv($segundos, 3600) % 24, intdiv($segundos % 3600, 60), $segundos % 60);
    }

    public static function textoContagem(string $data_sorteio, string $hora_limite, DateTimeImmutable $agora): string
    {
        $segundos = self::segundosParaEncerrar($data_sorteio, $hora_limite, $agora);
        return $segundos === null ? '' : self::formatarContagem($segundos);
    }

    public function onConfirmProcessarItem($param)
    {
        $jogou = $param['jogou'] ?? '';
        $action = new TAction([$this, 'onProcessarItem']);
        foreach (['palpite', 'mod_abreviacao', 'colocacao', 'data_sorteio', 'extracao', 'jogou'] as $f) {
            if (isset($param[$f])) {
                $action->setParameter($f, $param[$f]);
            }
        }

        new TQuestion("Deseja processar este descarrego ({$jogou})?", $action);
    }

    /**
     * Processar um item. Como no legado, vale para todas as áreas (o filtro de área só limita a
     * consulta) e marca todas as apostas do palpite+modalidade na colocação.
     */
    public function onProcessarItem($param)
    {
        try {
            $data_sorteio = $param['data_sorteio'] ?? '';
            $extracao_id  = (int) ($param['extracao'] ?? 0);
            $abreviacao   = $param['mod_abreviacao'] ?? '';
            $palpite      = $param['palpite'] ?? '';
            $colocacao    = $param['colocacao'] ?? '';
            [$id_usuario, $nome_usuario] = self::usuarioLogado();

            if (empty($data_sorteio) || empty($extracao_id) || empty($abreviacao) || empty($palpite)) {
                throw new Exception('Parâmetros inválidos para processamento.');
            }

            TTransaction::open('permission');
            $conn = TTransaction::get();

            self::exigirSorteioAberto($conn, $data_sorteio, $extracao_id);

            $count = 0;
            $agrupado = ($colocacao === 'jogou_colocacao_PP');
            if ($agrupado) {
                // Agrupado: processa todas as colocações pendentes do palpite (processarPalpitesAgrupado)
                $sqlBusca = self::getDescarregoQuery(false, false, false, true, true);
                $stmtBusca = $conn->prepare($sqlBusca);
                $stmtBusca->bindValue(':dataSorteio', $data_sorteio);
                $stmtBusca->bindValue(':extracao', $extracao_id, \PDO::PARAM_INT);
                $stmtBusca->bindValue(':palpite', $palpite);
                $stmtBusca->bindValue(':modabreviacao', $abreviacao);
                $stmtBusca->execute();
                $pendentes = $stmtBusca->fetchAll(\PDO::FETCH_OBJ);

                self::validarResultadoAgrupado($pendentes);

                foreach ($pendentes as $p) {
                    $count += self::executarProcessamento($conn, $data_sorteio, $extracao_id, $p->mod_abreviacao, $p->palpite, $p->colocacao, $id_usuario, $nome_usuario);
                }
            } else {
                $count = self::executarProcessamento($conn, $data_sorteio, $extracao_id, $abreviacao, $palpite, $colocacao, $id_usuario, $nome_usuario);
            }

            if ($count === 0) {
                throw new Exception(self::MSG_ERRO_PROCESSAR);
            }

            self::registrarLog($agrupado ? 'Processado Agrupado' : 'Processar', $data_sorteio, $extracao_id, $param['jogou'] ?? "{$abreviacao} {$palpite}", $count);

            TTransaction::close();

            new TMessage('info', 'Processado com sucesso!');
            $this->onReload();

        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function onConfirmProcessarTodas($param)
    {
        $filter = TSession::getValue(__CLASS__.'_filter');
        if (empty($filter['extracao_id'])) {
            new TMessage('warning', 'Selecione uma extração antes de processar!');
            return;
        }

        $action = new TAction([$this, 'onProcessarTodas']);
        new TQuestion('Deseja processar todas as apostas excedentes desta extração?', $action);
    }

    /** Processar Todas (processarTodosPalpites): todo o excesso da data/extração, de todas as áreas. */
    public function onProcessarTodas($param)
    {
        try {
            $filter       = TSession::getValue(__CLASS__.'_filter');
            $data_sorteio = !empty($filter['data']) ? $filter['data'] : date('Y-m-d');
            $extracao_id  = (int) ($filter['extracao_id'] ?? 0);
            [$id_usuario, $nome_usuario] = self::usuarioLogado();

            if (empty($data_sorteio) || empty($extracao_id)) {
                throw new Exception('Selecione data e extração.');
            }

            TTransaction::open('permission');
            $conn = TTransaction::get();

            self::exigirSorteioAberto($conn, $data_sorteio, $extracao_id);

            $sqlBusca = self::getDescarregoQuery(false, false);
            $stmtBusca = $conn->prepare($sqlBusca);
            $stmtBusca->bindValue(':dataSorteio', $data_sorteio);
            $stmtBusca->bindValue(':extracao', $extracao_id, \PDO::PARAM_INT);
            $stmtBusca->execute();
            $pendentes = $stmtBusca->fetchAll(\PDO::FETCH_OBJ);

            $count = 0;
            foreach ($pendentes as $p) {
                $count += self::executarProcessamento($conn, $data_sorteio, $extracao_id, $p->mod_abreviacao, $p->palpite, $p->colocacao, $id_usuario, $nome_usuario);
            }

            if ($count === 0) {
                throw new Exception(self::MSG_ERRO_PROCESSAR);
            }

            $agrupada = (($filter['tipo_consulta'] ?? '') === self::MODO_PENDENTE_AGRUPADA);
            self::registrarLog($agrupada ? 'Processar Todas Agrupado' : 'Processar Todas', $data_sorteio, $extracao_id, 'todas', $count);

            TTransaction::close();

            new TMessage('info', "Descarrego processado com sucesso! Total de registros: {$count}");
            $this->onReload();

        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    /** Download PDF (legado downloadPDF): todas as linhas pendentes do filtro, com TOTAL. */
    public function onGerarPdf($param)
    {
        try {
            $filter = TSession::getValue(__CLASS__.'_filter');
            if (empty($filter['extracao_id'])) {
                throw new Exception('Selecione uma extração!');
            }
            $this->modo = $filter['tipo_consulta'] ?? self::MODO_PENDENTE_DETALHADA;
            if (!$this->isPendente()) {
                throw new Exception('O PDF é gerado só para os pendentes.');
            }

            TTransaction::open('permission');
            $conn = TTransaction::get();

            [$sql, $params] = $this->consultaDoFiltro($filter);
            self::exigirSorteioAberto($conn, $params[':dataSorteio'], $params[':extracao']);

            $stmt = $conn->prepare($sql);
            RelatorioPaginacaoHelper::bindParams($stmt, $params);
            $stmt->execute();
            $linhas = $stmt->fetchAll(\PDO::FETCH_OBJ);

            $banca = (string) $conn->query('SELECT nome_banca FROM cfg_parametros ORDER BY parametros_id LIMIT 1')->fetchColumn();
            $stmtExt = $conn->prepare('SELECT descricao FROM cad_extracao WHERE extracao_id = :e');
            $stmtExt->execute([':e' => $params[':extracao']]);
            $extracao = (string) $stmtExt->fetchColumn();
            TTransaction::close();

            // cache de métricas de fonte fora do vendor/ (versionado)
            $options = new \Dompdf\Options();
            $options->setFontCache(sys_get_temp_dir());
            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml(self::htmlPdf($banca, $extracao, $linhas));
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();

            $output = 'app/output/descarrego_' . uniqid() . '.pdf';
            self::gravarPdf($output, $dompdf->output());
            TPage::openFile($output, 'descarrego.pdf');

        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public static function gravarPdf(string $arquivo, string $conteudo): void
    {
        if ($conteudo === '' || @file_put_contents($arquivo, $conteudo) !== strlen($conteudo)) {
            @unlink($arquivo);
            error_log("DescarregoList: sem gravação em {$arquivo}");
            throw new BusinessException('Não foi possível gravar o PDF no servidor. Avise o suporte.');
        }
    }

    /** HTML do PDF: nome da banca, "Descarrego: <extração>", tabela #/Jogo/Valor e TOTAL. */
    public static function htmlPdf(string $banca, string $extracao, array $linhas): string
    {
        $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $total = Dinheiro::zero();
        $corpo = '';
        foreach (array_values($linhas) as $i => $l) {
            $apostado = Dinheiro::de($l->apostado);
            $total = $total->somar($apostado);
            $corpo .= '<tr><td>' . ($i + 1) . '</td><td>' . $e($l->jogou) . '</td><td>' . $e($apostado->formatar()) . '</td></tr>';
        }

        return '<html><head><meta charset="utf-8"><style>'
            . 'body{font-family:DejaVu Sans,sans-serif;font-size:12px}h2{text-align:center;margin:0 0 8px}'
            . 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:4px;text-align:left}'
            . 'tfoot td{font-weight:bold}</style></head><body>'
            . '<h2>' . $e($banca) . '</h2>'
            . '<p>Descarrego: ' . $e($extracao) . '</p>'
            . '<table><thead><tr><th>#</th><th>Jogo</th><th>Valor</th></tr></thead><tbody>' . $corpo . '</tbody>'
            . '<tfoot><tr><td></td><td>TOTAL</td><td>' . $e($total->formatar()) . '</td></tr></tfoot></table>'
            . '</body></html>';
    }

    /** Legado (processarPalpitesAgrupado): mais de 10 linhas para um palpite é erro de consulta. */
    public static function validarResultadoAgrupado(array $pendentes): void
    {
        if (count($pendentes) > 10) {
            throw new Exception('Erro na consulta de descarrego, resultado = ' . count($pendentes));
        }
    }

    /** @return array{0:int, 1:string} id e nome do usuário logado (chaves gravadas no login) */
    private static function usuarioLogado(): array
    {
        $id = (int) TSession::getValue('userid');
        if ($id <= 0) {
            throw new Exception('Sessão expirada. Entre novamente.');
        }
        return [$id, (string) (TSession::getValue('username') ?: TSession::getValue('login'))];
    }

    private static function sorteioAberto(PDO $conn, string $data_sorteio, int $extracao_id): bool
    {
        $stmt = $conn->prepare(
            "SELECT 1 FROM mov_sorteio WHERE data_sorteio = :d AND extracao_id = :e AND situacao = 'A' LIMIT 1"
        );
        $stmt->execute([':d' => $data_sorteio, ':e' => $extracao_id]);
        return (bool) $stmt->fetchColumn();
    }

    private static function exigirSorteioAberto(PDO $conn, string $data_sorteio, int $extracao_id): void
    {
        if (!self::sorteioAberto($conn, $data_sorteio, $extracao_id)) {
            throw new Exception(self::MSG_SORTEIO_ENCERRADO);
        }
    }

    private static function sorteioAbertoDoFiltro($filter): bool
    {
        if (empty($filter['extracao_id'])) {
            return false;
        }
        try {
            TTransaction::open('permission');
            $aberto = self::sorteioAberto(TTransaction::get(), !empty($filter['data']) ? $filter['data'] : date('Y-m-d'), (int) $filter['extracao_id']);
            TTransaction::close();
            return $aberto;
        } catch (Exception $e) {
            TTransaction::rollback();
            return false;
        }
    }

    /**
     * Log da ação (legado: register_log com acao "Descarrego" e o histórico). Gravado em
     * system_change_log (conexão `log`), dentro da transação do processamento.
     */
    private static function registrarLog(string $historico, string $data_sorteio, int $extracao_id, string $jogo, int $registros): void
    {
        TTransaction::open('log');
        try {
            $log = new SystemChangeLog;
            $log->logdate        = date('Y-m-d H:i:s');
            $log->log_year       = date('Y');
            $log->log_month      = date('m');
            $log->log_day        = date('d');
            $log->login          = TSession::getValue('login');
            $log->tablename      = 'mov_jb_sort_palpite';
            $log->primarykey     = 'jb_palpites_id';
            $log->operation      = 'Descarrego';
            $log->columnname     = $historico;
            $log->oldvalue       = '';
            $log->newvalue       = "data={$data_sorteio};extracao={$extracao_id};jogo={$jogo};registros={$registros}";
            $log->access_ip      = $_SERVER['REMOTE_ADDR'] ?? null;
            $log->transaction_id = TTransaction::getUniqId();
            $log->session_id     = session_id();
            $log->class_name     = __CLASS__;
            $log->php_sapi       = php_sapi_name();
            $log->store();
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Marca processado_colocacao_NN = 'S' nas apostas não canceladas que jogaram a colocação, do
     * palpite+modalidade da data/extração (todas as áreas, como no legado), e grava o histórico em
     * data_jb_sort_palpite. O legado marcava também canceladas e colocações não jogadas (B55).
     * Devolve as linhas afetadas; colocação desconhecida devolve 0.
     */
    public static function executarProcessamento($conn, $data_sorteio, $extracao_id, $abreviacao, $palpite, $jogou_colocacao, $id_usuario, $nome_usuario)
    {
        $processado = self::COLUNAS_PROCESSADO[$jogou_colocacao] ?? null;
        if (!$processado) return 0;

        $params = [
            ':data_sorteio'      => $data_sorteio,
            ':extracao_id'       => (int) $extracao_id,
            ':abrev_modalidade'  => $abreviacao,
            ':palpite'           => $palpite,
        ];

        // Um comando só: o histórico sai exatamente das linhas marcadas, mesmo com cancelamento concorrente.
        $stmt = $conn->prepare("
            WITH marcadas AS (
                UPDATE mov_jb_sort_palpite mjsp
                SET {$processado} = 'S'
                FROM cad_modalidade cm, int_jogo ij, mov_sorteio ms, mov_jb mj
                WHERE cm.modalidade_id = mjsp.modalidade_id
                  AND ij.jogo_id = cm.jogo_id
                  AND ms.sorteio_id = mjsp.sorteio_id
                  AND mj.jb_id = mjsp.jb_id AND mj.cancelado = 'N'
                  AND mjsp.{$jogou_colocacao} = 'S'
                  AND ms.data_sorteio = :data_sorteio
                  AND ms.extracao_id = :extracao_id
                  AND ij.abreviacao = :abrev_modalidade
                  AND mjsp.palpite = :palpite
                RETURNING mjsp.jb_palpites_id
            )
            INSERT INTO data_jb_sort_palpite (jb_palpites_id, data_hora, id_usuario, nome)
            SELECT jb_palpites_id, :data_hora, :id_usuario, :nome_usuario FROM marcadas
        ");
        $stmt->execute($params + [
            ':data_hora'    => date('Y-m-d H:i:s'),
            ':id_usuario'   => $id_usuario,
            ':nome_usuario' => $nome_usuario,
        ]);

        return $stmt->rowCount();
    }

    public static function getDescarregoQuery($consultar_processados, $consulta_agrupados, $has_area = false, $has_palpite = false, $has_modabreviacao = false)
    {
        $proc_val = $consultar_processados ? "'S'" : "'N'";

        $union_queries = [];
        for ($i = 1; $i <= 10; $i++) {
            $pad = str_pad($i, 2, '0', STR_PAD_LEFT);
            $suffix = $consulta_agrupados ? " PP" : " {$i}P";
            $col_name = $consulta_agrupados ? "jogou_colocacao_PP" : "jogou_colocacao_{$pad}";

            $union_queries[] = "
                SELECT
                    x.data_sorteio,
                    TRIM(x.mod_abreviacao) || ' ' || x.palpite || '{$suffix}' AS jogou,
                    x.limite_descarga,
                    SUM(x.valor_palpite) - x.limite_descarga AS soma_apostado,
                    x.mod_abreviacao,
                    x.palpite,
                    '{$col_name}' AS colocacao,
                    x.extracao,
                    x.situacao,
                    MAX(x.nome) AS nome,
                    MAX(x.data_hora) AS data_hora
                FROM CONSULTA_PALPITES x
                WHERE x.jogou_colocacao_{$pad} = 'S'
                  AND x.processado_colocacao_{$pad} = {$proc_val}
                  AND x.limite_descarga <> 0
                GROUP BY x.data_sorteio, jogou, x.limite_descarga, x.mod_abreviacao, x.palpite, x.extracao, x.situacao
                HAVING SUM(x.valor_palpite) > x.limite_descarga
            ";
        }

        $where_area = $has_area ? " AND mj.area_id = :area " : "";
        $where_palp = $has_palpite ? " AND mjsp.palpite = :palpite " : "";
        $where_mod  = $has_modabreviacao ? " AND ij.abreviacao = :modabreviacao " : "";

        $sql = "
            WITH CONSULTA_PALPITES AS (
                SELECT DISTINCT ON (mjsp.jb_palpites_id)
                    ms.data_sorteio,
                    ms.extracao_id AS extracao,
                    ij.abreviacao AS mod_abreviacao,
                    mjsp.jb_palpites_id,
                    mjsp.palpite,
                    COALESCE(cfgdes.limite_descarga, cm.limite_descarga, 0) AS limite_descarga,
                    mjsp.valor_palpite,
                    djsp.nome,
                    djsp.data_hora,
                    mjsp.jogou_colocacao_01, mjsp.jogou_colocacao_02, mjsp.jogou_colocacao_03, mjsp.jogou_colocacao_04, mjsp.jogou_colocacao_05,
                    mjsp.jogou_colocacao_06, mjsp.jogou_colocacao_07, mjsp.jogou_colocacao_08, mjsp.jogou_colocacao_09, mjsp.jogou_colocacao_10,
                    mjsp.processado_colocacao_01, mjsp.processado_colocacao_02, mjsp.processado_colocacao_03, mjsp.processado_colocacao_04,
                    mjsp.processado_colocacao_05, mjsp.processado_colocacao_06, mjsp.processado_colocacao_07, mjsp.processado_colocacao_08,
                    mjsp.processado_colocacao_09, mjsp.processado_colocacao_10,
                    ms.situacao
                FROM mov_jb_sort_palpite mjsp
                INNER JOIN cad_modalidade cm ON cm.modalidade_id = mjsp.modalidade_id
                INNER JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id
                INNER JOIN mov_sorteio ms ON ms.sorteio_id = mjsp.sorteio_id
                INNER JOIN mov_jb mj ON mj.jb_id = mjsp.jb_id AND mj.cancelado = 'N'
                LEFT JOIN cfg_extracao_descarga cfgdes ON cfgdes.modalidade_id = cm.modalidade_id AND cfgdes.extracao_id = :extracao
                LEFT JOIN data_jb_sort_palpite djsp ON djsp.jb_palpites_id = mjsp.jb_palpites_id
                WHERE ms.data_sorteio = :dataSorteio AND ms.extracao_id = :extracao
                {$where_area}
                {$where_palp}
                {$where_mod}
            )
            SELECT
                w.data_sorteio,
                w.jogou,
                SUM(w.soma_apostado) AS apostado,
                w.mod_abreviacao,
                w.palpite,
                w.colocacao,
                w.extracao,
                w.situacao,
                MAX(w.nome) AS nome,
                MAX(w.data_hora) AS data_hora
            FROM (
                " . implode(" UNION ALL ", $union_queries) . "
            ) w
            GROUP BY w.data_sorteio, w.jogou, w.mod_abreviacao, w.palpite, w.extracao, w.situacao, w.colocacao
            ORDER BY apostado DESC, jogou
        ";

        return $sql;
    }

    public function show()
    {
        if (!$this->loaded && (!isset($_GET['method']) || !in_array($_GET['method'], [
            'onSearch', 'onClear', 'onReload'
        ]))) {
            $this->onReload();
        }
        parent::show();
    }
}
