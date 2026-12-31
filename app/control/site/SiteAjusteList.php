<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Registry\TSession;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TLabel;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Site › Ajustes de saldo: o pedido nasce na tela da pessoa e outro operador decide aqui (`AjusteSaldo`). */
class SiteAjusteList extends TPage
{
    use DialogoOperador;

    private const VOLTA = 'onReload';
    private const SITUACOES = ['pedido' => 'Esperando aprovação', 'aprovado' => 'Aprovados', 'recusado' => 'Recusados'];
    private const ACOES = [
        'aprovar' => ['Aprovar', 'fas:check green', 'O valor entra ou sai do saldo da pessoa agora. Confira a evidência antes. Quem pediu não aprova.', []],
        'recusar' => ['Recusar', 'fas:ban red', 'O saldo não muda.', ['motivo' => 'Motivo:']],
    ];

    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->form = new BootstrapFormBuilder('form_site_ajuste');
        $this->form->setFormTitle('Ajustes de saldo do site');
        $situacao = new TCombo('situacao');
        $situacao->addItems(self::SITUACOES);
        $situacao->setDefaultOption(false);
        $situacao->setSize('100%');
        $situacao->setValue(self::situacao());
        $this->form->addFields([new TLabel('Mostrar:')], [$situacao], [], []);
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');

        $this->datagrid = TelaSite::grade(['id' => 'Ajuste', 'pedido_em' => 'Pedido em', 'pessoa' => 'Pessoa', 'valor' => 'Valor', 'motivo' => 'Motivo',
            'evidencia' => 'Evidência', 'pediu' => 'Pediu', 'decidiu' => 'Decidiu']);
        foreach (self::ACOES as $nome => [$rotulo, $icone]) {
            $acao = new TDataGridAction([$this, 'onAbrir'], ['acao' => $nome]);
            $acao->setLabel($rotulo);
            $acao->setImage($icone);
            $acao->setField('id');
            $acao->setDisplayCondition(fn ($l) => $l->situacao === 'pedido' && ($nome !== 'aprovar' || (int) $l->pedido_por !== (int) TSession::getValue('userid')));
            $this->datagrid->addAction($acao);
        }
        $this->datagrid->createModel();
        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        $quadro = new TPanelGroup();
        $quadro->add($this->datagrid)->style = 'overflow-x:auto';
        $quadro->addFooter($this->pageNavigation);
        $caixa = TelaSite::moldura(__CLASS__);
        $caixa->add($this->form);
        $caixa->add($quadro);
        parent::add($caixa);
    }

    public function onSearch($param)
    {
        TSession::setValue(__CLASS__ . '_situacao', $this->form->getData()->situacao);
        $this->form->setData((object) ['situacao' => self::situacao()]);
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $pag = RelatorioPaginacaoHelper::resolveParams($param);
            $situacao = self::situacao();
            $r = SiteBanco::painel(fn (PDO $c) => RelatorioPaginacaoHelper::fetchPaginated(
                $c,
                "SELECT a.ajuste_id AS id, a.pedido_em, u.nome || ' (' || u.login || ')' AS pessoa, a.valor_centavos, a.motivo, a.evidencia, a.situacao, a.pedido_por,
                        p.name AS pediu, d.name AS decidiu
                   FROM ajuste a JOIN usuario u USING (usuario_id) LEFT JOIN public.system_users p ON p.id = a.pedido_por LEFT JOIN public.system_users d ON d.id = a.decidido_por
                  WHERE a.situacao = :situacao ORDER BY a.ajuste_id " . ($situacao === 'pedido' ? 'ASC' : 'DESC'),
                ['situacao' => $situacao],
                $pag['limit'],
                $pag['offset']
            ));
            $this->datagrid->clear();
            foreach ($r['rows'] as $l) {
                $l = (object) $l;
                $l->pedido_em = TelaSite::hora($l->pedido_em);
                $l->valor = Carteira::reais((int) $l->valor_centavos);
                $this->datagrid->addItem($l);
            }
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $r['total'], $pag['param'], $pag['limit']);
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function show()
    {
        if (!$this->loaded) {
            $this->onReload();
        }
        parent::show();
    }

    private static function executar(string $acao, int $id, array $param): void
    {
        $acao === 'aprovar' ? AjusteSaldo::aprovar($id) : AjusteSaldo::recusar($id, (string) ($param['motivo'] ?? ''));
    }

    private static function situacao(): string
    {
        $situacao = TSession::getValue(__CLASS__ . '_situacao');
        return is_string($situacao) && isset(self::SITUACOES[$situacao]) ? $situacao : 'pedido';
    }
}
