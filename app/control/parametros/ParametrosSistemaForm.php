<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Database\TTransaction;
use Adianti\Validator\TRequiredValidator;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TForm;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TNumeric;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Administração › Parâmetros do Sistema (só Master; aberto por ParametrosSistemaList): jogos ligados, regras de Quininha/Seninha,
 * Milhar Premiada, coleta, prazo de prêmio e versão do app. Edita a mesma linha de
 * cfg_parametros que ParametrosForm (dados da banca), mas só as colunas de CAMPOS.
 * Coluna nova em cfg_parametros entra aqui, a não ser que seja dado da banca.
 */
class ParametrosSistemaForm extends TPage
{
    /** Colunas de cfg_parametros que esta tela edita. */
    public const CAMPOS = [
        'ativo_modalidade', 'ativo_bilhetinho', 'ativo_instantaneo', 'ativo_quininha', 'ativo_seninha',
        'ativo_lotinha', 'ativo_jb', 'limite_extracao', 'sena_inc_quina', 'sena_inc_quadra',
        'quina_inc_quadra', 'quina_inc_terno', 'ativo_milharpremiada', 'valor_milharpremiada',
        'valor_bilhetinho', 'coleta_data_inicio', 'dias_prazo_premio', 'app_versao_minima',
        'app_versao_atual', 'app_url_apk', 'modo_resultado_instantaneo',
    ];

    private const SIM_NAO = [
        'ativo_jb'             => 'Jogo do Bicho',
        'ativo_modalidade'     => 'Modalidades',
        'ativo_bilhetinho'     => 'Bilhetinho',
        'ativo_instantaneo'    => 'Instantâneo',
        'ativo_quininha'       => 'Quininha',
        'ativo_seninha'        => 'Seninha',
        'ativo_lotinha'        => 'Lotinha',
        'limite_extracao'      => 'Limite por extração',
        'sena_inc_quina'       => 'Sena inclui Quina',
        'sena_inc_quadra'      => 'Sena inclui Quadra',
        'quina_inc_quadra'     => 'Quina inclui Quadra',
        'quina_inc_terno'      => 'Quina inclui Terno',
        'ativo_milharpremiada' => 'Milhar Premiada ativa',
    ];

    /** Como o app mostra o resultado da venda instantânea (cfg_parametros.modo_resultado_instantaneo). */
    public const MODOS_RESULTADO = ['N' => 'Pule direto', 'C' => 'Cartas', 'A' => 'Cartas com revelação'];

    /** Maior integer do PostgreSQL (app_versao_* em cfg_parametros). */
    private const VERSAO_MAXIMA = 2147483647;

    protected $form;

    public function __construct()
    {
        parent::__construct();
        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_parametros_sistema');
        $this->form->setFormTitle('Parâmetros do Sistema');
        $this->form->enableClientValidation();

        $id = new TEntry('parametros_id');
        $id->setSize('50%');
        $id->setEditable(false);

        $combos = [];
        foreach (self::SIM_NAO as $campo => $label) {
            $combo = new TCombo($campo);
            $combo->addItems(['S' => 'Sim', 'N' => 'Não']);
            $combo->setSize('100%');
            $combo->addValidation($label, new TRequiredValidator);
            $combos[$campo] = $combo;
        }

        // Só faz sentido com o instantâneo ligado: o combo some quando ativo_instantaneo = N.
        $modo_resultado = new TCombo('modo_resultado_instantaneo');
        $modo_resultado->setDefaultOption(false); // sem opção vazia: escondido, travaria o salvar
        $modo_resultado->addItems(self::MODOS_RESULTADO);
        $modo_resultado->setSize('100%');
        $modo_resultado->addValidation('Resultado do instantâneo', new TRequiredValidator);
        $combos['ativo_instantaneo']->setChangeAction(new TAction([__CLASS__, 'onChangeInstantaneo']));

        $valor_milharpremiada = new TNumeric('valor_milharpremiada', 2, ',', '.');
        $valor_bilhetinho     = new TNumeric('valor_bilhetinho', 2, ',', '.');

        // Coleta: saldo do ponto só soma movimento a partir desta data (antes foi acertado fora).
        $coleta_data_inicio = new TDate('coleta_data_inicio');
        $coleta_data_inicio->setMask('dd/mm/yyyy');
        $coleta_data_inicio->setDatabaseMask('yyyy-mm-dd');

        // Pagamento de prêmio: dias após o sorteio em que o prêmio ainda pode ser pago.
        $dias_prazo_premio = new TEntry('dias_prazo_premio');

        // Atualização do app (versionCode do Android). Mínima vazia = sem bloqueio de venda.
        $app_versao_minima = new TEntry('app_versao_minima');
        $app_versao_atual  = new TEntry('app_versao_atual');
        $app_url_apk       = new TEntry('app_url_apk');
        $app_url_apk->placeholder = 'https://.../download/zooloo-12.apk';

        foreach ([$valor_milharpremiada, $valor_bilhetinho, $coleta_data_inicio, $dias_prazo_premio,
                  $app_versao_minima, $app_versao_atual, $app_url_apk] as $campo) {
            $campo->setSize('100%');
        }

        $label = fn (string $campo) => new TLabel(self::SIM_NAO[$campo]);

        $this->form->addFields([new TLabel('ID')], [$id]);

        $this->form->addContent(['<h5>Jogos ligados</h5>']);
        $this->form->addFields([$label('ativo_jb')], [$combos['ativo_jb']], [$label('ativo_modalidade')], [$combos['ativo_modalidade']]);
        $this->form->addFields([$label('ativo_bilhetinho')], [$combos['ativo_bilhetinho']], [$label('ativo_instantaneo')], [$combos['ativo_instantaneo']]);
        $this->form->addFields([$label('ativo_quininha')], [$combos['ativo_quininha']], [$label('ativo_seninha')], [$combos['ativo_seninha']]);
        $this->form->addFields([$label('ativo_lotinha')], [$combos['ativo_lotinha']], [$label('limite_extracao')], [$combos['limite_extracao']]);
        $this->form->addFields([new TLabel('Resultado do instantâneo')], [$modo_resultado]);
        $this->form->addFields([new TLabel('Valor Bilhetinho')], [$valor_bilhetinho]);

        $this->form->addContent(['<h5>Quininha / Seninha</h5>']);
        $this->form->addFields([$label('sena_inc_quina')], [$combos['sena_inc_quina']], [$label('sena_inc_quadra')], [$combos['sena_inc_quadra']]);
        $this->form->addFields([$label('quina_inc_quadra')], [$combos['quina_inc_quadra']], [$label('quina_inc_terno')], [$combos['quina_inc_terno']]);

        $this->form->addContent(['<h5>Milhar Premiada</h5>']);
        $this->form->addFields([$label('ativo_milharpremiada')], [$combos['ativo_milharpremiada']], [new TLabel('Valor Milhar Premiada')], [$valor_milharpremiada]);

        $this->form->addContent(['<h5>Coleta e prêmios</h5>']);
        $this->form->addFields([new TLabel('Início da coleta (saldo dos pontos)')], [$coleta_data_inicio], [new TLabel('Prazo para pagar prêmio (dias)')], [$dias_prazo_premio]);

        $this->form->addContent(['<h5>App</h5>']);
        $this->form->addFields([new TLabel('Versão mínima do app (bloqueia venda)')], [$app_versao_minima], [new TLabel('Versão atual do app')], [$app_versao_atual]);
        $this->form->addFields([new TLabel('URL do APK')], [$app_url_apk]);

        $btn = $this->form->addAction(_t('Save'), new TAction([$this, 'onSave']), 'far:save');
        $btn->class = 'btn btn-sm btn-primary';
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

            // Versão do app: vazio grava NULL (sem bloqueio / sem valor).
            foreach (['app_versao_minima', 'app_versao_atual', 'app_url_apk'] as $campo) {
                $data->$campo = trim((string) $data->$campo);
                if ($data->$campo === '') $data->$campo = null;
            }

            // TNumericValidator rejeita vazio, e esses campos são opcionais: valida aqui.
            foreach (['app_versao_minima' => 'Versão mínima do app', 'app_versao_atual' => 'Versão atual do app'] as $campo => $label) {
                if ($data->$campo === null) continue;
                if (!ctype_digit($data->$campo) || (int) $data->$campo < 1 || (int) $data->$campo > self::VERSAO_MAXIMA) {
                    throw new Exception("O campo {$label} deve ser numérico, de 1 a " . self::VERSAO_MAXIMA . '.');
                }
            }

            if (!empty($data->app_versao_minima) && !empty($data->app_versao_atual)
                && (int) $data->app_versao_minima > (int) $data->app_versao_atual) {
                throw new Exception('A versão mínima do app não pode ser maior que a versão atual.');
            }

            if (!ctype_digit((string) $data->dias_prazo_premio) || (int) $data->dias_prazo_premio < 1 || (int) $data->dias_prazo_premio > 3650) {
                throw new Exception('O prazo para pagar prêmio deve ser um número de dias maior que zero e até 3650.');
            }

            foreach (['coleta_data_inicio', 'valor_bilhetinho', 'valor_milharpremiada'] as $campo) {
                if (isset($data->$campo) && trim((string) $data->$campo) === '') $data->$campo = null;
            }

            if (!array_key_exists((string) $data->modo_resultado_instantaneo, self::MODOS_RESULTADO)) {
                throw new Exception('Resultado do instantâneo inválido.');
            }

            // Quem cria a linha é a tela da banca (nome_banca é obrigatório).
            $object = Parametros::gravarCampos(self::CAMPOS, $data, false);

            $data = new stdClass;
            $data->parametros_id = $object->parametros_id;
            TForm::sendData('form_parametros_sistema', $data);

            TTransaction::close();
            new TMessage('info', TAdiantiCoreTranslator::translate('Record saved'), new TAction(['ParametrosSistemaList', 'onReload']));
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
            $this->form->clear();
            TTransaction::open('permission');
            $existing = Parametros::unica();
            TTransaction::close();

            if (!$existing) {
                new TMessage('warning', 'Cadastre os Parâmetros primeiro (Configurações › Parâmetros).');
                return;
            }
            $this->form->setData($existing);
            self::onChangeInstantaneo(['ativo_instantaneo' => $existing->ativo_instantaneo]);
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

    /** Mostra o modo do resultado só com o instantâneo ligado. */
    public static function onChangeInstantaneo($param)
    {
        if (($param['ativo_instantaneo'] ?? 'N') === 'N') {
            BootstrapFormBuilder::hideField('form_parametros_sistema', 'modo_resultado_instantaneo');
        } else {
            BootstrapFormBuilder::showField('form_parametros_sistema', 'modo_resultado_instantaneo');
        }
    }
}
