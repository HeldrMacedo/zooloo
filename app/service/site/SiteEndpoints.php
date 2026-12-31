<?php

/**
 * Allowlist dos endpoints que `site.php` pode executar, no molde de `RestEndpoints`. Endpoint novo só funciona
 * depois de entrar aqui e em `docs/references/api-contract-site.md`; em seguida, rode
 * `php scripts/exportar-catalogo-site.php`.
 */
class SiteEndpoints
{
    /** Dispensa sessão. Qualquer outro valor exige. */
    public const PUBLICO = 'publico';
    public const SESSAO = 'sessao';

    public const MAPA = [
        'SiteStatusRestService' => ['info' => self::PUBLICO],
        'SiteContaRestService' => [
            'cadastrar' => self::PUBLICO,
            'confirmarEmail' => self::PUBLICO,
            'reenviarCodigo' => self::PUBLICO,
            'entrar' => self::PUBLICO,
            'renovar' => self::PUBLICO,
            'sair' => self::PUBLICO,
            'recuperarSenha' => self::PUBLICO,
            'redefinirSenha' => self::PUBLICO,
            'sairDeTodos' => self::SESSAO,
            'me' => self::SESSAO,
            'atualizar' => self::SESSAO,
            'trocarSenha' => self::SESSAO,
            'pausar' => self::SESSAO,
            'exportar' => self::SESSAO,
            'excluir' => self::SESSAO,
        ],
        'SiteCarteiraRestService' => [
            'saldo' => self::SESSAO,
            'extrato' => self::SESSAO,
            'depositar' => self::SESSAO,
            'sacar' => self::SESSAO,
            'consultarOperacao' => self::SESSAO,
        ],
        'SiteJogoRestService' => [
            'catalogo' => self::PUBLICO,
            'sorteios' => self::PUBLICO,
            'modalidades' => self::PUBLICO,
        ],
        'SiteResultadoRestService' => ['recentes' => self::PUBLICO],
        'SiteApostaRestService' => [
            'validar' => self::SESSAO,
            'registrar' => self::SESSAO,
            'porChave' => self::SESSAO,
            'lista' => self::SESSAO,
            'detalhe' => self::SESSAO,
            'repetir' => self::SESSAO,
            'cancelar' => self::SESSAO,
        ],
        'SiteNotificacaoRestService' => [
            'preferencias' => self::SESSAO,
            'inscrever' => self::SESSAO,
            'cancelar' => self::SESSAO,
            'lista' => self::SESSAO,
            'marcarLida' => self::SESSAO,
        ],
        'SiteSuporteRestService' => [
            'abrir' => self::SESSAO,
            'responder' => self::SESSAO,
            'lista' => self::SESSAO,
            'detalhe' => self::SESSAO,
        ],
        'SiteSaudeRestService' => ['medir' => self::PUBLICO, 'relatar' => self::PUBLICO],
    ];
}
