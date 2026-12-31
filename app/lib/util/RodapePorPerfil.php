<?php

/**
 * Rodapé do painel por perfil: Master recebe tudo, Administrador só o nome da unidade e os demais
 * nada. O aviso de alertas do site segue a mesma regra: Master e Administrador. O bloco sem direito sai do HTML enviado, não fica escondido.
 */
class RodapePorPerfil
{
    /** @param string $perfil valor de EscopoAcesso::perfil() */
    public static function aplicar(string $html, string $perfil): string
    {
        if ($perfil !== EscopoAcesso::MASTER) {
            $html = self::remover($html, 'FERRAMENTAS');
        }
        if (!in_array($perfil, [EscopoAcesso::MASTER, EscopoAcesso::ADMIN], true)) {
            $html = self::remover($html, 'RODAPE');
            $html = self::remover($html, 'SITE');
        }
        return $html;
    }

    private static function remover(string $html, string $bloco): string
    {
        return (string) preg_replace("/<!--\\[{$bloco}\\]-->.*?<!--\\[\\/{$bloco}\\]-->/s", '', $html);
    }
}
