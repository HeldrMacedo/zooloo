<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;
use Adianti\Validator\TEmailValidator;
use Adianti\Validator\TRequiredValidator;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCheckGroup;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TPassword;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Configurações › Usuários (Master e Administrador): login, senha, ativo e perfis
 * (Administrador, Gerente, Vendedor). Regras em GestaoUsuarios.
 */
class UsuarioForm extends TPage
{
    protected $form;

    public function __construct()
    {
        parent::__construct();
        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_usuario');
        $this->form->setFormTitle('Usuário');
        $this->form->enableClientValidation();

        $id         = new TEntry('id');
        $name       = new TEntry('name');
        $login      = new TEntry('login');
        $email      = new TEntry('email');
        $password   = new TPassword('password');
        $repassword = new TPassword('repassword');
        $active     = new TCombo('active');
        $active->addItems(['Y' => 'Sim', 'N' => 'Não']);
        $active->setValue('Y');
        $grupos = new TCheckGroup('grupos');
        $grupos->setLayout('horizontal');
        $grupos->setUseButton();

        TTransaction::open('permission');
        $grupos->addItems(GestaoUsuarios::opcoesGrupos());
        TTransaction::close();

        $id->setEditable(false);
        $id->setSize('50%');
        foreach ([$name, $login, $email, $password, $repassword, $active] as $campo) {
            $campo->setSize('100%');
        }
        $password->disableAutoComplete();
        $repassword->disableAutoComplete();

        $name->addValidation('Nome', new TRequiredValidator);
        $login->addValidation('Login', new TRequiredValidator);
        $email->addValidation('Email', new TEmailValidator);

        $this->form->addFields([new TLabel('ID')], [$id]);
        $this->form->addFields([new TLabel('Nome <span style="color:red;">*</span>')], [$name], [new TLabel('Login <span style="color:red;">*</span>')], [$login]);
        $this->form->addFields([new TLabel('Email')], [$email], [new TLabel('Ativo')], [$active]);
        $this->form->addFields([new TLabel('Senha')], [$password], [new TLabel('Confirmar senha')], [$repassword]);
        $this->form->addFields([new TLabel('Perfis <span style="color:red;">*</span>')], [$grupos]);
        $this->form->addContent(['<small class="text-muted">Gerente e vendedor com área e carteira se cadastram em Cadastros › Gerente / Vendedor.</small>']);

        $btn = $this->form->addAction(_t('Save'), new TAction([$this, 'onSave']), 'far:save');
        $btn->class = 'btn btn-sm btn-primary';
        $this->form->addActionLink(_t('Clear'), new TAction([$this, 'onEdit']), 'fa:eraser red');
        $this->form->addHeaderActionLink(_t('Close'), new TAction([$this, 'onClose']), 'fa:times red');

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

            $user = new SystemUser;
            if (!empty($data->id)) {
                GestaoUsuarios::exigirVisivel((int) $data->id);
                $user = new SystemUser($data->id);
            }

            $login = trim((string) $data->login);
            $outro = SystemUser::where('login', '=', $login)->first();
            if ($outro && (int) $outro->id !== (int) $user->id) {
                throw new Exception(_t('An user with this login is already registered'));
            }

            $email = trim((string) $data->email) ?: $login . '@zooloo.com';
            $outro = SystemUser::where('email', '=', $email)->first();
            if ($outro && (int) $outro->id !== (int) $user->id) {
                throw new Exception(_t('An user with this e-mail is already registered'));
            }

            $senha = (string) ($data->password ?? '');
            if ($senha === '' && empty($user->id)) {
                throw new Exception(TAdiantiCoreTranslator::translate('The field ^1 is required', _t('Password')));
            }
            if ($senha !== '' && $senha !== (string) ($param['repassword'] ?? '')) {
                throw new Exception(_t('The passwords do not match'));
            }

            $user->name   = $data->name;
            $user->login  = $login;
            $user->email  = $email;
            $user->active = ($data->active ?? 'Y') === 'N' ? 'N' : 'Y';
            if (empty($user->frontpage_id)) {
                $user->frontpage_id = SystemUser::FRONTPAGE_ID;
            }
            if ($senha !== '') {
                if ($user->id) {
                    SystemUserOldPassword::validate($user->id, $senha);
                }
                $user->password = password_hash($senha, PASSWORD_BCRYPT);
            }
            $user->store();
            if ($senha !== '') {
                SystemUserOldPassword::register($user->id, $senha);
            }

            GestaoUsuarios::gravarGrupos((int) $user->id, (array) ($data->grupos ?? []), (int) TSession::getValue('userid'));

            $data->id = $user->id;
            $data->password = $data->repassword = '';
            $data->grupos = GestaoUsuarios::gruposDoUsuario((int) $user->id);
            $this->form->setData($data);

            TTransaction::close();
            new TMessage('info', TAdiantiCoreTranslator::translate('Record saved'), new TAction(['UsuarioList', 'onReload']));
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
            if (!empty($data)) {
                $this->form->setData($data);
            }
        }
    }

    public function onEdit($param)
    {
        try
        {
            $this->form->clear();
            if (!empty($param['key'])) {
                TTransaction::open('permission');
                GestaoUsuarios::exigirVisivel((int) $param['key']);
                $user = new SystemUser($param['key']);
                $dados = (object) [
                    'id'     => $user->id,
                    'name'   => $user->name,
                    'login'  => $user->login,
                    'email'  => $user->email,
                    'active' => $user->active,
                    'grupos' => GestaoUsuarios::gruposDoUsuario((int) $user->id),
                ];
                TTransaction::close();
                $this->form->setData($dados);
            }
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public function onClose($param)
    {
        TScript::create('Template.closeRightPanel()');
    }
}
