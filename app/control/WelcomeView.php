<?php

class WelcomeView extends TPage
{
    public function __construct()
    {
        parent::__construct();

        try {
            TTransaction::open('permission');
            $painel = PainelGestao::consultar(TTransaction::get(), $_REQUEST);
            TTransaction::close();
        } catch (Throwable $erro) {
            TTransaction::rollback();
            $mensagem = $erro instanceof InvalidArgumentException
                ? $erro->getMessage() : 'Não foi possível carregar os indicadores.';
            parent::add('<div class="alert alert-warning">' . $mensagem .
                ' <a href="index.php?class=WelcomeView">Voltar ao período padrão</a></div>');
            return;
        }

        if ($painel === null) {
            $html = new THtmlRenderer('app/resources/jumbotron.html');
            $html->enableSection('main', [
                'title' => _t('Welcome'),
                'content' => AdiantiApplicationConfig::get()['general']['welcome_message'] ?? '',
            ]);
            parent::add($html);
            return;
        }

        ob_start();
        require 'app/resources/painel-gestao.php';
        parent::add(ob_get_clean());
    }
}
