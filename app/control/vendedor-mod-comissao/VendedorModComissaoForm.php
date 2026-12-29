<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TTransaction;
use Adianti\Validator\TRequiredValidator;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TAlert;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TForm;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TNumeric;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Comissão por área, modalidade e vendedor (cfg_vendedor_mod_comissao). Só grava combinações que a
 * trigger func_trg_mv_jb_sorteio_comissao lê: área e/ou modalidade, com ou sem vendedor; com
 * vendedor, a área é a dele.
 */
class VendedorModComissaoForm extends TPage
{
    protected $form;

    public function __construct()
    {
        parent::__construct();
        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_vendedor_mod_comissao');
        $this->form->setFormTitle('Vendedor Comissão Modalidade');
        $this->form->enableClientValidation();

        // Campos do formulário
        $id = new TEntry('vendedor_mod_comissao_id');
        $area_id = new TDBCombo('area_id', 'permission', 'Area', 'area_id', 'descricao', 'descricao');
        $modalidade_id = new TDBCombo('modalidade_id', 'permission', 'Modalidade', 'modalidade_id', 'apresentacao', 'ordem', Modalidade::criteriaJb());
        $vendedor_id = new TDBCombo('vendedor_id', 'permission', 'Vendedor', 'vendedor_id', 'nome', 'nome');
        $comissao = new TNumeric('comissao', 2, ',', '.');

        // Configurações dos campos
        $id->setSize('50%');
        $id->setEditable(false);

        $area_id->setSize('100%');
        $area_id->enableSearch();
        $modalidade_id->setSize('100%');
        $modalidade_id->enableSearch();
        $vendedor_id->setSize('100%');
        $vendedor_id->enableSearch();

        $comissao->setSize('100%');
        $comissao->addValidation('Comissão (%)', new TRequiredValidator);

        // Adicionando campos ao formulário
        $this->form->addContent([new TAlert('info',
            'A venda usa a primeira configuração que encontrar, nesta ordem: (1) área; (2) área + modalidade; ' .
            '(3) modalidade; (4) área + vendedor; (5) área + modalidade + vendedor; por fim, a comissão do ' .
            'cadastro do vendedor. Vazio = todas/todos. Com vendedor, vale a área do vendedor.')]);
        $this->form->addFields([new TLabel('Id')], [$id]);
        $this->form->addFields([new TLabel('Área')], [$area_id]);
        $this->form->addFields([new TLabel('Modalidade')], [$modalidade_id]);
        $this->form->addFields([new TLabel('Vendedor')], [$vendedor_id]);
        $this->form->addFields([new TLabel('Comissão (%) <span class="text-danger">*</span>')], [$comissao]);

        // Botões de ação
        $btn = $this->form->addAction(_t('Save'), new TAction(array($this, 'onSave')), 'far:save');
        $btn->class = 'btn btn-sm btn-primary';

        $this->form->addActionLink(_t('Clear'), new TAction(array($this, 'onClear')), 'fa:eraser red');
        $this->form->addHeaderActionLink(_t('Close'), new TAction([$this, 'onClose']), 'fa:times red');

        // Container
        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add($this->form);

        parent::add($container);
    }

    public function onSave($param)
    {
        try
        {
            TTransaction::open('permission');
            $this->form->validate();
            $data = $this->form->getData();
            $this->form->setData($data);

            $data->area_id = empty($data->area_id) ? null : (int) $data->area_id;
            $data->modalidade_id = empty($data->modalidade_id) ? null : (int) $data->modalidade_id;
            $data->vendedor_id = empty($data->vendedor_id) ? null : (int) $data->vendedor_id;

            if (empty($data->area_id) && empty($data->modalidade_id))
            {
                throw new Exception('Informe a área ou a modalidade.');
            }

            // A trigger só lê vendedor junto com a área da venda, que é a do vendedor.
            if (!empty($data->vendedor_id))
            {
                $data->area_id = (int) (new Vendedor($data->vendedor_id))->area_id;
            }

            if ($data->comissao < 0 || $data->comissao > 100)
            {
                throw new Exception('A comissão deve estar entre 0% e 100%.');
            }

            // Validação de duplicata (vazio = todas/todos, igual ao índice único)
            $criteria = new TCriteria;
            foreach (['area_id', 'modalidade_id', 'vendedor_id'] as $campo)
            {
                $criteria->add(empty($data->$campo) ? new TFilter($campo, 'IS', null) : new TFilter($campo, '=', $data->$campo));
            }
            if (!empty($data->vendedor_mod_comissao_id))
            {
                $criteria->add(new TFilter('vendedor_mod_comissao_id', '<>', $data->vendedor_mod_comissao_id));
            }
            if (VendedorModComissao::countObjects($criteria) > 0)
            {
                throw new Exception('Já existe uma comissão cadastrada para esta combinação de área, modalidade e vendedor.');
            }

            $object = new VendedorModComissao;
            $object->fromArray((array) $data);
            $object->store();

            $data = new stdClass;
            $data->vendedor_mod_comissao_id = $object->vendedor_mod_comissao_id;
            TForm::sendData('form_vendedor_mod_comissao', $data);

            TTransaction::close();

            $pos_action = new TAction(['VendedorModComissaoList', 'onReload']);
            new TMessage('info', 'Registro salvo com sucesso', $pos_action);
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public function onEdit($param)
    {
        try
        {
            if (isset($param['key']))
            {
                $key = $param['key'];
                TTransaction::open('permission');
                $object = new VendedorModComissao($key);
                $this->form->setData($object);
                TTransaction::close();
            }
            else
            {
                $this->form->clear();
            }
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public function onClear($param)
    {
        $this->form->clear();
    }

    public function onClose($param)
    {
        TScript::create("Template.closeRightPanel()");
    }
}
