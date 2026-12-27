<?php

/**
 * Allowlist dos endpoints que `rest.php` pode executar.
 *
 * O roteador REST não consulta `system_program`: sem esta lista, qualquer método `public static`
 * de qualquer classe carregável rodaria com um JWT válido (ex.: `AreaExtracaoList::onToggleStatus`
 * com o token de um vendedor). Endpoint novo só funciona depois de entrar aqui e em
 * `docs/references/api-contract.md`.
 *
 * Ficam de fora de propósito: `VendasJbRestService` (não escopa pelo vendedor autenticado; antes de
 * liberar, derivar o escopo de `_auth` em todos os métodos),
 * `ApplicationAuthenticationRestService::getToken` (legado do template, sem rate limit) e
 * helpers públicos como `ModalidadeRestService::jogoDesligado`.
 */
class RestEndpoints
{
    public const MAPA = [
        'ApplicationAuthenticationRestService' => ['login', 'refreshToken', 'validateToken', 'logout', 'logoutAll', 'trocarSenha'],
        'AppVersaoRestService'     => ['info'],
        'BilheteRestService'       => ['registrar', 'validar', 'porChave', 'resolverPendencia', 'porAutorizacao', 'cancelar', 'detalhe', 'repetir', 'lista'],
        'PremioRestService'        => ['situacao', 'pagar'],
        'PagamentoRestService'     => ['meios', 'status'],
        'SorteioRestService'       => ['abertos', 'datas'],
        'ModalidadeRestService'    => ['listar', 'disponiveis', 'jogos'],
        'ResultadoRestService'     => ['recentes'],
        'CaixaRestService'         => ['resumo'],
        'FechamentoDiaRestService' => ['situacao', 'fechar'],
        'ColetaRestService'        => ['saldos', 'lancamentos', 'lancar', 'excluir'],
        'VendedorRestService'      => ['me'],
        'CircularRestService'      => ['pendentes', 'marcarLida'],
        'TerminalRestService'      => ['registrar'],
    ];

    public static function permitido($classe, $metodo): bool
    {
        if (!is_string($classe) || !is_string($metodo)) {
            return false;
        }
        return isset(self::MAPA[$classe]) && in_array($metodo, self::MAPA[$classe], true);
    }
}
