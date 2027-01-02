<?php

use Adianti\Control\TPage;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Dialog\TMessage;

/** Site › Jogos gráficos: o que está ligado, com que retorno, e o que cada jogo devolveu de verdade nos últimos 30 dias. */
class SiteJogoList extends TPage
{
    protected $datagrid;
    protected $loaded;

    public function __construct()
    {
        parent::__construct();
        $this->datagrid = TelaSite::grade(['nome' => 'Jogo', 'situacao' => 'Situação', 'retorno' => 'Retorno', 'limites' => 'Aposta', 'teto' => 'Prêmio máximo', 'versao' => 'Versão',
            'rodadas' => 'Rodadas em 30 dias', 'apostado' => 'Apostado', 'pago' => 'Pago', 'observado' => 'Retorno observado']);
        $editar = new TDataGridAction(['SiteJogoForm', 'onEditar']);
        $editar->setLabel('Configurar');
        $editar->setImage('far:edit blue');
        $editar->setField('jogo');
        $this->datagrid->addAction($editar);
        $this->datagrid->createModel();

        $quadro = new TPanelGroup('Jogos gráficos');
        $quadro->add($this->datagrid)->style = 'overflow-x:auto';
        $quadro->addFooter('O retorno observado oscila: com poucas rodadas, um prêmio alto muda tudo. Só conta rodada encerrada.');
        $caixa = TelaSite::moldura(__CLASS__);
        $caixa->add($quadro);
        parent::add($caixa);
    }

    public function onReload($param = [])
    {
        $this->loaded = true;
        try {
            OperadorSite::exigir();
            [$jogos, $totais] = SiteBanco::painel(fn (PDO $c) => [
                JogoConfig::todos($c),
                $c->query("SELECT jogo, count(*) AS rodadas, sum(aposta_centavos) AS apostado, sum(premio_centavos) AS pago FROM rodada
                            WHERE encerrado_em > now() - interval '30 days' GROUP BY jogo")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC),
            ]);
            $this->datagrid->clear();
            foreach ($jogos as $j) {
                $t = $totais[$j['jogo']] ?? ['rodadas' => 0, 'apostado' => 0, 'pago' => 0];
                $this->datagrid->addItem((object) [
                    'jogo' => $j['jogo'], 'nome' => $j['nome'], 'situacao' => $j['ativo'] ? 'Ligado' : 'Desligado', 'retorno' => TelaSite::reais($j['retorno']) . '%',
                    'limites' => Carteira::reais($j['minimo_centavos']) . ' a ' . Carteira::reais($j['maximo_centavos']), 'teto' => Carteira::reais($j['premio_maximo_centavos']),
                    'versao' => $j['versao'], 'rodadas' => $t['rodadas'], 'apostado' => Carteira::reais((int) $t['apostado']), 'pago' => Carteira::reais((int) $t['pago']),
                    'observado' => $t['apostado'] > 0 ? TelaSite::reais((int) round($t['pago'] * 10000 / $t['apostado'])) . '%' : '',
                ]);
            }
        } catch (Exception $e) {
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
}
