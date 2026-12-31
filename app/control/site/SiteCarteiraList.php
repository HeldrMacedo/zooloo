<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Dialog\TInputDialog;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;
use Adianti\Wrapper\BootstrapDatagridWrapper;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Site › Carteira: saques a pagar e depósitos a estornar. O Pix do saque sai do banco e o estorno, do aplicativo da
 * InfinitePay; aqui só se registra. As regras e a permissão ficam em `Saque` e `Deposito`.
 */
class SiteCarteiraList extends TPage
{
    private const FILAS = [
        'saques' => 'Saques a pagar',
        'saques_pagos' => 'Saques pagos',
        'saques_recusados' => 'Saques recusados ou devolvidos',
        'saques_todos' => 'Todos os saques',
        'estornos' => 'Depósitos a estornar',
        'pendentes' => 'Depósitos sem confirmação',
        'depositos' => 'Depósitos creditados',
        'estornados' => 'Depósitos estornados',
        'depositos_todos' => 'Todos os depósitos',
    ];

    private const SITUACOES = [
        'saques' => ['solicitado', 'pagando'], 'saques_pagos' => ['pago'], 'saques_recusados' => ['recusado', 'devolvido'],
        'estornos' => ['estornar'], 'pendentes' => ['conferir'], 'depositos' => ['creditado'], 'estornados' => ['estornado'],
        'saques_todos' => ['solicitado', 'pagando', 'pago', 'recusado', 'devolvido'], 'depositos_todos' => ['conferir', 'estornar', 'creditado', 'estornado'],
    ];

    /** Ação: rótulo, ícone, situações em que aparece, orientação e campo pedido. */
    private const ACOES = [
        'assumir' => ['Assumir pagamento', 'fas:hand-paper blue', ['solicitado'], 'O saque fica com você e ninguém mais o paga. Depois, faça o Pix no banco e confira se o titular da chave é a pessoa.', null],
        'pagar' => ['Registrar Pix feito', 'fas:check green', ['pagando'], 'Só depois de fazer o Pix no banco. Esta ação não envia dinheiro.', 'Identificador do comprovante:'],
        'soltar' => ['Devolver à fila', 'fas:undo orange', ['pagando'], 'Só se o Pix não foi feito. Confira no extrato do banco.', null],
        'recusar' => ['Recusar saque', 'fas:ban red', ['solicitado', 'pagando'], 'O valor volta ao saldo. Só se o Pix não foi feito. A pessoa vê o motivo.', 'Motivo:'],
        'devolver' => ['Registrar Pix devolvido', 'fas:reply orange', ['pago'], 'Só se o Pix voltou para a conta. O valor volta ao saldo e a pessoa vê o motivo.', 'Motivo:'],
        'pedir_estorno' => ['Abrir estorno', 'fas:undo orange', ['creditado'], 'Separa o valor do saldo enquanto o estorno é feito. O que já foi gasto aparece como falta.', 'Motivo:'],
        'estornar' => ['Registrar estorno feito', 'fas:check green', ['estornar'], 'Só depois de estornar no aplicativo da InfinitePay. Esta ação não devolve dinheiro.', null],
        'cancelar_estorno' => ['Cancelar estorno', 'fas:ban red', ['estornar'], 'Só se o estorno não foi feito. O valor separado volta ao saldo.', null],
    ];

    protected $form;
    protected $datagrid;
    protected $pageNavigation;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();

        $this->form = new BootstrapFormBuilder('form_site_carteira');
        $this->form->setFormTitle('Carteira do site');
        $fila = new TCombo('fila');
        $fila->addItems(self::FILAS);
        $fila->setDefaultOption(false);
        $fila->setSize('100%');
        $fila->setValue(self::fila());
        $busca = new TEntry('busca');
        $busca->setSize('100%');
        $busca->setValue((string) TSession::getValue(__CLASS__ . '_busca'));
        $busca->placeholder = 'Nome, conta, referência ou #pedido';
        $this->form->addFields([new TLabel('Mostrar:')], [$fila], [new TLabel('Buscar:')], [$busca]);
        $this->form->addAction('Buscar', new TAction([$this, 'onSearch']), 'fa:search blue');

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->style = 'width: 100%';
        $colunas = [
            'id' => 'Pedido', 'criado_em' => 'Pedido em', 'pessoa' => 'Pessoa', 'valor' => 'Valor', 'destino' => 'Chave Pix ou pagamento',
            'rotulo' => 'Situação', 'prazo' => 'Pagar até', 'detalhe' => 'Detalhe', 'operador' => 'Operador',
        ];
        foreach ($colunas as $campo => $rotulo) {
            $this->datagrid->addColumn(new TDataGridColumn($campo, $rotulo, 'left'));
        }
        $master = EscopoAcesso::perfil() === EscopoAcesso::MASTER;
        foreach (self::ACOES as $nome => [$rotulo, $icone, $situacoes]) {
            $acao = new TDataGridAction([$this, 'onAbrir'], ['acao' => $nome]);
            $acao->setLabel($rotulo);
            $acao->setImage($icone);
            $acao->setField('registro');
            $acao->setDisplayCondition(fn ($l) => in_array($l->situacao, $situacoes, true)
                && ($nome !== 'pagar' || (int) $l->operador_id === (int) TSession::getValue('userid'))
                && (!in_array($nome, ['soltar', 'recusar'], true) || $l->situacao !== 'pagando' || $master || (int) $l->operador_id === (int) TSession::getValue('userid'))
                && ($nome !== 'cancelar_estorno' || $l->creditado));
            $this->datagrid->addAction($acao);
        }
        $this->datagrid->createModel();
        $this->pageNavigation = RelatorioPaginacaoHelper::createPageNavigation($this, 'onReload', $this->datagrid->getWidth());

        $panel = new TPanelGroup();
        $panel->add($this->datagrid)->style = 'overflow-x:auto';
        $panel->addFooter($this->pageNavigation);

        $container = TelaSite::moldura(__CLASS__);
        $container->add($this->form);
        $container->add($panel);
        parent::add($container);
    }

    public function onSearch($param)
    {
        $dados = $this->form->getData();
        TSession::setValue(__CLASS__ . '_fila', $dados->fila);
        TSession::setValue(__CLASS__ . '_busca', trim((string) $dados->busca));
        $this->form->setData((object) ['fila' => self::fila(), 'busca' => TSession::getValue(__CLASS__ . '_busca')]);
        $this->onReload(RelatorioPaginacaoHelper::FIRST_PAGE_PARAMS);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $pag = RelatorioPaginacaoHelper::resolveParams($param);
            $fila = self::fila();
            [$onde, $parametros] = self::filtro($fila);
            [$r, $dias] = SiteBanco::transacao(fn (PDO $c) => [
                RelatorioPaginacaoHelper::fetchPaginated($c, self::sql($fila, $onde), $parametros, $pag['limit'], $pag['offset']),
                Carteira::parametro($c, 'saque_prazo_dias'),
            ]);
            $linhas = array_map(fn ($l) => (object) $l, $r['rows']);
            $nomes = self::operadores(array_unique(array_filter(array_map(fn ($l) => (int) $l->operador_id, $linhas))));
            $this->datagrid->clear();
            foreach ($linhas as $l) {
                $this->datagrid->addItem(self::apresentar($l, $dias, $nomes));
            }
            RelatorioPaginacaoHelper::applyPageNavigation($this->pageNavigation, $r['total'], $pag['param'], $pag['limit']);
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    /** Toda ação passa por este diálogo: mexe em dinheiro e pede confirmação. */
    public static function onAbrir($param)
    {
        try {
            OperadorSite::exigir();
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
            return;
        }
        $nome = (string) ($param['acao'] ?? '');
        if (!isset(self::ACOES[$nome])) {
            return;
        }
        [$rotulo, , , $orientacao, $campo] = self::ACOES[$nome];
        $form = new BootstrapFormBuilder('form_site_carteira_acao');
        $ocultos = [];
        foreach (['acao' => $nome, 'registro' => (int) ($param['registro'] ?? 0), 'token' => OperadorSite::token()] as $chave => $valor) {
            $ocultos[] = $oculto = new THidden($chave);
            $oculto->setValue($valor);
        }
        $form->addFields($ocultos);
        $form->addContent([new TLabel($orientacao)]);
        if ($campo !== null) {
            $texto = new TEntry('texto');
            $texto->setSize('100%');
            $texto->setMaxLength($nome === 'pagar' ? 100 : 300);
            $form->addFields([new TLabel($campo)], [$texto]);
        }
        $form->addAction($rotulo, new TAction([__CLASS__, 'onConfirmar']), self::ACOES[$nome][1]);
        new TInputDialog($rotulo, $form);
    }

    public static function onConfirmar($param)
    {
        try {
            OperadorSite::exigir();
            OperadorSite::exigirFormulario($param);
            $id = (int) ($param['registro'] ?? 0);
            $texto = (string) ($param['texto'] ?? '');
            match ($param['acao'] ?? '') {
                'assumir' => Saque::assumir($id),
                'pagar' => Saque::pagar($id, $texto),
                'soltar' => Saque::soltar($id),
                'recusar' => Saque::recusar($id, $texto),
                'devolver' => Saque::devolver($id, $texto),
                'pedir_estorno' => Deposito::pedirEstorno($id, $texto),
                'estornar' => Deposito::confirmarEstorno($id),
                'cancelar_estorno' => Deposito::cancelarEstorno($id),
                default => throw new BusinessException('Ação inválida.'),
            };
            new TMessage('info', 'Registrado.', new TAction([__CLASS__, 'onReload']));
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function show()
    {
        if (!$this->loaded && !in_array($_GET['method'] ?? '', ['onReload', 'onSearch'], true)) {
            $this->onReload();
        }
        parent::show();
    }

    private static function fila(): string
    {
        $fila = TSession::getValue(__CLASS__ . '_fila');
        return is_string($fila) && isset(self::FILAS[$fila]) ? $fila : 'saques';
    }

    /** @return array{string, array<string, string>} condição e parâmetros da busca */
    private static function filtro(string $fila): array
    {
        $busca = (string) TSession::getValue(__CLASS__ . '_busca');
        if ($busca === '') {
            return ['', []];
        }
        $saque = str_starts_with($fila, 'saques');
        if (preg_match('/^#\d{1,18}$/D', $busca)) {
            return [' AND ' . ($saque ? 's.saque_id' : 'd.deposito_id') . ' = CAST(:busca AS bigint)', ['busca' => substr($busca, 1)]];
        }
        $referencia = $saque ? 's.comprovante' : 'd.order_nsu = :busca OR p.transaction_nsu';
        return [" AND (strpos(lower(u.login), lower(:busca)) > 0 OR strpos(lower(u.nome), lower(:busca)) > 0 OR u.usuario_id::text = :busca OR {$referencia} = :busca)", ['busca' => $busca]];
    }

    /** Fila de trabalho: o mais antigo primeiro. Histórico: o mais novo. */
    private static function sql(string $fila, string $onde): string
    {
        $em = "('" . implode("', '", self::SITUACOES[$fila]) . "')";
        $ordem = in_array($fila, ['saques', 'estornos'], true) ? 'ASC' : 'DESC';
        return str_starts_with($fila, 'saques')
            ? "SELECT s.saque_id AS registro, s.saque_id AS id, s.criado_em, u.nome, u.login, s.valor_centavos, s.tipo_chave, s.chave_pix, s.situacao,
                      s.operador_id, s.comprovante, s.motivo,
                      EXISTS (SELECT 1 FROM deposito_pagamento p JOIN deposito d ON d.deposito_id = p.deposito_id
                               WHERE d.usuario_id = s.usuario_id AND p.situacao = 'estornar' AND p.lancamento_id IS NOT NULL AND p.retido_centavos < d.valor_centavos) AS descoberto
                 FROM saque s JOIN usuario u ON u.usuario_id = s.usuario_id WHERE s.situacao IN {$em}{$onde} ORDER BY s.saque_id {$ordem}"
            : "SELECT COALESCE(p.pagamento_id, 0) AS registro, d.deposito_id AS id, d.criado_em, u.nome, u.login, d.valor_centavos, p.metodo, p.transaction_nsu, d.order_nsu,
                      COALESCE(p.situacao, 'conferir') AS situacao,
                      p.operador_id, p.pago_centavos, p.retido_centavos, p.motivo, p.lancamento_id IS NOT NULL AS creditado
                 FROM deposito d LEFT JOIN deposito_pagamento p ON p.deposito_id = d.deposito_id JOIN usuario u ON u.usuario_id = d.usuario_id
                WHERE COALESCE(p.situacao, 'conferir') IN {$em}{$onde} ORDER BY d.deposito_id {$ordem}, p.pagamento_id {$ordem}";
    }

    /** @param array<int, string> $nomes */
    private static function apresentar(object $l, int $dias, array $nomes): object
    {
        $saque = isset($l->tipo_chave);
        $detalhe = [$l->motivo];
        if ($saque) {
            $detalhe[] = $l->comprovante === null ? null : "Comprovante {$l->comprovante}";
            if ($l->descoberto && in_array($l->situacao, self::SITUACOES['saques'], true)) {
                $detalhe[] = 'Estorno em aberto sem saldo: não faça o Pix';
            }
            // Inteira só para quem assumiu e vai pagar.
            $minha = $l->situacao === 'pagando' && (int) $l->operador_id === (int) TSession::getValue('userid');
            $prazo = Saque::prazo($l->criado_em, $dias);
            $l->prazo = in_array($l->situacao, self::SITUACOES['saques'], true) ? $prazo->format('d/m/Y') . ($prazo < new DateTimeImmutable() ? ' (vencido)' : '') : '';
            $l->destino = ['cpf' => 'CPF', 'email' => 'E-mail', 'telefone' => 'Telefone'][$l->tipo_chave] . ': ' . ($minha && $l->chave_pix !== null ? $l->chave_pix : Saque::mascarar($l->tipo_chave, $l->chave_pix));
        } else {
            $falta = $l->valor_centavos - $l->retido_centavos;
            if ($l->pago_centavos !== null && (int) $l->pago_centavos !== (int) $l->valor_centavos) {
                $detalhe[] = 'Pago ' . Carteira::reais((int) $l->pago_centavos);
            }
            if ($l->creditado && $l->situacao !== 'creditado' && $falta > 0) {
                $detalhe[] = 'Falta no saldo: ' . Carteira::reais((int) $falta);
            }
            $l->prazo = '';
            $l->destino = (['pix' => 'Pix', 'credit_card' => 'Cartão'][$l->metodo] ?? (string) $l->metodo) . ' ' . ($l->transaction_nsu ?? "pedido {$l->order_nsu}");
        }
        $l->rotulo = [
            'solicitado' => 'Aguardando', 'pagando' => 'Assumido', 'pago' => 'Pago', 'recusado' => 'Recusado', 'devolvido' => 'Devolvido',
            'conferir' => 'Sem confirmação', 'estornar' => 'A estornar', 'creditado' => 'Creditado', 'estornado' => 'Estornado',
        ][$l->situacao];
        $l->valor = Carteira::reais((int) $l->valor_centavos);
        $l->criado_em = (new DateTimeImmutable($l->criado_em))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i');
        $l->pessoa = "{$l->nome} ({$l->login})"; // o datagrid escapa cada célula
        $l->detalhe = implode('. ', array_filter($detalhe));
        $l->operador = $nomes[(int) $l->operador_id] ?? '';
        return $l;
    }

    /**
     * O papel do site não lê os usuários do painel: os nomes vêm da outra conexão.
     *
     * @param array<int> $ids
     * @return array<int, string>
     */
    private static function operadores(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            TTransaction::open('permission');
            $nomes = TTransaction::get()->query('SELECT id, name FROM system_users WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_KEY_PAIR);
            TTransaction::close();
            return $nomes;
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }
}
