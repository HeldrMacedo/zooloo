<?php

use Adianti\Database\TTransaction;

/**
 * Versão do app para a checagem de atualização. Público (sem Bearer, whitelist no rest.php):
 * o app consulta já na tela de login. Não expõe nada além do que o painel publica.
 */
class AppVersaoRestService
{
    public static function info($param)
    {
        try
        {
            TTransaction::open('permission');
            $config = AppVersao::config(TTransaction::get());
            TTransaction::close();
            return $config;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }
}
