<?php

use Adianti\Control\TAction;
use Adianti\Widget\Dialog\TInputDialog;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TText;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Ações das telas do site, sempre por um diálogo com token. A classe define:
 *   ACOES   nome => [rótulo, ícone, orientação, campos (nome => rótulo)]
 *   VOLTA   método que mostra a tela de novo, com o mesmo id
 *   executar(string $acao, int $id, array $param): void
 */
trait DialogoOperador
{
    public static function onAbrir($param)
    {
        try {
            OperadorSite::exigir();
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
            return;
        }
        $nome = (string) ($param['acao'] ?? '');
        if (!isset(self::ACOES[$nome])) {
            return;
        }
        [$rotulo, $icone, $orientacao, $campos] = self::ACOES[$nome];
        $form = new BootstrapFormBuilder('form_' . strtolower(__CLASS__) . '_acao');
        $ocultos = [];
        // `alvo`: o item da tela em que a ação cai, quando não é o próprio id.
        foreach (['acao' => $nome, 'id' => (int) ($param['id'] ?? 0), 'alvo' => (int) ($param['alvo'] ?? 0), 'token' => OperadorSite::token()] as $chave => $valor) {
            $ocultos[] = $oculto = new THidden($chave);
            $oculto->setValue($valor);
        }
        $form->addFields($ocultos);
        $form->addContent([new TLabel($orientacao)]);
        foreach ($campos as $campo => $titulo) {
            if ($campo === 'sentido') {
                $entrada = new TCombo($campo);
                $entrada->setDefaultOption(false);
                $entrada->addItems(['credito' => 'Creditar', 'debito' => 'Debitar']);
                $entrada->setSize('100%');
            } elseif ($campo === 'texto') {
                $entrada = new TText($campo);
                $entrada->setMaxLength(SiteSuporte::MAXIMO_TEXTO);
                $entrada->setSize('100%', 160);
            } else {
                $entrada = new TEntry($campo);
                $entrada->setMaxLength(300);
                $entrada->setSize('100%');
            }
            $form->addFields([new TLabel($titulo)], [$entrada]);
        }
        $form->addAction($rotulo, new TAction([__CLASS__, 'onConfirmar']), $icone);
        new TInputDialog($rotulo, $form);
    }

    public static function onConfirmar($param)
    {
        try {
            OperadorSite::exigir();
            OperadorSite::exigirFormulario($param);
            $nome = (string) ($param['acao'] ?? '');
            if (!isset(self::ACOES[$nome])) {
                throw new BusinessException('Ação inválida.');
            }
            $id = (int) ($param['id'] ?? 0);
            self::executar($nome, $id, $param);
            new TMessage('info', 'Registrado.', new TAction([__CLASS__, self::VOLTA], ['id' => $id]));
        } catch (Exception $e) {
            new TMessage('error', htmlspecialchars($e->getMessage()));
        }
    }
}
