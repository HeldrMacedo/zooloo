<?php

use Adianti\Database\TRecord;
use Adianti\Database\TTransaction;
use Adianti\Widget\Dialog\TMessage;

class Parametros extends TRecord
{
    const TABLENAME = 'cfg_parametros';
    const PRIMARYKEY = 'parametros_id';
    const IDPOLICY = 'max';

    public function __construct($id = null, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('nome_banca');
        parent::addAttribute('cnpj');
        parent::addAttribute('telefone');
        parent::addAttribute('cidade');
        parent::addAttribute('estado');
        parent::addAttribute('site');
        parent::addAttribute('email');
        parent::addAttribute('mensagem_01');
        parent::addAttribute('mensagem_02');
        parent::addAttribute('mensagem_03');
        parent::addAttribute('mensagem_04');
        parent::addAttribute('mensagem_05');
        parent::addAttribute('valor_milhar_brinde');
        parent::addAttribute('valor_bilhetinho');
        parent::addAttribute('ativo_bilhetinho');
        parent::addAttribute('ativo_modalidade');
        parent::addAttribute('qtde_num_mi');
        parent::addAttribute('qtde_num_ci');
        parent::addAttribute('qtde_num_mci');
        parent::addAttribute('ativo_instantaneo');
        parent::addAttribute('ativo_quininha');
        parent::addAttribute('ativo_seninha');
        parent::addAttribute('ativo_lotinha');
        parent::addAttribute('ativo_jb');
        parent::addAttribute('sena_inc_quina');
        parent::addAttribute('sena_inc_quadra');
        parent::addAttribute('quina_inc_quadra');
        parent::addAttribute('quina_inc_terno');
        parent::addAttribute('limite_extracao');
        parent::addAttribute('ativo_milharpremiada');
        parent::addAttribute('valor_milharpremiada');
        parent::addAttribute('coleta_data_inicio');
        parent::addAttribute('app_versao_minima');
        parent::addAttribute('app_versao_atual');
        parent::addAttribute('app_url_apk');
        parent::addAttribute('dias_prazo_premio');
        parent::addAttribute('modo_resultado_instantaneo');
    }

    /** A única linha de cfg_parametros (ou null se a banca ainda não cadastrou). Exige transação aberta. */
    public static function unica(): ?Parametros
    {
        $linha = self::where('parametros_id', '>', 0)->orderBy('parametros_id')->first();
        return $linha ?: null;
    }

    /**
     * Telas de Quininha/Seninha/Lotinha não cadastram nem lançam com cfg_parametros.ativo_<jogo> = 'N'
     * (o legado bloqueia a rota: AuthQuininhaGuard). Exige transação aberta.
     */
    public static function exigirJogoLigado(int $filtroBanca): void
    {
        if (ModalidadeRestService::jogoDesligado(TTransaction::get(), $filtroBanca))
        {
            throw new BusinessException(ModalidadeRestService::nomeDoJogo($filtroBanca) . ' está desligada em Parâmetros do Sistema.');
        }
    }

    /** Aviso ao abrir a tela, com transação própria (construtor das telas). */
    public static function avisarJogoDesligado(int $filtroBanca): void
    {
        try
        {
            TTransaction::open('permission');
            self::exigirJogoLigado($filtroBanca);
            TTransaction::close();
        }
        catch (BusinessException $e)
        {
            TTransaction::rollback();
            new TMessage('warning', $e->getMessage());
        }
    }

    /**
     * Grava só as colunas $campos, lidas de $dados, na única linha de cfg_parametros.
     *
     * Duas telas editam a mesma linha (ParametrosForm e ParametrosSistemaForm), cada uma com as
     * suas colunas. O UPDATE leva apenas $campos: o resto do POST (forjado ou não) e as colunas da
     * outra tela ficam intocados. O id do POST é ignorado; vale sempre a linha existente.
     *
     * @param bool $criar se não existe linha: true cria (tela da banca), false lança exceção
     */
    public static function gravarCampos(array $campos, object $dados, bool $criar): Parametros
    {
        $existente = self::unica();
        if (!$existente && !$criar) {
            throw new Exception('Cadastre os Parâmetros primeiro (Configurações › Parâmetros).');
        }

        $registro = new Parametros;
        if ($existente) {
            $registro->parametros_id = $existente->parametros_id;
        }
        foreach ($campos as $campo) {
            $registro->$campo = $dados->$campo ?? null;
        }
        $registro->store();
        return $registro;
    }
}