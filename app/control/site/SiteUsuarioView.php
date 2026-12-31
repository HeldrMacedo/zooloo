<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Widget\Base\TElement;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Util\TActionLink;

/** Site › Usuários › uma pessoa: situação, sessões, carteira por referência e as ações sobre a conta. */
class SiteUsuarioView extends TPage
{
    use DialogoOperador;

    private const VOLTA = 'onVer';
    private const ACOES = [
        'bloquear' => ['Bloquear', 'fas:ban red', 'A pessoa sai de todos os aparelhos e não entra mais. Saques pedidos continuam na fila.', ['motivo' => 'Motivo:']],
        'desbloquear' => ['Desbloquear', 'fas:unlock green', 'A pessoa volta a poder entrar.', ['motivo' => 'Motivo:']],
        'encerrar_sessoes' => ['Encerrar sessões', 'fas:sign-out-alt orange', 'A pessoa sai de todos os aparelhos e pode entrar de novo.', ['motivo' => 'Motivo:']],
        'reenviar_codigo' => ['Reenviar código', 'far:envelope blue', 'Envia outro código de confirmação para o e-mail da conta. Ele não aparece aqui.', []],
        'ajustar' => ['Pedir ajuste de saldo', 'fas:balance-scale orange', 'O pedido não movimenta nada: outro operador precisa aprovar em Ajustes de saldo.',
            ['sentido' => 'Sentido:', 'valor' => 'Valor em reais:', 'motivo' => 'Motivo:', 'evidencia' => 'Evidência (chamado, comprovante ou lançamento):']],
    ];

    private const TIPOS = ['deposito' => 'Depósito', 'saque' => 'Saque', 'aposta' => 'Aposta', 'premio' => 'Prêmio', 'estorno' => 'Estorno', 'ajuste' => 'Ajuste'];

    /** Linhas de cada tabela. O histórico completo de dinheiro está na Carteira do site e na conferência. */
    private const LIMITE = 20;

    protected $loaded;

    public function onVer($param)
    {
        if ($this->loaded) {
            return; // pelo endereço, o framework chama de novo ao mostrar
        }
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $id = (int) ($param['id'] ?? 0);
            $d = SiteBanco::painel(fn (PDO $c) => self::ler($c, $id));
            $caixa = TelaSite::moldura('SiteUsuarioList');
            $caixa->add(self::conta($d['conta']));
            $caixa->add(TelaSite::tabela('Sessões abertas', ['aparelho' => 'Aparelho', 'desde' => 'Desde', 'visto' => 'Renovada em'], $d['sessoes']));
            $caixa->add(TelaSite::tabela('Depósitos', ['id' => 'Depósito', 'criado_em' => 'Pedido em', 'valor' => 'Valor', 'situacao' => 'Situação', 'referencia' => 'Referências'], $d['depositos'], self::abrirEstorno()));
            $caixa->add(TelaSite::tabela('Saques', ['id' => 'Saque', 'criado_em' => 'Pedido em', 'valor' => 'Valor', 'destino' => 'Chave Pix', 'situacao' => 'Situação', 'comprovante' => 'Comprovante', 'motivo' => 'Motivo'], $d['saques']));
            $caixa->add(TelaSite::tabela('Lançamentos', ['id' => 'Lançamento', 'criado_em' => 'Data', 'tipo' => 'Tipo', 'valor' => 'Valor', 'chave' => 'Referência'], $d['lancamentos']));
            parent::add($caixa);
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function show()
    {
        if (!$this->loaded) {
            $this->onVer($_GET);
        }
        parent::show();
    }

    private static function executar(string $acao, int $id, array $param): void
    {
        $motivo = (string) ($param['motivo'] ?? '');
        match ($acao) {
            'bloquear' => PessoaSite::bloquear($id, $motivo),
            'desbloquear' => PessoaSite::desbloquear($id, $motivo),
            'encerrar_sessoes' => PessoaSite::encerrarSessoes($id, $motivo),
            'reenviar_codigo' => PessoaSite::reenviarCodigo($id),
            'ajustar' => AjusteSaldo::pedir($id, self::sentido($param) * TelaSite::centavos($param['valor'] ?? null), $motivo, (string) ($param['evidencia'] ?? '')),
        };
    }

    /** @param array<mixed> $param */
    private static function sentido(array $param): int
    {
        return match ($param['sentido'] ?? 'credito') {
            'credito' => 1,
            'debito' => -1,
            default => throw new BusinessException('Escolha se é para creditar ou debitar.'),
        };
    }

    /** @return array<string, mixed> */
    private static function ler(PDO $c, int $id): array
    {
        $conta = SiteBanco::linha(
            $c,
            'SELECT u.usuario_id, u.login, u.nome, u.email, u.telefone, u.criado_em, u.confirmado_em, u.pausado_ate, u.bloqueado_em, ' . PessoaSite::SITUACAO_SQL . ' AS situacao
               FROM usuario u WHERE u.usuario_id = ?',
            [$id]
        ) ?? throw new BusinessException('Conta não encontrada.');
        $todas = fn (string $sql, callable $fn) => array_map($fn, SiteBanco::rodar($c, $sql . ' LIMIT ' . self::LIMITE, [$id])->fetchAll(PDO::FETCH_ASSOC));
        return [
            'conta' => $conta + ['saldo' => Carteira::saldo($c, $id), 'divida' => Carteira::divida($c, $id)],
            'sessoes' => $todas(
                'SELECT t.aparelho, (SELECT min(criado_em) FROM token x WHERE x.familia = t.familia) AS desde, t.criado_em AS visto FROM token t
                  WHERE t.usuario_id = ? AND t.trocado_em IS NULL AND t.revogado_em IS NULL AND t.expira_em > now() ORDER BY t.token_id DESC',
                fn ($l) => ['aparelho' => $l['aparelho'] ?? 'Desconhecido', 'desde' => TelaSite::hora($l['desde']), 'visto' => TelaSite::hora($l['visto'])]
            ),
            'depositos' => $todas(
                'SELECT d.deposito_id AS id, d.criado_em, d.valor_centavos, d.order_nsu, d.expira_em > now() AS vigente, p.pagamento_id, p.situacao, p.transaction_nsu
                   FROM deposito d LEFT JOIN deposito_pagamento p USING (deposito_id) WHERE d.usuario_id = ? ORDER BY d.deposito_id DESC, p.pagamento_id',
                fn ($l) => [
                    'id' => $l['id'], 'registro' => $l['pagamento_id'] ?? 0, 'creditado' => $l['situacao'] === 'creditado',
                    'criado_em' => TelaSite::hora($l['criado_em']), 'valor' => Carteira::reais((int) $l['valor_centavos']),
                    'situacao' => ['conferir' => 'Avisado, falta confirmar', 'creditado' => 'Creditado', 'estornar' => 'A estornar', 'estornado' => 'Estornado'][$l['situacao']] ?? ($l['vigente'] ? 'Sem pagamento' : 'Vencido'),
                    'referencia' => implode(' / ', array_filter([$l['order_nsu'], $l['transaction_nsu']])),
                ]
            ),
            'saques' => $todas(
                'SELECT saque_id AS id, criado_em, valor_centavos, tipo_chave, chave_pix, situacao, comprovante, motivo FROM saque WHERE usuario_id = ? ORDER BY saque_id DESC',
                fn ($l) => [
                    'id' => $l['id'], 'criado_em' => TelaSite::hora($l['criado_em']), 'valor' => Carteira::reais((int) $l['valor_centavos']),
                    'destino' => Saque::mascarar($l['tipo_chave'], $l['chave_pix']), 'situacao' => ucfirst($l['situacao']), 'comprovante' => $l['comprovante'], 'motivo' => $l['motivo'],
                ]
            ),
            'lancamentos' => $todas(
                'SELECT lancamento_id AS id, criado_em, tipo, valor_centavos, chave FROM carteira_lancamento WHERE usuario_id = ? ORDER BY lancamento_id DESC',
                fn ($l) => ['valor' => Carteira::reais((int) $l['valor_centavos']), 'criado_em' => TelaSite::hora($l['criado_em']), 'tipo' => self::TIPOS[$l['tipo']]] + $l
            ),
        ];
    }

    /** O estorno segue na Carteira do site, com o mesmo diálogo. */
    private static function abrirEstorno(): TDataGridAction
    {
        $acao = new TDataGridAction(['SiteCarteiraList', 'onAbrir'], ['acao' => 'pedir_estorno']);
        $acao->setLabel('Abrir estorno');
        $acao->setImage('fas:undo orange');
        $acao->setField('registro');
        $acao->setDisplayCondition(fn ($l) => $l->creditado);
        return $acao;
    }

    /** @param array<string, mixed> $u */
    private static function conta(array $u): TElement
    {
        $linhas = [
            'Conta' => $u['usuario_id'], 'Usuário' => $u['login'], 'Nome' => $u['nome'],
            'E-mail' => $u['situacao'] === 'excluida' ? '' : SiteConta::mascararEmail($u['email']), 'Telefone' => PessoaSite::mascararTelefone($u['telefone']),
            'Situação' => PessoaSite::SITUACOES[$u['situacao']], 'Criada em' => TelaSite::hora($u['criado_em']),
            'Disponível' => Carteira::reais($u['saldo']['disponivel']), 'Reservado' => Carteira::reais($u['saldo']['reservado']), 'Dívida' => Carteira::reais($u['divida']),
        ];
        $html = '<dl class="row mb-0">';
        foreach ($linhas as $rotulo => $valor) {
            $html .= '<dt class="col-5 col-md-2">' . $rotulo . '</dt><dd class="col-7 col-md-4">' . htmlspecialchars((string) $valor) . '</dd>';
        }
        $quadro = TelaSite::quadro('Pessoa', $html . '</dl>');
        $cabem = match ($u['situacao']) {
            'excluida' => [],
            'bloqueada' => ['desbloquear', 'ajustar'],
            'a_confirmar' => ['reenviar_codigo', 'bloquear'],
            default => ['bloquear', 'encerrar_sessoes', 'ajustar'],
        };
        $links = [];
        foreach ($cabem as $nome) {
            $links[] = new TActionLink(self::ACOES[$nome][0], new TAction([__CLASS__, 'onAbrir'], ['acao' => $nome, 'id' => $u['usuario_id']]), null, null, null, self::ACOES[$nome][1]);
        }
        $links[] = new TActionLink('Voltar', new TAction(['SiteUsuarioList', 'onReload']), null, null, null, 'fas:arrow-left');
        $quadro->addFooter(TelaSite::rodape($links));
        return $quadro;
    }
}
