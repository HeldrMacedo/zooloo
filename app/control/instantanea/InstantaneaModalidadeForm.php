<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TTransaction;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TNumeric;
use Adianti\Widget\Form\TSpinner;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Cadastro de uma modalidade instantânea (JB > Instantânea). Uma por jogo instantâneo; o jogo não
 * muda depois de gravado. Os dois limites diários são a trava da banca: acima deles o sorteio
 * instantâneo é refeito até sair sem prêmio (ver func_sorteio_milhar_instanaea).
 */
class InstantaneaModalidadeForm extends TPage
{
    protected $form;

    public function __construct()
    {
        parent::__construct();
        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_instantanea_modalidade');
        $this->form->setFormTitle('Modalidade instantânea');

        $id               = new TEntry('modalidade_id');
        $jogo             = new TCombo('jogo_id');
        $apresentacao     = new TEntry('apresentacao');
        $multiplicador    = new TNumeric('multiplicador', 2, ',', '.', true);
        $qtd_premios      = new TSpinner('qtd_premios');
        $qtd_max_palpites = new TEntry('qtd_max_palpites');
        $limite_palpite   = new TNumeric('limite_palpite', 2, ',', '.', true);
        $minimo_premio    = new TNumeric('valor_minimo_premio', 2, ',', '.', true);
        $minimo_aposta    = new TNumeric('valor_minimo_aposta', 2, ',', '.', true);
        $limite_descarga  = new TNumeric('limite_descarga', 2, ',', '.', true);
        $max_diario       = new TNumeric('limite_min_sorteio_diario', 2, ',', '.', true);
        $max_poule        = new TNumeric('limite_min_sorteio_colocacao_diario', 2, ',', '.', true);
        $ativo            = new TCombo('ativo');

        $jogo->addItems($this->jogosLivres());
        $apresentacao->forceUppercase();
        $qtd_premios->setRange(1, 10, 1);
        $qtd_premios->setValue(5);
        $qtd_max_palpites->setMask('9999');
        $qtd_max_palpites->setTip('Vazio = sem limite');
        $minimo_premio->setTip('Por palpite em cada prêmio. Vazio = sem mínimo');
        $minimo_aposta->setTip('Total da aposta. Vazio = sem mínimo');
        $ativo->addItems(['S' => 'Sim', 'N' => 'Não']);
        $ativo->setValue('S');
        $ativo->setDefaultOption(false);

        $id->setEditable(false);
        $id->setSize('30%');
        foreach ([$jogo, $apresentacao, $multiplicador, $qtd_premios, $qtd_max_palpites, $limite_palpite,
                  $minimo_premio, $minimo_aposta, $limite_descarga, $max_diario, $max_poule, $ativo] as $campo) {
            $campo->setSize('100%');
        }

        $obrigatorio = ' <span class="text-danger">*</span>';
        $trava = '<br><small class="text-muted">Acima disso o sorteio instantâneo é refeito até sair sem prêmio.</small>';
        $this->form->addFields([new TLabel('ID')], [$id]);
        $this->form->addFields([new TLabel('Jogo' . $obrigatorio)], [$jogo]);
        $this->form->addFields([new TLabel('Apresentação' . $obrigatorio)], [$apresentacao]);
        $this->form->addFields([new TLabel('Multiplicador' . $obrigatorio)], [$multiplicador]);
        $this->form->addFields([new TLabel('Qtd prêmios (1 a 10)' . $obrigatorio)], [$qtd_premios]);
        $this->form->addFields([new TLabel('Máx. palpites por aposta')], [$qtd_max_palpites]);
        $this->form->addFields([new TLabel('Limite palpite')], [$limite_palpite]);
        $this->form->addFields([new TLabel('Valor mínimo por prêmio')], [$minimo_premio]);
        $this->form->addFields([new TLabel('Valor mínimo por aposta')], [$minimo_aposta]);
        $this->form->addFields([new TLabel('Limite descarga')], [$limite_descarga]);
        $this->form->addFields([new TLabel('Máx. prêmios diários' . $obrigatorio . $trava)], [$max_diario]);
        $this->form->addFields([new TLabel('Máx. prêmio por poule' . $obrigatorio . $trava)], [$max_poule]);
        $this->form->addFields([new TLabel('Ativo')], [$ativo]);

        $btn = $this->form->addAction('Salvar', new TAction([$this, 'onSave']), 'far:save');
        $btn->class = 'btn btn-sm btn-primary';
        $this->form->addHeaderActionLink('Fechar', new TAction([$this, 'onClose']), 'fa:times red');

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add($this->form);

        parent::add($container);
    }

    /** Jogos instantâneos ativos que ainda não têm modalidade: [jogo_id => descrição]. */
    private function jogosLivres(): array
    {
        try {
            TTransaction::open('permission');
            $stmt = TTransaction::get()->prepare(
                'SELECT j.jogo_id, j.descricao FROM int_jogo j
                  WHERE j.filtro_banca = :filtro AND j.ativo = \'S\'
                    AND NOT EXISTS (SELECT 1 FROM cad_modalidade m WHERE m.jogo_id = j.jogo_id)
                  ORDER BY j.jogo_id'
            );
            $stmt->execute([':filtro' => IntJogo::FILTRO_BANCA_INSTANTANEO]);
            $itens = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            TTransaction::close();
            return $itens;
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
            return [];
        }
    }

    public function onEdit($param = null)
    {
        try {
            TTransaction::open('permission');
            if (!empty($param['key'])) {
                $modalidade = new Modalidade($param['key']);
                $jogo = $this->form->getField('jogo_id');
                $jogo->addItems([$modalidade->jogo_id => $modalidade->jogo->descricao ?? $modalidade->jogo_id]);
                $jogo->setEditable(false);
                $this->form->setData($modalidade);
            } else {
                $this->form->clear();
            }
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function onSave($param = null)
    {
        try {
            TTransaction::open('permission');
            $data = $this->form->getData();
            $this->form->setData($data);

            if (!empty($data->modalidade_id)) {
                // Edição: o jogo é o já gravado, qualquer que seja o enviado.
                $modalidade = new Modalidade($data->modalidade_id);
                $jogoId = (int) $modalidade->jogo_id;
            } else {
                $modalidade = new Modalidade();
                $jogoId = (int) $data->jogo_id;
            }
            if (!in_array($jogoId, Modalidade::INSTANTANEOS, true)) {
                throw new BusinessException('Escolha um jogo instantâneo.');
            }
            if (empty($data->modalidade_id) && Modalidade::where('jogo_id', '=', $jogoId)->count() > 0) {
                throw new BusinessException('Este jogo instantâneo já tem modalidade cadastrada.');
            }

            $apresentacao = mb_strtoupper(trim((string) $data->apresentacao));
            if ($apresentacao === '') {
                throw new BusinessException('Informe a apresentação.');
            }
            if ((float) $data->multiplicador <= 0) {
                throw new BusinessException('Informe o multiplicador.');
            }
            $qtdPremios = filter_var($data->qtd_premios, FILTER_VALIDATE_INT);
            if ($qtdPremios === false || $qtdPremios < 1 || $qtdPremios > 10) {
                throw new BusinessException('Quantidade de prêmios deve ser de 1 a 10.');
            }
            $qtdMaxPalpites = null;
            if (trim((string) $data->qtd_max_palpites) !== '') {
                $qtdMaxPalpites = filter_var($data->qtd_max_palpites, FILTER_VALIDATE_INT);
                if ($qtdMaxPalpites === false || $qtdMaxPalpites < 1) {
                    throw new BusinessException('Quantidade máxima de palpites deve ser maior que zero (ou vazia, sem limite).');
                }
            }
            if ((float) $data->limite_min_sorteio_diario <= 0 || (float) $data->limite_min_sorteio_colocacao_diario <= 0) {
                throw new BusinessException('Informe o máximo de prêmios diários e o máximo de prêmio por poule.');
            }

            if (empty($data->modalidade_id)) {
                $modalidade->jogo_id = $jogoId;
                $modalidade->ordem = (int) TTransaction::get()
                    ->query('SELECT COALESCE(MAX(ordem), 0) + 1 FROM cad_modalidade')->fetchColumn();
            }
            $modalidade->apresentacao                        = $apresentacao;
            $modalidade->multiplicador                       = $data->multiplicador;
            $modalidade->qtd_premios                         = $qtdPremios;
            $modalidade->qtd_max_palpites                    = $qtdMaxPalpites;
            $modalidade->limite_palpite                      = self::valorOuNulo($data->limite_palpite);
            $modalidade->valor_minimo_premio                 = Modalidade::valorMinimo($data->valor_minimo_premio);
            $modalidade->valor_minimo_aposta                 = Modalidade::valorMinimo($data->valor_minimo_aposta);
            $modalidade->limite_descarga                     = self::valorOuNulo($data->limite_descarga);
            $modalidade->limite_min_sorteio_diario           = $data->limite_min_sorteio_diario;
            $modalidade->limite_min_sorteio_colocacao_diario = $data->limite_min_sorteio_colocacao_diario;
            $modalidade->ativo                               = $data->ativo == 'N' ? 'N' : 'S';
            $modalidade->store();

            TTransaction::close();

            $pos_action = new TAction(['InstantaneaModalidadeList', 'onReload']);
            new TMessage('info', 'Modalidade salva com sucesso!', $pos_action);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    private static function valorOuNulo($valor)
    {
        return $valor === null || $valor === '' ? null : $valor;
    }

    public function onClose($param = null)
    {
        TScript::create("Template.closeRightPanel()");
    }
}
