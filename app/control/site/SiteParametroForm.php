<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TNumeric;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Site › Parâmetros: abrir e fechar, limites e loterias (`SiteParametro`). */
class SiteParametroForm extends TPage
{
    protected $form;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->form = new BootstrapFormBuilder('form_site_parametro');
        $this->form->setFormTitle('Parâmetros do site');
        $this->form->addFields([new THidden('versao'), $token = new THidden('token')]);

        $token->setValue(OperadorSite::token());

        $campos = [];
        foreach (SiteParametro::SIM_NAO as $chave => $rotulo) {
            $campos[$chave] = $campo = new TCombo($chave);
            $campo->addItems(['S' => 'Sim', 'N' => 'Não']);
            $campo->setDefaultOption(false);
            $campo->setSize('100%');
        }
        foreach (SiteParametro::VALORES as $chave => $rotulo) {
            $campos[$chave] = $campo = new TNumeric($chave, 2, ',', '.');
            $campo->setSize('100%');
        }
        foreach (array_keys(SiteParametro::CONTATOS) as $chave) {
            $campos[$chave] = $campo = new TEntry($chave);
            $campo->setSize('100%');
        }
        $campos['suporte_email']->setMaxLength(120);
        $campos[SiteParametro::PRAZO] = $prazo = new TEntry(SiteParametro::PRAZO);
        $prazo->setMask('99');
        $prazo->setSize('100%');
        $vendedor = new TEntry('vendedor');
        $vendedor->setEditable(false);
        $vendedor->setSize('100%');

        $rotulos = SiteParametro::SIM_NAO + SiteParametro::VALORES + SiteParametro::CONTATOS + [SiteParametro::PRAZO => 'Prazo do saque, em dias úteis'];
        $par = fn (string $a, ?string $b = null) => $this->form->addFields(
            [new TLabel($rotulos[$a])],
            [$campos[$a]],
            $b === null ? [] : [new TLabel($rotulos[$b])],
            $b === null ? [] : [$campos[$b]]
        );
        $this->form->addContent(['<h5>Funcionamento</h5>']);
        $this->form->addContent([new TLabel('Só o Master abre o site ou os depósitos. Fechar é livre para os dois perfis. Com os depósitos abertos, entra dinheiro real.')]);
        $par('site_aberto', 'deposito_aberto');
        $this->form->addContent(['<h5>Loterias</h5>']);
        $par('aposta_quininha', 'aposta_seninha');
        $par('aposta_lotinha');
        $this->form->addContent(['<h5>Limites</h5>']);
        $par('deposito_minimo', 'deposito_maximo');
        $par('deposito_dia');
        $par('saque_minimo', 'saque_dia');
        $par(SiteParametro::PRAZO);
        $this->form->addContent(['<h5>Contato do suporte</h5>']);
        $this->form->addContent([new TLabel('Aparece para todos na tela Suporte do site, inclusive para quem não consegue entrar. Em branco, não aparece.')]);
        $par('suporte_email', 'suporte_telefone');
        $this->form->addContent(['<h5>Banca</h5>']);
        $this->form->addFields([new TLabel('Vendedor do site')], [$vendedor], [], []);
        $salvar = $this->form->addAction('Salvar', new TAction([$this, 'onSave']), 'far:save');
        $salvar->class = 'btn btn-sm btn-primary';

        $caixa = TelaSite::moldura(__CLASS__);
        $caixa->add($this->form);
        parent::add($caixa);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            [$atual, $vendedor] = SiteBanco::painel(fn (PDO $c) => [
                SiteParametro::ler($c),
                SiteBanco::linha($c, "SELECT v.vendedor_id || ' - ' || v.nome AS vendedor FROM parametro p JOIN public.cad_vendedor v ON v.vendedor_id::text = p.valor WHERE p.chave = 'aposta_vendedor'"),
            ]);
            $this->form->setData((object) (self::paraTela($atual) + ['versao' => SiteParametro::versao($atual), 'vendedor' => $vendedor['vendedor'] ?? 'Não cadastrado', 'token' => OperadorSite::token()]));
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function onSave($param)
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            OperadorSite::exigirFormulario($param);
            $novos = [];
            foreach ([...array_keys(SiteParametro::SIM_NAO), ...array_keys(SiteParametro::CONTATOS), SiteParametro::PRAZO] as $chave) {
                $novos[$chave] = is_string($param[$chave] ?? null) ? trim($param[$chave]) : '';
            }
            foreach (array_keys(SiteParametro::VALORES) as $chave) {
                $novos[$chave] = (string) TelaSite::centavos($param[$chave] ?? null);
            }
            $novos['suporte_telefone'] = (string) preg_replace('/[\s().-]/', '', $novos['suporte_telefone']);
            SiteParametro::salvar($novos, is_string($param['versao'] ?? null) ? $param['versao'] : '');
            $this->onReload();
            new TMessage('info', 'Parâmetros salvos.');
        } catch (Exception $e) {
            $this->form->setData((object) $param); // o que a pessoa digitou
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function show()
    {
        if (!$this->loaded) {
            $this->onReload();
        }
        parent::show();
    }

    /** @param array<string, string> $valores @return array<string, string> centavos em reais */
    public static function paraTela(array $valores): array
    {
        return array_map(TelaSite::reais(...), array_map('intval', array_intersect_key($valores, SiteParametro::VALORES))) + $valores;
    }
}
