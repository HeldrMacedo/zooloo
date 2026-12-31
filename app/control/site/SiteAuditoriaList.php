<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Registry\TSession;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TLabel;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Site › Auditoria: o que cada operador fez, com valor antigo, novo e motivo. Só leitura. */
class SiteAuditoriaList extends TPage
{
    private const FILTRO = ['pessoa' => '', 'evento' => '', 'de' => '', 'ate' => ''];

    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->form = new BootstrapFormBuilder('form_site_auditoria');
        $this->form->setFormTitle('Auditoria do site');
        $pessoa = new TEntry('pessoa');
        $pessoa->placeholder = 'Usuário ou número da conta';
        $evento = new TCombo('evento');
        $evento->addItems(OperadorSite::EVENTOS);
        $evento->setDefaultOption('Todas');
        [$de, $ate] = [new TDate('de'), new TDate('ate')];
        foreach ([$de, $ate] as $data) {
            $data->setMask('dd/mm/yyyy');
        }
        foreach ([$pessoa, $evento, $de, $ate] as $campo) {
            $campo->setSize('100%');
        }
        $this->form->addFields([new TLabel('Pessoa:')], [$pessoa], [new TLabel('Ação:')], [$evento]);
        $this->form->addFields([new TLabel('De:')], [$de], [new TLabel('Até:')], [$ate]);
        $this->form->setData((object) self::filtro());
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');

        $this->datagrid = TelaSite::grade(['criado_em' => 'Quando', 'operador' => 'Operador', 'evento' => 'Ação', 'pessoa' => 'Pessoa', 'alvo' => 'Em quê',
            'antes' => 'Antes', 'depois' => 'Depois', 'motivo' => 'Motivo']);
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
        $dados = array_map('strval', array_intersect_key((array) $this->form->getData(), self::FILTRO)) + self::FILTRO;
        TSession::setValue(__CLASS__ . '_filtro', $dados);
        $this->form->setData((object) $dados);
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $pag = RelatorioPaginacaoHelper::resolveParams($param);
            [$onde, $parametros] = self::condicoes(self::filtro());
            $r = SiteBanco::painel(fn (PDO $c) => RelatorioPaginacaoHelper::fetchPaginated(
                $c,
                "SELECT a.criado_em, COALESCE(o.name, a.operador_id::text) AS operador, a.evento, u.login AS pessoa, a.alvo, a.antes, a.depois, a.motivo
                   FROM auditoria_operador a LEFT JOIN usuario u USING (usuario_id) LEFT JOIN public.system_users o ON o.id = a.operador_id
                  WHERE {$onde} ORDER BY a.registro_id DESC",
                $parametros,
                $pag['limit'],
                $pag['offset']
            ));
            $this->datagrid->clear();
            foreach ($r['rows'] as $l) {
                $l = (object) $l;
                $l->criado_em = TelaSite::hora($l->criado_em);
                $l->evento = OperadorSite::EVENTOS[$l->evento] ?? $l->evento;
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

    /** @return array<string, string> */
    private static function filtro(): array
    {
        $filtro = TSession::getValue(__CLASS__ . '_filtro');
        return (is_array($filtro) ? $filtro : []) + self::FILTRO;
    }

    /**
     * @param array<string, string> $f
     * @return array{string, array<string, string>}
     */
    private static function condicoes(array $f): array
    {
        $onde = ['true'];
        $parametros = [];
        if (trim($f['pessoa']) !== '') {
            $onde[] = '(lower(u.login) = lower(:pessoa) OR a.usuario_id::text = :pessoa)';
            $parametros['pessoa'] = trim($f['pessoa']);
        }
        if (isset(OperadorSite::EVENTOS[$f['evento']])) {
            $onde[] = 'a.evento = :evento';
            $parametros['evento'] = $f['evento'];
        }
        foreach (['de' => ['>=', 0], 'ate' => ['<', 1]] as $campo => [$sinal, $mais]) {
            if ($f[$campo] === '') {
                continue;
            }
            $dia = DateTimeImmutable::createFromFormat('!d/m/Y', $f[$campo]);
            if ($dia === false || $dia->format('d/m/Y') !== $f[$campo]) {
                throw new BusinessException('Informe um período válido.');
            }
            $onde[] = "a.criado_em {$sinal} (:{$campo}::date + {$mais})::timestamp AT TIME ZONE 'America/Sao_Paulo'";
            $parametros[$campo] = $dia->format('Y-m-d');
        }
        return [implode(' AND ', $onde), $parametros];
    }
}
