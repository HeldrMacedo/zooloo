<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TTransaction;
use Adianti\Validator\TRequiredValidator;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCheckGroup;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TForm;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TPassword;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Cadastro de gerente (cad_coletor + system_users).
 *
 * Master/Administrador: cadastram qualquer gerente e escolhem as áreas dele (várias; só aparecem
 * as áreas sem outro gerente, regra garantida em Gerente::gravarAreas e no banco).
 * Gerente: só abre o próprio cadastro e só muda login e senha.
 */
class GerenteForm extends TPage
{
    protected $form;
    protected TCheckGroup $areas;

    public function __construct()
    {
        parent::__construct();
        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_gerente');
        $this->form->setFormTitle('Gerente');
        $this->form->enableClientValidation();

        $id              = new TEntry('coletor_id');
        $nome            = new TEntry('nome');
        $login           = new TEntry('login');
        $senha           = new TPassword('password');
        $confirmar_senha = new TPassword('repassword');
        $this->areas     = new TCheckGroup('areas');
        $this->areas->setLayout('horizontal');
        $this->areas->setUseButton();
        $ativo = new TCombo('ativo');
        $ativo->addItems(['S' => 'Sim', 'N' => 'Não']);
        $ativo->setValue('S');

        $btn = $this->form->addAction(_t('Save'), new TAction([$this, 'onSave']), 'far:save');
        $btn->class = 'btn btn-sm btn-primary';

        $id->setSize('50%');
        $id->setEditable(false);
        $nome->setSize('100%');
        $nome->forceUppercase();
        $login->setSize('100%');
        $login->addValidation('login', new TRequiredValidator);
        $senha->setSize('100%');
        $confirmar_senha->setSize('100%');
        $ativo->setSize('100%');

        $restrito = EscopoAcesso::restrito();
        if ($restrito) {
            // Gerente editando o próprio cadastro: só login e senha.
            $nome->setEditable(false);
            $ativo->setEditable(false);
            $this->areas->setEditable(false);
        } else {
            $nome->addValidation('nome', new TRequiredValidator);
            $this->form->addActionLink(_t('Clear'), new TAction([$this, 'onEdit']), 'fa:eraser red');
        }

        $this->carregarAreas(null);

        $this->form->addFields([new TLabel('Id')], [$id]);
        $this->form->addFields([new TLabel('Nome <span class="text-danger">*</span>')], [$nome], [new TLabel('Login <span class="text-danger">*</span>')], [$login]);
        $this->form->addFields([new TLabel('Senha')], [$senha], [new TLabel('Confirmar Senha')], [$confirmar_senha]);
        $this->form->addFields([new TLabel('Ativo')], [$ativo]);
        $this->form->addFields([new TLabel('Áreas <span class="text-danger">*</span>')], [$this->areas]);
        if (!$restrito) {
            $this->form->addContent(['<small class="text-muted">Só aparecem as áreas sem outro gerente.</small>']);
        }

        $this->form->addHeaderActionLink(_t('Close'), new TAction([$this, 'onClose']), 'fa:times red');

        $container = new TVBox;
        $container->style = 'width: 100%';
        $container->add($this->form);
        parent::add($container);
    }

    /** Opções de área: as livres e as do próprio gerente. */
    private function carregarAreas(?int $coletor_id): void
    {
        TTransaction::open('permission');
        $this->areas->addItems(Gerente::areasDisponiveis($coletor_id));
        TTransaction::close();
    }

    public function onSave($param)
    {
        try
        {
            TTransaction::open('permission');
            $data = $this->form->getData();

            if (EscopoAcesso::restrito()) {
                $gerente = $this->salvarProprioAcesso($data, $param);
            } else {
                $gerente = $this->salvarCompleto($data, $param);
            }

            $this->carregarAreas((int) $gerente->coletor_id);
            $data->coletor_id = $gerente->coletor_id;
            $data->areas      = Gerente::areaIds((int) $gerente->coletor_id);
            $data->password   = '';
            $data->repassword = '';
            $this->form->setData($data);

            TTransaction::close();
            $pos_action = new TAction(['GerenteList', 'onReload']);
            new TMessage('info', TAdiantiCoreTranslator::translate('Record saved'), $pos_action);
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
            if (!empty($data)) {
                $this->carregarAreas(!empty($data->coletor_id) ? (int) $data->coletor_id : null);
                $this->form->setData($data);
            }
        }
    }

    /** Master/Administrador: dados, áreas, ativo, login e senha. */
    private function salvarCompleto(stdClass $data, array $param): Gerente
    {
        $this->form->validate();

        $user = new SystemUser;
        $gerente = null;
        if (!empty($data->coletor_id)) {
            $gerente = Gerente::find($data->coletor_id);
            if (!$gerente) {
                throw new BusinessException('Gerente não encontrado.');
            }
            if ($gerente->usuario_id) {
                // Gerente ligado a um usuário Master: o Administrador não pode trocar login/senha dele.
                GestaoUsuarios::exigirVisivel((int) $gerente->usuario_id);
                $user = new SystemUser($gerente->usuario_id);
            }
        }

        $this->aplicarLoginSenha($user, $data, $param);
        $user->name         = $data->nome;
        $user->email        = $data->login . '@zooloo.com';
        $user->frontpage_id = SystemUser::FRONTPAGE_ID;
        $user->active       = ($data->ativo ?? 'S') === 'S' ? 'Y' : 'N';
        $plain = $this->hashSenha($user);
        $user->store();
        if ($plain) {
            SystemUserOldPassword::register($user->id, $plain);
        }

        if (!$gerente) {
            $gerente = new Gerente;
        }
        $gerente->nome       = $data->nome;
        $gerente->ativo      = $data->ativo ?? 'S';
        $gerente->usuario_id = $user->id;
        $gerente->store();

        // Gerente inativo não segura área: pode ficar sem nenhuma, e as marcadas ficam soltas.
        $areas = (array) ($data->areas ?? []);
        if ($gerente->ativo === 'S' || array_filter($areas)) {
            Gerente::gravarAreas((int) $gerente->coletor_id, $areas);
        }
        if ($gerente->ativo !== 'S') {
            Gerente::desativar((int) $gerente->coletor_id);
        }

        // Garante o grupo Gerente sem tirar os outros grupos do usuário.
        if (!in_array(SystemGroup::GERENTE_GROUP_ID, $user->getSystemUserGroupIds(), false)) {
            $user->addSystemUserGroup(new SystemGroup(SystemGroup::GERENTE_GROUP_ID));
        }

        return $gerente;
    }

    /** Gerente: só o próprio cadastro, e só login e senha. */
    private function salvarProprioAcesso(stdClass $data, array $param): Gerente
    {
        $coletor_id = EscopoAcesso::coletorId();
        $gerente = $coletor_id ? Gerente::find($coletor_id) : null;
        if (!$gerente || !$gerente->usuario_id) {
            throw new BusinessException(EscopoAcesso::MSG_FORA);
        }
        if (!empty($data->coletor_id) && (int) $data->coletor_id !== $coletor_id) {
            throw new BusinessException(EscopoAcesso::MSG_FORA);
        }

        $user = new SystemUser($gerente->usuario_id);
        $this->aplicarLoginSenha($user, $data, $param);
        $plain = $this->hashSenha($user);
        $user->store();
        if ($plain) {
            SystemUserOldPassword::register($user->id, $plain);
        }

        $data->nome  = $gerente->nome;
        $data->ativo = $gerente->ativo;
        return $gerente;
    }

    /** Copia login e senha (texto puro em $user->password; hashSenha cifra). */
    private function aplicarLoginSenha(SystemUser $user, stdClass $data, array $param): void
    {
        $login = GestaoUsuarios::normalizarLogin($data->login ?? '');
        if ($login === '') {
            throw new Exception(TAdiantiCoreTranslator::translate('The field ^1 is required', _t('Login')));
        }
        GestaoUsuarios::exigirLoginLivre($login, $user->id ? (int) $user->id : null);
        $user->login = $data->login = $login;

        $senha = (string) ($data->password ?? '');
        if ($senha === '' && empty($user->id)) {
            throw new Exception(TAdiantiCoreTranslator::translate('The field ^1 is required', _t('Password')));
        }
        if ($senha !== '') {
            GestaoUsuarios::exigirTamanhoSenha($senha);
        }
        if ($senha !== '' && $senha !== (string) ($param['repassword'] ?? '')) {
            throw new Exception(_t('The passwords do not match'));
        }
        $user->password = $senha !== '' ? $senha : null;
    }

    /** @return string|null senha em texto (para o histórico) ou null se não mudou */
    private function hashSenha(SystemUser $user): ?string
    {
        $plain = $user->password;
        if (!$plain) {
            unset($user->password);
            return null;
        }
        if ($user->id) {
            SystemUserOldPassword::validate($user->id, $plain);
        }
        $user->password = password_hash($plain, PASSWORD_BCRYPT);
        return $plain;
    }

    public function onReload($param) {}

    public function onEdit($param)
    {
        try
        {
            $key = $param['key'] ?? null;
            if (EscopoAcesso::restrito()) {
                // Gerente só abre o próprio cadastro, qualquer que seja a key.
                $key = EscopoAcesso::coletorId();
                if (!$key) {
                    throw new BusinessException(EscopoAcesso::MSG_FORA);
                }
            }

            if ($key)
            {
                TTransaction::open('permission');
                $object = new Gerente($key);
                $object->login = $object->get_usuario()->login ?? '';
                $object->areas = Gerente::areaIds((int) $key);
                $this->carregarAreas((int) $key);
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

    public function onClose($param)
    {
        TScript::create("Template.closeRightPanel()");
    }
}
