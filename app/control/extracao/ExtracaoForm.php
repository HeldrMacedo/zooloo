<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TTransaction;
use Adianti\Validator\TRequiredValidator;
use Adianti\Validator\TMaxValueValidator;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCheckGroup;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TForm;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TNumeric;
use Adianti\Widget\Form\TTime;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapFormBuilder;

class ExtracaoForm extends TPage
{
    protected $form;

    /** Dias da semana (colunas S/N de cad_extracao). */
    private const DIAS = ['segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'];

    /** O app mostra a abreviação em espaço curto (legado: maxlength 6). */
    private const MAX_DESCRICAO_MOBILE = 6;

    /** Mesmo padrão de cad_extracao.calculo_id no banco (sorteio digitado). */
    private const CALCULO_PADRAO = 1;

    /**
     * Valores fixos da extração instantânea (iguais aos do legado, trigger
     * func_trg_cad_modalidade_mist): sorteio feito na venda, todo dia, até 23:59.
     */
    public const VALORES_INSTANTANEA = ['hora_limite' => '23:59', 'premiacao_maxima' => 10, 'gerar_restante' => 'N'];

    public function __construct()
    {
        parent::__construct(); 
        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_extracao_form');
        $this->form->setFormTitle('Extração');
        $this->form->enableClientValidation();
        
        $id = new TEntry('extracao_id');
        $instantanea = new TCombo('extracao_instantanea');
        $instantanea->addItems(['N' => 'Não', 'S' => 'Sim']);
        $instantanea->setValue('N');
        $instantanea->setDefaultOption(false);
        $instantanea->setSize('100%');
        $instantanea->setChangeAction(new TAction([$this, 'onChangeInstantanea']));
        $descricao = new TEntry('descricao');
        $abreviacao = new TEntry('descricao_mobile');
        $abreviacao->setMaxLength(self::MAX_DESCRICAO_MOBILE);
        $horaLimite = new TTime('hora_limite');
        $premiacao_maxima = new TEntry('premiacao_maxima');
        $premiacao_maxima->setMask('999');
        $semanas =  new  TCheckGroup('semanas');
        $dataPrimeiroSorteio = new TDate('dia_sorteio_inicial');
        $ultimoSorteio = new TEntry('ultimo_sorteio_numero');
        $ultimoSorteio->setMask('9999999');
        $calculoSorteio = new  TDBCombo('calculo_id', 'permission', 'IntCalculoSorteio', 'calculo_id', 'descricao', 'descricao');
        //$limitePalpite = new TNumeric('limite_palpite', 2,',','.', true);
        $ativo = new TCombo('ativo');
        $ativo->addItems([
            'S' => 'Sim',
            'N' => 'Não',
        ]);
        $descricao->forceUppercase();
        $abreviacao->forceUppercase();

        $descricao->addValidation('Descricão', new TRequiredValidator);
        $abreviacao->addValidation('descricao_mobile', new TRequiredValidator);
        $horaLimite->addValidation('Hora Limite', new TRequiredValidator);
        $premiacao_maxima->addValidation('Prêmio Máximo', new TRequiredValidator);
        $premiacao_maxima->addValidation('Prêmio Máximo', new TMaxValueValidator, [10]);
        $dataPrimeiroSorteio->addValidation('Data Primeiro Sorteio', new TRequiredValidator);
        $calculoSorteio->addValidation('Calculo Sorteio', new TRequiredValidator);
    
        $dataPrimeiroSorteio->setMask('dd/mm/yyyy');
        $dataPrimeiroSorteio->setDatabaseMask('yyyy-mm-dd');


        $semanas->addItems([
            'segunda'   => 'Segunda',
            'terca'     => 'Terça',
            'quarta'    => 'Quarta',
            'quinta'    => 'Quinta',
            'sexta'     => 'Sexta',
            'sabado'    => 'Sabado',
            'domingo'   => 'Domingo',
        ]);
        $semanas->setUseButton();
        $semanas->setLayout('horizontal');



        $btn = $this->form->addAction(_t('Save'), new TAction(array($this, 'onSave')), 'far:save');
        $btn->class = 'btn btn-sm btn-primary';
        $this->form->addActionLink(_t('Clear'), new TAction(array($this, 'onEdit')), 'fa:eraser red');

        $id->setEditable(false);
        $id->setSize('50%');
        $descricao->setSize('100%');
        $abreviacao->setSize('100%');
        $horaLimite->setSize('100%');
        $premiacao_maxima->setSize('100%');
        $dataPrimeiroSorteio->setSize('100%');
        $ultimoSorteio->setSize('100%');
        $calculoSorteio->setSize('100%');
        //$limitePalpite->setSize('100%');
        $ativo->setSize('100%');
        $ativo->setValue('S');
        $semanas->setSize('100%');
       
        
        $this->form->addFields([new TLabel('Id')], [$id]);
        $this->form->addFields([new TLabel('Extração instantânea')], [$instantanea]);
        $this->form->addFields([new TLabel('Descricao')], [$descricao]);
        $this->form->addFields([new TLabel('Abreviacao')], [$abreviacao]);
        $this->form->addFields([new TLabel('Hora Limite')], [$horaLimite]);
        $this->form->addFields([new TLabel('Premiacao Maxima')], [$premiacao_maxima]);
        $this->form->addFields([new TLabel('Data Primeiro Sorteio')], [$dataPrimeiroSorteio]);
        $this->form->addFields([new TLabel('Número do Último Sorteio')], [$ultimoSorteio]);
        $this->form->addFields([new TLabel('Calculo Sorteio')], [$calculoSorteio]);
        //$this->form->addFields([new TLabel('Limite Palpite')], [$limitePalpite]);
        $this->form->addFields([new TLabel('Semanas')], [$semanas]);
        $this->form->addFields([new TLabel('Ativo')], [$ativo]);

        $this->form->addHeaderActionLink(_t('Close'), new TAction([$this, 'onClose']), 'fa:times red');

        $container = new TVBox;
        $container->style = 'width: 100%';
        //$container->add(new TXMLBreadCrumb('menu.xml', 'SystemUserList'));
        $container->add($this->form);

        // add the container to the page
        parent::add($container);        

    }

    public function onSave($param = null)
    {
        try
        {
            TTransaction::open('permission');
            $data = $this->form->getData();
            $this->form->setData($data);

            $semanas = (array) ($data->semanas ?? []);
            unset($data->semanas);

            // O tipo (instantânea ou não) é escolhido só no cadastro; na edição vale o do banco.
            $existente = !empty($data->extracao_id) ? Extracao::find($data->extracao_id) : null;
            $instantanea = $existente
                ? ($existente->extracao_instantanea === 'S' ? 'S' : 'N')
                : (($data->extracao_instantanea ?? 'N') === 'S' ? 'S' : 'N');
            unset($data->extracao_instantanea);

            if (mb_strlen((string) ($data->descricao_mobile ?? '')) > self::MAX_DESCRICAO_MOBILE)
            {
                throw new BusinessException('Abreviação com no máximo ' . self::MAX_DESCRICAO_MOBILE . ' caracteres.');
            }

            // As opções do combo são os cálculos cadastrados.
            if (!is_string($data->calculo_id) || !array_key_exists($data->calculo_id, $this->form->getField('calculo_id')->getItems()))
            {
                throw new BusinessException('Escolha um Cálculo Sorteio válido.');
            }

            // Número do último sorteio só na criação, como no legado; vazio deixa a trigger calcular.
            if ($existente || ($data->ultimo_sorteio_numero ?? '') === '')
            {
                unset($data->ultimo_sorteio_numero);
            }
            elseif (!ctype_digit((string) $data->ultimo_sorteio_numero))
            {
                throw new BusinessException('Número do Último Sorteio inválido.');
            }

            $extracao = new Extracao();
            $extracao->fromArray((array) $data);
            foreach (self::DIAS as $dia)
            {
                $extracao->{$dia} = in_array($dia, $semanas, true) ? 'S' : 'N';
            }
            $extracao->filtro_banca = 1;
            $extracao->extracao_instantanea = $instantanea;

            if ($instantanea === 'S')
            {
                self::validarUnicaInstantanea((int) ($data->extracao_id ?: 0));
                foreach (self::VALORES_INSTANTANEA as $campo => $valor)
                {
                    $extracao->{$campo} = $valor;
                }
                foreach (self::DIAS as $dia)
                {
                    $extracao->{$dia} = 'S';
                }
            }
            $extracao->store();

            $data = new stdClass;
            $data->extracao_id = $extracao->extracao_id;
            TForm::sendData('form_extracao', $data);
            TTransaction::close();

            $pos_action = new TAction(['ExtracaoList', 'onReload']);
            // A trigger func_trg_cad_extracao_validacao inativa a extração sem nenhum dia.
            if ($extracao->ativo === 'S' && !in_array('S', array_map(fn ($dia) => $extracao->{$dia}, self::DIAS), true))
            {
                new TMessage('warning', 'Extração salva com sucesso! A extração ficará inativa: marque ao menos um dia.', $pos_action);
            }
            else
            {
                new TMessage('info', 'Extração salva com sucesso!', $pos_action);
            }
        }
        catch (Exception $e) 
        {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());            
        }
    }

    /** Só pode haver uma extração instantânea (também garantido por uq_cad_extracao_instantanea). */
    private static function validarUnicaInstantanea(int $extracaoId): void
    {
        $outra = Extracao::where('extracao_instantanea', '=', 'S')
            ->where('extracao_id', '<>', $extracaoId)
            ->first();
        if ($outra)
        {
            throw new BusinessException("Já existe uma extração instantânea: {$outra->descricao}.");
        }
    }

    /** Ao ligar "Extração instantânea", preenche na tela os valores fixos. */
    public static function onChangeInstantanea($param)
    {
        if (($param['extracao_instantanea'] ?? 'N') !== 'S')
        {
            return;
        }
        $data = new stdClass;
        $data->hora_limite = self::VALORES_INSTANTANEA['hora_limite'];
        $data->premiacao_maxima = self::VALORES_INSTANTANEA['premiacao_maxima'];
        $data->semanas = self::DIAS;
        TForm::sendData('form_extracao_form', $data);
    }

    public function onReload($param = null)
    {
        try 
        {
            TTransaction::open('permission');
            if ($param['key']) {
                $key=$param['key'];
                $diasSemana = ['segunda','terca','quarta','quinta','sexta','sabado','domingo'];
                
                $object = new Extracao($key);
                $data = $object->toArray();
                $data['semanas'] = [];
                foreach($diasSemana as $value)
                {
                    if ($object->{$value} == 'S') 
                    {
                        $data['semanas'][] = $value;
                    }
                }

                $this->form->setData((object) $data);
                $this->form->getField('extracao_instantanea')->setEditable(false);
                $this->form->getField('ultimo_sorteio_numero')->setEditable(false);

            }else {
                $this->form->clear();
            }
            TTransaction::close();
        }
        catch (Exception $e) 
        {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());            
        }
    }

    public function onEdit($param = null)
    {
        try
        {
            if (isset($param['key'])) {
                $key=$param['key'];
                $this->onReload(['key'=>$key]);
            }else {
                $this->form->clear();
                $this->form->getField('calculo_id')->setValue(self::CALCULO_PADRAO);
            }
        }
        catch (Exception $e) 
        {

        }
    }

    public function onClose()
    {
        TScript::create("Template.closeRightPanel()");
    }
}

