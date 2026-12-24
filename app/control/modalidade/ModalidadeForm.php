<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TTransaction;
use Adianti\Validator\TRequiredValidator;
use Adianti\Widget\Base\TElement;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCheckBox;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TField;
use Adianti\Widget\Form\TForm;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TNumeric;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Widget\Wrapper\TQuickForm;
use Adianti\Wrapper\BootstrapFormBuilder;

class ModalidadeForm extends TPage
{
    protected $form;

    public function __construct()
    {
        parent::__construct();
        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_modalidade');
        $this->form->setFormTitle('Modalidade');
        $this->form->enableClientValidation();

        // Campos do formulário
        $id = new TEntry('modalidade_id');
        $criteriaJogo = new TCriteria;
        $criteriaJogo->add(new TFilter('ativo', '=', 'S'));
        $criteriaJogo->add(new TFilter('filtro_banca', '=', 1));
        $criteriaJogo->add(new TFilter('jogo_id', 'NOT IN', "(SELECT jogo_id FROM cad_modalidade)"));
        $jogo = new TDBCombo('jogo_id', 'permission', 'IntJogo', 'jogo_id', 'descricao', 'descricao', $criteriaJogo);
        $jogo->setId('jogo_id');

        $apresentacao = new TEntry('apresentacao');
        $multiplicador = new TNumeric('multiplicador', 2, ',', '.', true);
        $limite_descarga = new TNumeric('limite_descarga', 2, ',', '.', true);
        $limite_palpite = new TNumeric('limite_palpite', 2, ',', '.', true);
        $valor_minimo_premio = new TNumeric('valor_minimo_premio', 2, ',', '.', true);
        $valor_minimo_aposta = new TNumeric('valor_minimo_aposta', 2, ',', '.', true);
        $valor_palpite = new TNumeric('multiplicador_colocacao_01', 2, ',', '.', true);
        $ativo = new TCombo('ativo');
        $ativo->addItems(['S' => 'Sim', 'N' => 'Não']);
        $ativo->setValue('S');

        $jogo->addValidation('Jogo', new TRequiredValidator);
        $apresentacao->addValidation('Apresentação', new TRequiredValidator);

        $id->setEditable(false);
        $id->setSize('50%');
        $jogo->setSize('100%');
        $apresentacao->setSize('100%');
        $apresentacao->forceUppercase();
        $multiplicador->setSize('100%');
        $limite_descarga->setSize('100%');
        $limite_palpite->setSize('100%');
        $valor_palpite->setSize('100%');
        $valor_minimo_premio->setSize('100%');
        $valor_minimo_aposta->setSize('100%');
        $valor_minimo_premio->setTip('Por palpite em cada prêmio. Vazio = sem mínimo');
        $valor_minimo_aposta->setTip('Total da aposta em cada extração. Vazio = sem mínimo');
        

        $jogo->setChangeAction(new TAction([$this, 'onChangeJogo']));
        $multiplicador->setId('multiplicador');
        $limite_descarga->setId('limite_descarga');
        $limite_palpite->setId('limite_palpite');
        $valor_palpite->setId('valor_palpite');

        $this->form->addFields([new TLabel('Id')], [$id]);
        $this->form->addFields([new TLabel('Modalidade <span class="text-danger">*</span>')], [$jogo]);
        $this->form->addFields([new TLabel('Apresentação <span class="text-danger">*</span>')], [$apresentacao]);
        $this->form->addFields([new TLabel('Multiplicador')], [$multiplicador]);
        $this->form->addFields([new TLabel('Valor Palpite')], [$valor_palpite]);

        $this->form->addFields([new TLabel('Limite Descarga')], [$limite_descarga]);
        $this->form->addFields([new TLabel('Limite Palpite')], [$limite_palpite]);
        $this->form->addFields([new TLabel('Valor mínimo por prêmio')], [$valor_minimo_premio]);
        $this->form->addFields([new TLabel('Valor mínimo por aposta')], [$valor_minimo_aposta]);

        $this->form->addFields([new TLabel('Ativo')], [$ativo]);

        self::onChangeJogo();

        $btn = $this->form->addAction(_t('Save'), new TAction(array($this, 'onSave')), 'far:save');
        $btn->class = 'btn btn-sm btn-primary';
        $this->form->addActionLink(_t('Clear'), new TAction(array($this, 'onEdit')), 'fa:eraser red');

        $this->form->addHeaderActionLink(_t('Close'), new TAction([$this, 'onClose']), 'fa:times red');

        $alertContainer = new TElement('div');
        $alertContainer->id = 'alert_container';
        $alertContainer->style = 'margin-bottom: 20px;';
        $this->form->addContent([$alertContainer]);

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add($this->form);

        parent::add($container);

        $globalJs = <<<JS
            function atualizarAlerta(orientacao) {
            const container = document.getElementById('alert_container');
            container.replaceChildren();
                if (orientacao) {
            const alerta = document.createElement('div');
            alerta.className = 'alert alert-warning';
            alerta.role = 'alert';
            alerta.textContent = orientacao;
            container.appendChild(alerta);
                }
        }
        JS;
        TScript::create($globalJs);
    }

    public static function onChangeJogo($param = null)
    {
        $moto = in_array((int) ($param['jogo_id'] ?? 0),
            [Modalidade::MILHAR_MOTO_01, Modalidade::MILHAR_MOTO_02, Modalidade::MILHAR_MOTO_03], true);
        $moto ? TQuickForm::showField('form_modalidade', 'multiplicador_colocacao_01')
              : TQuickForm::hideField('form_modalidade', 'multiplicador_colocacao_01');
        if (empty($param['jogo_id'])) {
            return;
        }

        TTransaction::open('permission');
        $jogo = IntJogo::find($param['jogo_id']);
        TTransaction::close();

        if ($jogo->informar_valores_modalidade == 'N') {
            TField::disableField('form_modalidade', 'multiplicador');
            TField::disableField('form_modalidade', 'limite_descarga');
            TField::disableField('form_modalidade', 'limite_palpite');

            TScript::create("atualizarAlerta(" . json_encode($jogo->orientacao) . ");");
        } else {
            TField::enableField('form_modalidade', 'multiplicador');
            TField::enableField('form_modalidade', 'limite_descarga');
            TField::enableField('form_modalidade', 'limite_palpite');

            TScript::create("atualizarAlerta(null);");
        }
    }

    public function onSave($param = null)
    {
        try {
            TTransaction::open('permission');
            $data = $this->form->getData();
            $this->form->validate();
            
            $isNew = empty($data->modalidade_id);

            // Modalidade instantânea tem campos próprios (prêmios, trava): só em JB > Instantânea.
            $jogo_conferido = $isNew ? (int) $data->jogo_id : (int) (Modalidade::find($data->modalidade_id)->jogo_id ?? 0);
            if (in_array($jogo_conferido, Modalidade::INSTANTANEOS, true)) {
                throw new BusinessException('Modalidade instantânea é cadastrada em JB > Instantânea.');
            }

            // A cartela tem formulário próprio: só ele confere o universo e as apostas em aberto (B30).
            $jogo = IntJogo::find($jogo_conferido);
            if (!$jogo || (int) $jogo->filtro_banca !== IntJogo::FILTRO_BANCA_JB) {
                throw new BusinessException('Esta modalidade não é do Jogo do Bicho. Use o cadastro do próprio jogo.');
            }

            // Jogos 'N' (MI, MC, CI...) não têm valores próprios: o legado grava os campos vazios.
            if ($jogo->informar_valores_modalidade === 'N') {
                $data->multiplicador = null;
                $data->limite_descarga = null;
                $data->limite_palpite = null;
            } elseif ($data->multiplicador === null || $data->multiplicador === '') {
                throw new BusinessException('Multiplicador é obrigatório.');
            }

            $data->valor_minimo_premio = Modalidade::valorMinimo($data->valor_minimo_premio);
            $data->valor_minimo_aposta = Modalidade::valorMinimo($data->valor_minimo_aposta);

            if ($isNew) {
                $modalidade = new Modalidade;
                $modalidade->fromArray((array) $data);
                $modalidade->ativo = $data->ativo == 'S' ? 'S' : 'N';
                $modalidades_existentes = Modalidade::all();

                if (count($modalidades_existentes) > 0) {
                    $maxOrdem = max(array_column($modalidades_existentes, 'ordem'));
                    $modalidade->ordem = ($maxOrdem ? $maxOrdem : 0) + 1;
                } else {
                    $modalidade->ordem = 1;
                }

                $modalidade->store();
            } else {
                $modalidade_atual = Modalidade::find($data->modalidade_id);
                // O jogo não muda na edição: a modalidade já tem cotações, limites e apostas.
                $jogo_atual = $modalidade_atual->jogo_id;

                    $modalidade_atual->fromArray((array) $data);
                    $modalidade_atual->jogo_id = $jogo_atual;
                    $modalidade_atual->ativo = $data->ativo == 'S' ? 'S' : 'N';
                    $modalidade_atual->store();

                    $modalidade = $modalidade_atual;
            }

             $data = new stdClass;
                $data->modalidade_id = $modalidade->modalidade_id;
                TForm::sendData('form_modalidade', $data);
                TTransaction::close();

                $pos_action = new TAction(['ModalidadeList', 'onReload']);
                new TMessage('info', 'Modalidade salva com sucesso!', $pos_action);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function onReload($param = null)
    {
        try {
            TTransaction::open('permission');
            if (isset($param['key'])) {
                $key = $param['key'];
                $object = new Modalidade($key);

                // O combo só lista jogos sem modalidade; na edição ele precisa do jogo atual,
                // senão fica vazio e o "obrigatório" impede salvar. O jogo não muda na edição.
                $combo = $this->form->getField('jogo_id');
                $combo->addItems([$object->jogo_id => $object->jogo->descricao]);
                $combo->setEditable(false);

                $this->form->setData((object) $object->toArray());
                self::onChangeJogo(['jogo_id' => $object->jogo_id]);
            } else {
                $this->form->clear();
            }
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function onEdit($param = null)
    {
        try {
            if (isset($param['key'])) {
                $key = $param['key'];
                $this->onReload(['key' => $key]);
            } else {
                $this->form->clear();
                // Valores padrão para novo registro
                $obj = new stdClass;
                $obj->ativo = 'S';
                $obj->ordem = 1; // Valor padrão para ordem
                $this->form->setData($obj);
            }
        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
        }
    }

    public function onClose($param = null)
    {
        TScript::create("Template.closeRightPanel()");
    }
}
