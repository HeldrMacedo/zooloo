<?php

use Adianti\Control\TAction;
use Adianti\Control\TPage;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TNumeric;
use Adianti\Wrapper\BootstrapFormBuilder;

/** Site › Jogos gráficos › Configurar: tudo o que define chance, prêmio e limite de um jogo (`JogoConfig`). */
class SiteJogoForm extends TPage
{
    /** Números inteiros da regra, de qualquer jogo. */
    private const INTEIROS = [
        'sorteados' => 'Bichos que saem', 'escolhas_max' => 'Máximo de bichos escolhidos', 'bombas_min' => 'Mínimo de bombas', 'bombas_max' => 'Máximo de bombas',
        'cartas' => 'Cartas por rodada, uma por prêmio', 'palpites_max' => 'Máximo de palpites por rodada',
        'dobra_ms' => 'Tempo para o multiplicador dobrar, em milésimos de segundo',
    ];
    private const VALORES = ['minimo' => 'Aposta mínima', 'maximo' => 'Aposta máxima', 'premio_maximo' => 'Prêmio máximo por rodada'];

    protected $form;
    protected TVBox $caixa;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->caixa = TelaSite::moldura('SiteJogoList');
        parent::add($this->caixa);
    }

    public function onEditar($param)
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            $nome = is_string($param['jogo'] ?? null) ? $param['jogo'] : '';
            $this->montar(SiteBanco::painel(fn (PDO $c) => JogoConfig::um($c, $nome)));
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function onSave($param)
    {
        $this->loaded = true;
        $atual = null;
        try {
            OperadorSite::exigir();
            OperadorSite::exigirFormulario($param);
            $nome = is_string($param['jogo'] ?? null) ? $param['jogo'] : '';
            $atual = SiteBanco::painel(fn (PDO $c) => JogoConfig::um($c, $nome));
            JogoConfig::salvar($nome, self::daTela($param, $atual), (int) ($param['versao'] ?? 0));
            $this->montar(SiteBanco::painel(fn (PDO $c) => JogoConfig::um($c, $nome)));
            new TMessage('info', 'Jogo salvo. Vale para rodada nova; a que já começou termina com a regra antiga.');
        } catch (Exception $e) {
            if ($atual !== null) {
                $this->montar($atual, $param); // o que a pessoa digitou
            }
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }

    public function show()
    {
        if (!$this->loaded) {
            $this->onEditar($_GET);
        }
        parent::show();
    }

    /** @param array<string, mixed> $j @return array<string, string> a configuração nos campos da tela */
    public static function paraTela(array $j): array
    {
        $regra = $j['regra'];
        $tela = [
            'jogo' => $j['jogo'], 'versao' => (string) $j['versao'], 'ativo' => $j['ativo'] ? 'S' : 'N', 'retorno' => TelaSite::reais($j['retorno']),
            'minimo' => TelaSite::reais($j['minimo_centavos']), 'maximo' => TelaSite::reais($j['maximo_centavos']), 'premio_maximo' => TelaSite::reais($j['premio_maximo_centavos']),
        ] + array_map('strval', array_intersect_key($regra, self::INTEIROS));
        if (isset($regra['modalidades'])) {
            foreach (array_keys(JogoCartas::MODALIDADES) as $m) {
                $tela["mod_{$m}"] = in_array($m, $regra['modalidades'], true) ? 'S' : 'N';
            }
        }
        if (isset($regra['premios'])) {
            $tela['valores'] = implode('; ', array_map(TelaSite::reais(...), $regra['valores']));
            foreach ($regra['premios'] as $i => $p) {
                $n = $i + 1;
                $tela += ["bicho_{$n}" => (string) $p['bicho'], "premio_{$n}" => TelaSite::reais($p['multiplicador']), "chance_{$n}" => number_format($p['chance'] / 10000, 4, ',', '')];
            }
        }
        return $tela;
    }

    /**
     * @param array<mixed> $param
     * @param array<string, mixed> $atual
     * @return array{ativo: bool, retorno: int, minimo_centavos: int, maximo_centavos: int, premio_maximo_centavos: int, regra: array<string, mixed>}
     */
    private static function daTela(array $param, array $atual): array
    {
        if (!in_array($param['ativo'] ?? null, ['S', 'N'], true)) {
            throw new BusinessException('Jogo ligado: escolha Sim ou Não.');
        }
        $regra = $atual['regra'];
        if ($atual['jogo'] !== 'roleta') { // a roleta para sempre em um bicho
            foreach (array_keys(array_intersect_key($regra, self::INTEIROS)) as $campo) {
                $regra[$campo] = preg_match('/^\d{1,6}$/D', trim((string) ($param[$campo] ?? ''))) ? (int) $param[$campo] : null;
            }
        }
        if (isset($regra['modalidades'])) {
            $regra['modalidades'] = array_values(array_filter(array_keys(JogoCartas::MODALIDADES), fn (string $m) => ($param["mod_{$m}"] ?? '') === 'S'));
        }
        $valores = null;
        if (isset($regra['premios'])) {
            $valores = array_map(TelaSite::centavos(...), explode(';', (string) ($param['valores'] ?? '')));
            sort($valores);
            $regra = ['valores' => $valores, 'premios' => self::premios($param)];
        }
        return [
            'ativo' => $param['ativo'] === 'S', 'retorno' => TelaSite::centavos($param['retorno'] ?? null),
            'minimo_centavos' => $valores ? $valores[0] : TelaSite::centavos($param['minimo'] ?? null),
            'maximo_centavos' => $valores ? end($valores) : TelaSite::centavos($param['maximo'] ?? null),
            'premio_maximo_centavos' => TelaSite::centavos($param['premio_maximo'] ?? null), 'regra' => $regra,
        ];
    }

    /** Linhas em branco ficam de fora. @param array<mixed> $param @return list<array{bicho: int, multiplicador: int, chance: int}> */
    private static function premios(array $param): array
    {
        $premios = [];
        for ($n = 1; $n <= JogoRaspadinha::PREMIOS_MAX; $n++) {
            [$bicho, $premio, $chance] = array_map(fn (string $campo) => trim((string) ($param["{$campo}_{$n}"] ?? '')), ['bicho', 'premio', 'chance']);
            if ($bicho . $premio . $chance === '') {
                continue;
            }
            if (!preg_match('/^(\d{1,3})(?:,(\d{1,4}))?$/D', $chance, $m)) {
                throw new BusinessException("Chance do prêmio {$n}: informe em porcentagem, como 1,5.");
            }
            $premios[] = ['bicho' => (int) $bicho, 'multiplicador' => TelaSite::centavos($premio), 'chance' => (int) ($m[1] . str_pad($m[2] ?? '', 4, '0'))];
        }
        return $premios;
    }

    /** @param array<string, mixed> $j @param array<mixed>|null $digitado */
    private function montar(array $j, ?array $digitado = null): void
    {
        $regra = $j['regra'];
        $this->form = new BootstrapFormBuilder('form_site_jogo');
        $this->form->setFormTitle($j['nome']);
        $this->form->addFields([new THidden('jogo'), new THidden('versao'), new THidden('token')]);
        $linha = function (string $rotulo, object $campo): void {
            $campo->setSize('100%');
            $this->form->addFields([new TLabel($rotulo)], [$campo], [], []);
        };
        $simNao = function (string $nome): TCombo {
            $campo = new TCombo($nome);
            $campo->addItems(['S' => 'Sim', 'N' => 'Não']);
            $campo->setDefaultOption(false);
            return $campo;
        };
        $linha('Jogo ligado', $simNao('ativo'));
        $linha('Retorno, em % do apostado', new TNumeric('retorno', 2, ',', '.'));
        foreach (isset($regra['premios']) ? ['premio_maximo' => self::VALORES['premio_maximo']] : (isset($regra['cartas']) ? ['premio_maximo' => 'Prêmio máximo de cada carta'] : []) + self::VALORES as $nome => $rotulo) {
            $linha("{$rotulo}, em R$", new TNumeric($nome, 2, ',', '.'));
        }
        foreach ($j['jogo'] === 'roleta' ? [] : array_intersect_key(self::INTEIROS, $regra) as $nome => $rotulo) {
            $campo = new TEntry($nome);
            $campo->setMask('999999');
            $linha($rotulo, $campo);
        }
        foreach (isset($regra['modalidades']) ? JogoCartas::MODALIDADES : [] as $m => $dados) {
            $linha($dados[2], $simNao("mod_{$m}"));
        }
        if (isset($regra['premios'])) {
            $linha('Valores da cartela, em R$, separados por ponto e vírgula', new TEntry('valores'));
            $this->form->addContent([new TLabel('Prêmios: o número do bicho, quantas vezes a aposta paga e a chance. O servidor ajusta as chances, na mesma proporção, para dar o retorno acima. Linha em branco não conta.')]);
            for ($n = 1; $n <= JogoRaspadinha::PREMIOS_MAX; $n++) {
                $campos = [new TEntry("bicho_{$n}"), new TNumeric("premio_{$n}", 2, ',', '.'), new TEntry("chance_{$n}")];
                foreach ($campos as $campo) {
                    $campo->setSize('100%');
                }
                $this->form->addFields([new TLabel("Prêmio {$n}: bicho")], [$campos[0]], [new TLabel('Vezes a aposta')], [$campos[1]], [new TLabel('Chance, em %')], [$campos[2]]);
            }
        }
        $this->form->setData((object) (['token' => OperadorSite::token()] + array_intersect_key($digitado ?? [], self::paraTela($j) + $this->form->getFields()) + self::paraTela($j)));
        $this->form->addAction('Salvar', new TAction([$this, 'onSave']), 'far:save')->class = 'btn btn-sm btn-primary';
        $this->form->addActionLink('Voltar', new TAction(['SiteJogoList', 'onReload']), 'fas:arrow-left');
        $this->caixa->add($this->form);

        $this->caixa->add(TelaSite::tabela("Chances e prêmios que o site mostra (versão {$j['versao']})", ['nome' => 'Opção', 'chance' => 'Chance', 'paga' => 'Paga', 'retorno' => 'Retorno real', 'maximo' => 'Aposta máxima'], array_map(fn (array $o) => [
            'nome' => $o['nome'], 'chance' => '1 em ' . number_format($o['total'] / $o['casos'], 2, ',', '.'), 'paga' => Jogos::vezes($o['multiplicador']),
            'retorno' => number_format($o['casos'] / $o['total'] * $o['multiplicador'], 2, ',', '.') . '%',
            'maximo' => Carteira::reais(JogoConfig::maximo($j, $o['multiplicador'])),
        ], Jogos::de($j['jogo'])->opcoes($regra, $j['retorno']))));
    }
}
