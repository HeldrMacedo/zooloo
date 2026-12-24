<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TTransaction;
use Adianti\Validator\TRequiredValidator;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TForm;
use Adianti\Widget\Form\TLabel;

class AreaForm extends TPage
{
    protected $form;

    public function __construct()
    {
        parent::__construct();
        parent::setTargetContainer('adianti_right_panel');

        $this->form = new \Adianti\Wrapper\BootstrapFormBuilder('form_area');
        $this->form->setFormTitle('Área');
        $this->form->enableClientValidation();

        $id         = new TEntry('area_id');
        $descricao  = new TEntry('descricao');
        $ativo      = new TCombo('ativo');
        $hora_ini   = new TEntry('instantaneo_hora_inicial');
        $hora_fim   = new TEntry('instantaneo_hora_final');
        foreach ([$hora_ini, $hora_fim] as $hora) {
            $hora->setMask('99:99');
            $hora->placeholder = 'HH:MM';
            $hora->setSize('100%');
        }

        $btn = $this->form->addAction( _t('Save'), new TAction(array($this, 'onSave')), 'far:save');
        $btn->class = 'btn btn-sm btn-primary';

        $this->form->addActionLink( _t('Clear'), new TAction(array($this, 'onEdit')), 'fa:eraser red');

        $id->setSize('50%');
        $descricao->setSize('100%');
        $descricao->forceUppercase();
        $ativo->setSize('50%');

        $ativo->addItems(['S' => 'Sim', 'N' => 'Não']);
        $ativo->setValue('S');

        $id->setEditable(false);

        $descricao->addValidation('descricao', new TRequiredValidator);

        $id->setSize('50%');
        $descricao->setSize('100%');
        $ativo->setSize('100%');

        $this->form->addFields([new TLabel('Id')], [$id]);
        $this->form->addFields([new TLabel('Descricao')], [$descricao]);
        $this->form->addFields([new TLabel('Ativo')], [$ativo]);
        $this->form->addFields([new TLabel('Instantâneo: vende das')], [$hora_ini]);
        $this->form->addFields([new TLabel('Instantâneo: até antes das')], [$hora_fim]);


        $this->form->addHeaderActionLink(_t('Close'), new TAction([$this, 'onClose']), 'fa:times red');

        $container = new TVBox;
        $container->style = 'width: 100%';
        //$container->add(new TXMLBreadCrumb('menu.xml', 'SystemUserList'));
        $container->add($this->form);

        // add the container to the page
        parent::add($container);


    }

    public function onSave($param)
    {
        try{
            TTransaction::open('permission');
            $data = $this->form->getData();
            $this->form->setData($data);
    
            [$inicial, $final] = JogoInstantaneo::validarJanela(
                $data->instantaneo_hora_inicial ?? null, $data->instantaneo_hora_final ?? null
            );
            $objetc = new Area();
            $objetc->fromArray((array) $data);
            $objetc->instantaneo_hora_inicial = $inicial;
            $objetc->instantaneo_hora_final   = $final;
            $objetc->store();

            $data = new stdClass;
            $data->area_id = $objetc->area_id;
            TForm::sendData('form_area', $data);
            TTransaction::close();

            $pos_action = new TAction(['AreaList', 'onReload']);
            new TMessage('info', 'Registro salvo com sucesso!', $pos_action);
        } catch (\Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
        
    }

    public function onReload($param)
    {
        try {
            TTransaction::open('permission');
            if ($param['key']) {
                $key=$param['key'];

                
                
                $objetc = new Area($key);
                foreach (['instantaneo_hora_inicial', 'instantaneo_hora_final'] as $campo) {
                    $objetc->$campo = substr((string) $objetc->$campo, 0, 5);
                }
                $this->form->setData($objetc);
                
            }else {
                $this->form->clear();
            }
            TTransaction::close();
        } catch (\Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function onEdit($param)
    {
        try {
            if (isset($param['key'])) {
                $key=$param['key'];
                $this->onReload(['key'=>$key]);
            } else {
                $this->form->clear();
            }
        } catch (\Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    public function onClose($param)
    {
        TScript::create("Template.closeRightPanel()");
    }
}
