<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Core\AdiantiCoreApplication;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Dialog\TQuestion;
use Adianti\Widget\Form\TDateTime;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TText;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Configurações › Avisos ao vendedor (`Circular`): Master e Administrador. */
class CircularList extends TPage
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_circular');
        $this->form->setFormTitle('Aviso ao vendedor');

        $circular_id = new THidden('circular_id');
        $titulo      = new TEntry('titulo');
        $mensagem    = new TText('mensagem');
        $area_id     = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao');
        $inicio      = new TDateTime('inicio');
        $fim         = new TDateTime('fim');
        $titulo->setMaxLength(100);
        $mensagem->setMaxLength(1000);
        $area_id->setDefaultOption('Todas as áreas');
        // Sem máscara de banco: a conversão do Adianti trocaria 31/02 por 03/03 antes da validação.
        // `forceParse`: o seletor faria a mesma troca no navegador.
        foreach ([$inicio, $fim] as $data) {
            $data->setMask('dd/mm/yyyy hh:ii');
            $data->setOption('forceParse', false);
        }
        foreach ([$titulo, $area_id, $inicio, $fim] as $campo) $campo->setSize('100%');
        $mensagem->setSize('100%', 120);

        $this->form->addFields([$circular_id]);
        $this->form->addFields([new TLabel('Título:')], [$titulo], [new TLabel('Área:')], [$area_id]);
        $this->form->addFields([new TLabel('Mensagem:')], [$mensagem]);
        $this->form->addFields([new TLabel('Início:')], [$inicio], [new TLabel('Fim:')], [$fim]);
        $this->form->addContent([new TLabel('Sem fim, o aviso vale até ser desativado. Depois da primeira leitura, só o fim pode mudar.')]);
        $this->form->addAction('Salvar', new TAction([$this, 'onSave'], ['token' => self::token()]), 'far:save green');
        $this->form->addActionLink('Novo', new TAction([$this, 'onReload']), 'fa:plus blue');

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';
        foreach (['titulo' => 'Título', 'area' => 'Área', 'inicio' => 'Início', 'fim' => 'Fim', 'situacao' => 'Situação', 'leituras' => 'Leituras'] as $campo => $rotulo) {
            $this->datagrid->addColumn(new TDataGridColumn($campo, $rotulo, 'left'));
        }
        foreach ([['onEdit', 'Editar', 'far:edit blue'], ['onAtivar', 'Ativar/Desativar', 'fa:power-off orange'], ['onExcluir', 'Excluir', 'far:trash-alt red']] as [$metodo, $rotulo, $icone]) {
            $acao = new TDataGridAction([$this, $metodo]);
            $acao->setLabel($rotulo);
            $acao->setImage($icone);
            $acao->setFields(['circular_id', 'ativo']);
            $this->datagrid->addAction($acao);
        }
        $this->datagrid->createModel();
        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        $panel = new TPanelGroup('Avisos');
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addFooter($this->pageNavigation);

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $container->add($this->form);
        $container->add($panel);
        parent::add($container);
    }

    public function onSave($param)
    {
        $data = $this->form->getData();
        try {
            self::exigirToken($param['token'] ?? null);
            TTransaction::open('permission');
            Circular::salvar(TTransaction::get(), (array) $data, (int) TSession::getValue('userid'));
            TTransaction::close();
            $this->form->clear();
            $this->onReload(); // a grade foi carregada antes deste método (TPage::show)
        } catch (Exception $e) {
            TTransaction::rollback();
            $this->form->setData($data);
            new TMessage('error', $e->getMessage());
        }
    }

    public function onEdit($param)
    {
        try {
            TTransaction::open('permission');
            $stmt = TTransaction::get()->prepare('SELECT * FROM cad_circular WHERE circular_id = ?');
            $stmt->execute([(int) ($param['circular_id'] ?? 0)]);
            $circular = $stmt->fetchObject();
            TTransaction::close();
            if (!$circular) throw new BusinessException('Aviso não encontrado.');
            foreach (['inicio', 'fim'] as $campo) $circular->$campo = self::data($circular->$campo);
            $this->form->setData($circular);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public static function onAtivar($param)
    {
        $ativar = ($param['ativo'] ?? '') !== 'S';
        self::perguntar($ativar ? 'Ativar este aviso?' : 'Desativar este aviso?', 'onConfirmAtivar', $param, ['ativar' => $ativar ? 'S' : 'N']);
    }

    public static function onConfirmAtivar($param)
    {
        self::aplicar(fn (PDO $conn, int $id) => Circular::ativar($conn, $id, ($param['ativar'] ?? '') === 'S'), $param);
    }

    public static function onExcluir($param)
    {
        self::perguntar('Excluir este aviso?', 'onConfirmExcluir', $param);
    }

    public static function onConfirmExcluir($param)
    {
        self::aplicar(fn (PDO $conn, int $id) => Circular::excluir($conn, $id), $param);
    }

    private static function perguntar(string $pergunta, string $metodo, $param, array $extra = []): void
    {
        $dados = ['circular_id' => (int) ($param['circular_id'] ?? 0), 'token' => self::token()] + $extra;
        new TQuestion($pergunta, new TAction([__CLASS__, $metodo], $dados));
    }

    /** Token por sessão: link ou formulário de outro site não o conhece. */
    private static function token(): string
    {
        if (!TSession::getValue(__CLASS__ . '_token')) TSession::setValue(__CLASS__ . '_token', bin2hex(random_bytes(16)));
        return TSession::getValue(__CLASS__ . '_token');
    }

    private static function exigirToken($token): void
    {
        if (!is_string($token) || !hash_equals(self::token(), $token)) throw new BusinessException('Confirme pela tela de Avisos ao vendedor.');
    }

    private static function data(?string $valor): string
    {
        return $valor ? date('d/m/Y H:i', strtotime($valor)) : '';
    }

    private static function aplicar(callable $fn, $param): void
    {
        try {
            self::exigirToken($param['token'] ?? null);
            TTransaction::open('permission');
            $fn(TTransaction::get(), (int) ($param['circular_id'] ?? 0));
            TTransaction::close();
            AdiantiCoreApplication::loadPage(__CLASS__, 'onReload');
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            $pag = RelatorioPaginacaoHelper::resolveParams($param);
            TTransaction::open('permission');
            $r = RelatorioPaginacaoHelper::fetchPaginated(
                TTransaction::get(),
                'SELECT c.*, a.descricao AS area,
                        (SELECT COUNT(*) FROM mov_circular_leitura l WHERE l.circular_id = c.circular_id) AS leituras
                   FROM cad_circular c
                   LEFT JOIN cad_area a ON a.area_id = c.area_id
                  ORDER BY c.circular_id DESC',
                [],
                $pag['limit'],
                $pag['offset']
            );
            TTransaction::close();

            $this->datagrid->clear();
            foreach ($r['rows'] as $c) {
                $c = (object) $c;
                $c->situacao = Circular::situacao($c);
                $c->area     = $c->area ?? 'Todas';
                $c->inicio   = self::data($c->inicio);
                $c->fim      = self::data($c->fim);
                $this->datagrid->addItem($c);
            }
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $r['total'], $pag['param'], $pag['limit']);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function show()
    {
        if (!$this->loaded) $this->onReload();
        parent::show();
    }
}
