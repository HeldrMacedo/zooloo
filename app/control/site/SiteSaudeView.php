<?php

use Adianti\Control\TPage;
use Adianti\Widget\Base\TElement;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Dialog\TMessage;

/** Site › Saúde: tarefas agendadas, conferência da carteira, erros e tempo das telas. Renova sozinha a cada minuto. */
class SiteSaudeView extends TPage
{
    protected $loaded;

    public function onReload($param = [])
    {
        if ($this->loaded) {
            return; // pelo endereço, o framework chama de novo ao mostrar
        }
        $this->loaded = true;
        try {
            $caixa = TelaSite::moldura(__CLASS__);
            $q = SiteSaude::quadro();
            $caixa->add(self::alertas($q['alertas']));
            $caixa->add(TelaSite::tabela('Tarefas agendadas', ['rotulo' => 'Tarefa', 'rodou' => 'Última execução', 'falhas' => 'Falhas ou diferenças'], array_map(
                fn ($t) => $t + ['rodou' => $t['rodou_em'] === null ? 'Nunca' : TelaSite::hora($t['rodou_em'])],
                $q['tarefas']
            )));
            $caixa->add(TelaSite::tabela('Conferência da carteira' . ($q['conferencia']['conferida_em'] === null ? '' : ', feita em ' . TelaSite::hora($q['conferencia']['conferida_em'])), ['tipo' => 'Tipo', 'texto' => 'O que conferir'], [
                ...array_map(fn ($t) => ['tipo' => 'Diferença', 'texto' => $t], $q['conferencia']['diferencas']),
                ...array_map(fn ($t) => ['tipo' => 'Pendência', 'texto' => $t], $q['conferencia']['pendencias']),
            ]));
            $caixa->add(TelaSite::tabela('Erros por hora, últimas 24 horas', ['hora' => 'Hora', 'origem' => 'Onde', 'contagem' => 'Quantos'], array_map(
                fn ($e) => ['hora' => TelaSite::hora($e['hora'])] + $e,
                $q['erros']
            )));
            $m = $q['medicoes'];
            $segundos = fn (?int $ms) => $ms === null ? 'Sem dado' : number_format($ms / 1000, 2, ',', '.') . ' s';
            $caixa->add(TelaSite::tabela('Uso real, últimos 7 dias', ['item' => 'Medida', 'valor' => 'Percentil 75', 'meta' => 'Meta'], [
                ['item' => 'LCP, maior conteúdo na tela', 'valor' => $segundos($m['lcp_ms']), 'meta' => 'até 2,5 s'],
                ['item' => 'INP, resposta ao toque', 'valor' => $m['inp_ms'] === null ? 'Sem dado' : "{$m['inp_ms']} ms", 'meta' => 'até 200 ms'],
                ['item' => 'CLS, estabilidade da tela', 'valor' => $m['cls'] === null ? 'Sem dado' : number_format($m['cls'], 2, ',', '.'), 'meta' => 'até 0,1'],
                ['item' => 'Visitas medidas', 'valor' => $m['visitas'], 'meta' => ''],
            ]));
            $caixa->add(TelaSite::tabela('Avisos, últimas 24 horas', ['item' => 'O quê', 'valor' => 'Quantos'], [
                ['item' => 'E-mails não enviados', 'valor' => $q['avisos']['email_falhou']],
                ['item' => 'Entradas recusadas', 'valor' => $q['avisos']['entrada_recusada']],
            ]));
        } catch (BusinessException $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
            return;
        } catch (Exception $e) {
            error_log('SiteSaudeView: ' . SiteAuditoria::resumir($e));
            $caixa->add(self::alertas(['Não foi possível ler a saúde do site. Nova tentativa em um minuto.']));
        }
        parent::add($caixa);
        // Só enquanto a tela estiver aberta. Repete mesmo que uma leitura falhe.
        TScript::create("clearInterval(window.__siteSaude);window.__siteSaude=setInterval(function(){if(document.getElementById('site_saude'))__adianti_load_page('index.php?class=SiteSaudeView&method=onReload&register_state=false');else clearInterval(window.__siteSaude);},60000);");
    }

    public function show()
    {
        if (!$this->loaded) {
            $this->onReload();
        }
        parent::show();
    }

    /** Alertas em aberto, para o aviso que aparece em qualquer tela do painel (`Template.vigiarSite`). */
    public static function onAlertas($param = [])
    {
        try {
            echo json_encode(SiteSaude::ocorrencias(), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);
        } catch (BusinessException $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        } catch (Exception $e) {
            error_log('SiteSaudeView: ' . SiteAuditoria::resumir($e));
            echo json_encode(['leitura' => 'Não foi possível ler a saúde do site.']);
        }
    }

    /** @param array<string> $alertas */
    private static function alertas(array $alertas): TElement
    {
        $quadro = new TElement('div');
        $quadro->id = 'site_saude';
        $quadro->role = 'status';
        $quadro->class = $alertas === [] ? 'zoo-note mb-3' : 'zoo-alert zoo-alert-danger mb-3';
        $quadro->add('<h5>Saúde do site</h5>');
        $quadro->add($alertas === [] ? 'Tudo certo agora.' : '<ul class="mb-0"><li>' . implode('</li><li>', array_map('htmlspecialchars', $alertas)) . '</li></ul>');
        $quadro->add('<small>Lido às ' . (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('H:i:s') . '.</small>');
        return $quadro;
    }
}
