<?php

/**
 * Textos do pule (comprovante do app) que vêm de `cfg_parametros`: nome da banca, prazo de
 * reclamação e Milhar Brinde. Vão no `detalhe` do bilhete para a venda e a 2ª via imprimirem o
 * parâmetro vigente, o mesmo que o pagamento usa.
 * Plano: docs/exec-plans/completed/2026-12-07-app-pule-parametros.md
 */
class PuleParametros
{
    /** Bloco `pule` do `detalhe`. Bilhete instantâneo não tem brinde (o app-base nunca deu). */
    public static function montar(PDO $conn, bool $instantaneo): array
    {
        $p = $conn->query(
            'SELECT nome_banca, dias_prazo_premio, ativo_milharpremiada, valor_milhar_brinde, valor_milharpremiada
             FROM cfg_parametros ORDER BY parametros_id LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'nome_banca'      => trim((string) ($p['nome_banca'] ?? '')),
            // Uma leitura só: o mesmo prazo de PagamentoPremio::prazoDias, sem misturar versões do parâmetro.
            'dias_reclamacao' => isset($p['dias_prazo_premio']) ? (int) $p['dias_prazo_premio'] : PagamentoPremio::PRAZO_PADRAO,
            'milhar_brinde'   => $instantaneo ? null : self::milharBrinde($p),
        ];
    }

    /** `null` com o brinde desligado, sem valor mínimo ou sem prêmio positivo. */
    private static function milharBrinde(array $p): ?array
    {
        if (trim((string) ($p['ativo_milharpremiada'] ?? '')) !== 'S') return null;
        if (($p['valor_milhar_brinde'] ?? null) === null || ($p['valor_milharpremiada'] ?? null) === null) return null;

        $premio = Dinheiro::de($p['valor_milharpremiada']);
        if (!$premio->ehPositivo()) return null;

        return [
            'valor_minimo' => Dinheiro::de($p['valor_milhar_brinde'])->paraBanco(),
            'valor_premio' => $premio->paraBanco(),
        ];
    }
}
