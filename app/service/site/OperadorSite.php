<?php

use Adianti\Registry\TSession;

/** Quem mexe no dinheiro do site pelo painel: só Master e Administrador. */
class OperadorSite
{
    /** @return int código do usuário do painel */
    public static function exigir(): int
    {
        if (!in_array(EscopoAcesso::perfil(), [EscopoAcesso::MASTER, EscopoAcesso::ADMIN], true)) {
            throw new BusinessException('Só Master e Administrador movimentam a carteira do site.');
        }
        return (int) TSession::getValue('userid');
    }

    public static function texto(string $valor, int $maximo, string $falta): string
    {
        $limpo = trim((string) preg_replace('/\s+/u', ' ', $valor));
        return $limpo === '' ? throw new BusinessException($falta) : mb_substr($limpo, 0, $maximo);
    }
}
