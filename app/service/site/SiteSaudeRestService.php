<?php

/** Medição e falhas do site em uso real. Pública e sem dado da pessoa. Contrato em docs/references/api-contract-site.md. */
class SiteSaudeRestService
{
    /** As telas de `rotas.tsx`, no site. Endereço de fora da lista pode ser texto digitado pela pessoa: vira "/outra". */
    private const TELAS = [
        '/', '/jogar', '/jogar/conferir', '/jogar/:id', '/resultados', '/palpites', '/entrar', '/cadastro', '/confirmar', '/recuperar',
        '/conta', '/conta/avisos', '/conta/seguranca', '/apostas', '/apostas/:id', '/carteira', '/carteira/depositar', '/carteira/sacar',
        '/carteira/deposito/:id', '/carteira/saque/:id', '/suporte', '/suporte/:id', '/termos', '/privacidade',
        '/palpites/ranking', '/palpites/regras', '/palpites/perfil/:id', '/palpites/publicar', '/palpites/meu', '/palpites/brindes',
    ];

    /** Nomes de `regras/falhas.ts` e `apiClient.ts`, no site. Fora da lista, poderia ser texto da pessoa. */
    private const ERROS = [
        'Error', 'TypeError', 'RangeError', 'ReferenceError', 'SyntaxError', 'URIError', 'EvalError', 'AggregateError',
        'AbortError', 'NetworkError', 'NotAllowedError', 'NotFoundError', 'NotSupportedError', 'InvalidStateError', 'QuotaExceededError',
        'SecurityError', 'TimeoutError', 'DataCloneError', 'TempoEsgotado', 'RespostaInvalida',
    ];

    /**
     * @param array<mixed> $param
     * @return array{recebido: true}
     */
    public static function medir($param): array
    {
        $tela = self::tela($param);
        [$lcp, $inp, $cls] = [$param['lcp_ms'] ?? null, $param['inp_ms'] ?? null, $param['cls'] ?? null];
        $tempo = fn (mixed $v) => $v === null || (is_int($v) && $v >= 0 && $v <= 600000);
        if ($tela === null || !$tempo($lcp) || !$tempo($inp)
            || !($cls === null || ((is_int($cls) || is_float($cls)) && $cls >= 0 && $cls <= 1000)) || [$lcp, $inp, $cls] === [null, null, null]) {
            throw new BusinessException('Medição inválida.');
        }
        SiteLimite::consumir('medir', SiteLimite::endereco(), 120, 3600);
        SiteSaude::medir($tela, $lcp, $inp, $cls === null ? null : (float) $cls);
        return ['recebido' => true];
    }

    /**
     * Falha que só o aparelho viu. A mensagem do erro não vem: pode ter dado da pessoa.
     *
     * @param array<mixed> $param `tela`, `nome` do erro e `onde`: arquivo do site com linha e coluna, endpoint ou nulo
     * @return array{recebido: true}
     */
    public static function relatar($param): array
    {
        $tela = self::tela($param);
        [$nome, $onde] = [$param['nome'] ?? null, $param['onde'] ?? null];
        if ($tela === null || !in_array($nome, self::ERROS, true) || !($onde === null || (is_string($onde) && self::lugar($onde)))) {
            throw new BusinessException('Relato inválido.');
        }
        SiteLimite::consumir('relatar', SiteLimite::endereco(), 30, 3600);
        SiteSaude::erro("Tela {$tela}: {$nome}" . ($onde === null ? '' : " em {$onde}"));
        return ['recebido' => true];
    }

    private static function lugar(string $onde): bool
    {
        [$classe, $metodo] = array_pad(explode('::', $onde, 2), 2, '');
        return isset(SiteEndpoints::MAPA[$classe][$metodo]) || preg_match('#^assets/[A-Za-z0-9_.-]{1,80}\.js:\d{1,7}:\d{1,7}$#D', $onde) === 1;
    }

    /** @param array<mixed> $param */
    private static function tela(array $param): ?string
    {
        $tela = $param['tela'] ?? null;
        // Sem dígito na tela: o número de uma aposta diria de quem é a visita.
        if (!is_string($tela) || !preg_match('#^/[a-z/:_-]{0,59}$#D', $tela)) {
            return null;
        }
        return in_array($tela, self::TELAS, true) ? $tela : '/outra';
    }
}
