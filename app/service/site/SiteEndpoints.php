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
    /** Público, mas mostra o que é da pessoa quando ela manda a sessão. Sessão vencida responde 401. */
    public const OPCIONAL = 'opcional';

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
        'SiteInstantaneoRestService' => [
            'catalogo' => self::PUBLICO,
            'jogar' => self::SESSAO,
            'abrir' => self::SESSAO,
            'parar' => self::SESSAO,
            'atual' => self::SESSAO,
            'historico' => self::SESSAO,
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
        'SitePalpiteRestService' => [
            'sorteios' => self::OPCIONAL,
            'feed' => self::OPCIONAL,
            'perfil' => self::OPCIONAL,
            'ranking' => self::OPCIONAL,
            'criarPerfil' => self::SESSAO,
            'publicar' => self::SESSAO,
            'excluir' => self::SESSAO,
            'curtir' => self::SESSAO,
            'seguir' => self::SESSAO,
            'denunciar' => self::SESSAO,
        ],
        'SiteBrindeRestService' => ['lista' => self::SESSAO, 'usar' => self::SESSAO],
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
