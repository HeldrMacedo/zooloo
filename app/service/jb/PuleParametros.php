<?php

/**
 * Textos do pule (comprovante do app) que vêm de `cfg_parametros`: nome da banca, prazo de
 * reclamação e Milhar Brinde. Vão no `detalhe` do bilhete para a venda e a 2ª via imprimirem o
 * parâmetro vigente, o mesmo que o pagamento usa.
 * Plano: docs/exec-plans/completed/2026-12-07-app-pule-parametros.md
 */
class PuleParametros
{
    /**
     * Bloco `pule` do `detalhe`. Só bilhete do Jogo do Bicho ($comBrinde) traz o texto do brinde; com
     * brinde concedido, o prêmio é o do item ($premioConcedido), não o parâmetro que mudou depois.
     */
    public static function montar(PDO $conn, bool $comBrinde, ?Dinheiro $premioConcedido = null): array
    {
        $p = $conn->query(
            'SELECT nome_banca, dias_prazo_premio FROM cfg_parametros ORDER BY parametros_id LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $brinde = $comBrinde ? MilharBrinde::configuracao($conn) : null;

        return [
            'nome_banca'      => trim((string) ($p['nome_banca'] ?? '')),
            // Uma leitura só: o mesmo prazo de PagamentoPremio::prazoDias, sem misturar versões do parâmetro.
            'dias_reclamacao' => isset($p['dias_prazo_premio']) ? (int) $p['dias_prazo_premio'] : PagamentoPremio::PRAZO_PADRAO,
            'milhar_brinde'   => $brinde === null ? null : [
                'valor_minimo' => $brinde['valor_minimo']->paraBanco(),
                'valor_premio' => ($premioConcedido ?? $brinde['valor_premio'])->paraBanco(),
            ],
        ];
    }
}
