<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Registry\TSession;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TLabel;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Site › Usuários: busca de quem joga pelo site. E-mail e telefone sempre mascarados. */
class SiteUsuarioList extends TPage
{
    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->form = new BootstrapFormBuilder('form_site_usuario');
        $this->form->setFormTitle('Usuários do site');
        $busca = new TEntry('busca');
        $busca->setSize('100%');
        $busca->placeholder = 'Usuário, nome, número da conta, e-mail ou telefone completos';
        $situacao = new TCombo('situacao');
        $situacao->addItems(PessoaSite::SITUACOES);
        $situacao->setDefaultOption('Todas');
        $situacao->setSize('100%');
        $this->form->addFields([new TLabel('Buscar:')], [$busca], [new TLabel('Situação:')], [$situacao]);
        $this->form->setData((object) self::filtro());
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');

        $this->datagrid = TelaSite::grade(['id' => 'Conta', 'login' => 'Usuário', 'nome' => 'Nome', 'email' => 'E-mail', 'telefone' => 'Telefone',
            'situacao' => 'Situação', 'criado_em' => 'Criada em', 'saldo' => 'Saldo']);
        $ver = new TDataGridAction(['SiteUsuarioView', 'onVer']);
        $ver->setLabel('Abrir');
        $ver->setImage('far:eye blue');
        $ver->setField('id');
        $this->datagrid->addAction($ver);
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
        $dados = $this->form->getData();
        TSession::setValue(__CLASS__ . '_filtro', ['busca' => (string) $dados->busca, 'situacao' => (string) $dados->situacao]);
        $this->form->setData($dados);
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $pag = RelatorioPaginacaoHelper::resolveParams($param);
            ['busca' => $busca, 'situacao' => $situacao] = self::filtro();
            [$onde, $parametros] = PessoaSite::filtro($busca);
            $sql = 'SELECT * FROM (SELECT u.usuario_id AS id, u.login, u.nome, u.email, u.telefone, u.criado_em, ' . PessoaSite::SITUACAO_SQL . " AS situacao,
                           COALESCE(c.disponivel_centavos + c.reservado_centavos, 0) AS saldo
                      FROM usuario u LEFT JOIN carteira c USING (usuario_id) WHERE {$onde}) p";
            if (isset(PessoaSite::SITUACOES[$situacao])) {
                $sql .= ' WHERE situacao = :situacao';
                $parametros['situacao'] = $situacao;
            }
            $r = SiteBanco::painel(fn (PDO $c) => RelatorioPaginacaoHelper::fetchPaginated($c, "{$sql} ORDER BY id DESC", $parametros, $pag['limit'], $pag['offset']));
            $this->datagrid->clear();
            foreach ($r['rows'] as $l) {
                $l = (object) $l;
                $l->email = $l->situacao === 'excluida' ? '' : SiteConta::mascararEmail($l->email);
                $l->telefone = PessoaSite::mascararTelefone($l->telefone);
                $l->criado_em = TelaSite::hora($l->criado_em);
                $l->situacao = PessoaSite::SITUACOES[$l->situacao];
                $l->saldo = Carteira::reais((int) $l->saldo);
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

    /** @return array{busca: string, situacao: string} */
    private static function filtro(): array
    {
        $filtro = TSession::getValue(__CLASS__ . '_filtro');
        return is_array($filtro) ? $filtro : ['busca' => '', 'situacao' => ''];
    }
}
