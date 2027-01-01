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

/** Site › Comunidade: fila de denúncias, contas sinalizadas e busca de perfil. As ações ficam em `SitePalpiteiroView`. */
class SiteComunidadeList extends TPage
{
    private const MOSTRAR = ['denunciados' => 'Com denúncia aberta', 'iguais' => 'Contas com palpites iguais', 'bloqueados' => 'Bloqueados', 'todos' => 'Todos'];
    private const FILTROS = [
        'denunciados' => 'EXISTS (SELECT 1 FROM denuncia d WHERE d.alvo_id = q.usuario_id AND d.resolvida_em IS NULL)',
        // Mesmo endereço e mesmo palpite para o mesmo sorteio. Só sinaliza: quem mora junto também cai aqui.
        'iguais' => "EXISTS (SELECT 1 FROM palpite p JOIN palpite o ON o.sorteio_id = p.sorteio_id AND o.assinatura = p.assinatura AND o.endereco = p.endereco
                        AND o.usuario_id <> p.usuario_id AND o.excluido_em IS NULL
                      WHERE p.usuario_id = q.usuario_id AND p.excluido_em IS NULL AND p.criado_em > now() - interval '30 days')",
        'bloqueados' => 'q.bloqueado_em IS NOT NULL',
        'todos' => 'true',
    ];

    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->form = new BootstrapFormBuilder('form_site_comunidade');
        $this->form->setFormTitle('Comunidade do site');
        $mostrar = new TCombo('mostrar');
        $mostrar->addItems(self::MOSTRAR);
        $mostrar->setDefaultOption(false);
        $mostrar->setSize('100%');
        $busca = new TEntry('busca');
        $busca->setMaxLength(20);
        $busca->setSize('100%');
        $this->form->addFields([new TLabel('Mostrar:')], [$mostrar], [new TLabel('Nome de palpiteiro:')], [$busca]);
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');
        $this->form->setData((object) self::filtro());

        $this->datagrid = TelaSite::grade(['nome' => 'Palpiteiro', 'pessoa' => 'Pessoa', 'palpites' => 'Palpites', 'denuncias' => 'Denúncias abertas', 'criado_em' => 'Desde', 'situacao' => 'Situação']);
        $ver = new TDataGridAction(['SitePalpiteiroView', 'onVer']);
        $ver->setLabel('Abrir');
        $ver->setImage('far:user blue');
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
        TSession::setValue(__CLASS__ . '_filtro', ['mostrar' => $dados->mostrar, 'busca' => $dados->busca]);
        $this->form->setData((object) self::filtro());
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $pag = RelatorioPaginacaoHelper::resolveParams($param);
            ['mostrar' => $mostrar, 'busca' => $busca] = self::filtro();
            $r = SiteBanco::painel(fn (PDO $c) => RelatorioPaginacaoHelper::fetchPaginated(
                $c,
                "SELECT q.usuario_id AS id, q.nome, u.nome || ' (' || u.login || ')' AS pessoa, q.criado_em, q.bloqueado_em,
                        (SELECT count(*) FROM palpite p WHERE p.usuario_id = q.usuario_id AND p.excluido_em IS NULL) AS palpites,
                        (SELECT count(*) FROM denuncia d WHERE d.alvo_id = q.usuario_id AND d.resolvida_em IS NULL) AS denuncias
                   FROM palpiteiro q JOIN usuario u USING (usuario_id)
                  WHERE " . self::FILTROS[$mostrar] . " AND strpos(lower(q.nome), lower(:busca)) > 0 ORDER BY denuncias DESC, q.usuario_id DESC",
                ['busca' => $busca],
                $pag['limit'],
                $pag['offset']
            ));
            $this->datagrid->clear();
            foreach ($r['rows'] as $l) {
                $l = (object) $l;
                $l->criado_em = TelaSite::hora($l->criado_em);
                $l->situacao = $l->bloqueado_em === null ? 'Ativo' : 'Bloqueado';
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

    /** @return array{mostrar: string, busca: string} */
    private static function filtro(): array
    {
        $f = (array) TSession::getValue(__CLASS__ . '_filtro');
        $mostrar = $f['mostrar'] ?? null;
        return [
            'mostrar' => is_string($mostrar) && isset(self::MOSTRAR[$mostrar]) ? $mostrar : 'denunciados',
            'busca' => is_string($f['busca'] ?? null) ? trim($f['busca']) : '',
        ];
    }
}
