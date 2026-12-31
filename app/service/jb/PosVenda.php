<?php

/**
 * Barreiras de pós-venda do app (cancelamento e reimpressão), sem banco: o REST lê o bilhete,
 * os itens e o vendedor, e esta classe diz por que a operação não pode ser feita, ou `null`.
 * Regras em docs/product-specs/dominio.md (Pós-venda).
 */
final class PosVenda
{
    public const MOTIVO_OBRIGATORIO = 'Informe o motivo do cancelamento (3 a 200 caracteres)';

    /** Motivo do cancelamento sem espaços nas pontas; recusa fora de 3 a 200 caracteres. */
    public static function motivoCancelamento($motivo): string
    {
        if (!is_string($motivo)) throw new BusinessException(self::MOTIVO_OBRIGATORIO);
        $motivo = trim($motivo);
        $tamanho = mb_strlen($motivo);
        if ($tamanho < 3 || $tamanho > 200) throw new BusinessException(self::MOTIVO_OBRIGATORIO);
        return $motivo;
    }

    /**
     * Por que o bilhete não pode ser cancelado, na ordem: já cancelado, do site, instantâneo, prêmio pago,
     * sorteio encerrado, dia fechado. Itens: `sorteado_pago`, `situacao` (do sorteio) e
     * `extracao_instantanea`.
     */
    public static function motivoNaoCancela(array $bilhete, array $itens, bool $diaFechado): ?string
    {
        if (($bilhete['cancelado'] ?? 'N') === 'S') return 'Bilhete já está cancelado';
        // Só o cancelamento do site devolve o valor ao saldo da pessoa.
        if (($bilhete['meio_pagamento'] ?? '') === MeioPagamento::SALDO) return 'Bilhete do site: só a pessoa cancela, pelo site';
        // O resultado sai na venda: cancelar depois seria escolher só os perdedores.
        if (self::algum($itens, 'extracao_instantanea', 'S')) return 'Bilhete instantâneo não pode ser cancelado: o sorteio já foi feito.';
        if (self::algum($itens, 'sorteado_pago', 'S')) return 'Bilhete com prêmio pago não pode ser cancelado';
        // Mesma razão do instantâneo: depois do resultado só os perdedores seriam cancelados.
        if (self::algum($itens, 'situacao', 'F')) return 'Bilhete com sorteio encerrado não pode ser cancelado';
        if ($diaFechado) return 'Dia já fechado: o bilhete não pode ser cancelado';
        return null;
    }

    /**
     * Por que o vendedor não pode reimprimir o bilhete agora. `$vendedor`: flags `pode_reimprimir*`;
     * `$bilhete`: `data_hora`, `reimpressao`; itens: `sorteado`, `sorteado_pago`. As variantes
     * `_outro` não se aplicam: o vendedor só vê os próprios bilhetes.
     */
    public static function motivoNaoReimprime(array $vendedor, array $bilhete, array $itens, int $agora): ?string
    {
        if (($vendedor['pode_reimprimir'] ?? 'N') !== 'S') return 'Vendedor não tem permissão para reimprimir';

        $qtde_max = (int) ($vendedor['pode_reimprimir_qtde'] ?? 0);
        if ($qtde_max > 0 && (int) ($bilhete['reimpressao'] ?? 0) >= $qtde_max)
        {
            return 'Limite de reimpressões atingido para este bilhete';
        }
        if (self::tempoEsgotado($vendedor['pode_reimprimir_tempo'] ?? null, (string) $bilhete['data_hora'], $agora))
        {
            return 'Tempo limite para reimpressão esgotado';
        }

        $premiados = array_filter($itens, fn ($i) => ($i['sorteado'] ?? 'N') === 'S');
        if (self::algum($premiados, 'sorteado_pago', 'S') && ($vendedor['pode_reimprimir_sort_pago'] ?? 'N') !== 'S')
        {
            return 'Sem permissão para reimprimir bilhete premiado pago';
        }
        $nao_pagos = array_filter($premiados, fn ($i) => ($i['sorteado_pago'] ?? 'N') !== 'S');
        if (!empty($nao_pagos) && ($vendedor['pode_reimprimir_sort_naopg'] ?? 'N') !== 'S')
        {
            return 'Sem permissão para reimprimir bilhete premiado';
        }
        return null;
    }

    /**
     * Cancelamento pelo painel (CancelamentoPainel): só bilhete instantâneo, sem prêmio e com o
     * dia aberto. Itens: `sorteado` e `extracao_instantanea`.
     */
    public static function motivoNaoCancelaPainel(array $bilhete, array $itens, bool $diaFechado): ?string
    {
        if (($bilhete['cancelado'] ?? 'N') === 'S') return 'Bilhete já está cancelado';
        $comuns = array_filter($itens, fn ($i) => trim((string) ($i['extracao_instantanea'] ?? '')) !== 'S');
        if (!$itens || $comuns) return 'Só bilhete instantâneo pode ser cancelado pelo painel';
        if (self::algum($itens, 'sorteado', 'S')) return 'Bilhete premiado não pode ser cancelado';
        if ($diaFechado) return 'Dia já fechado: o bilhete não pode ser cancelado';
        return null;
    }

    /** `$limite` = `HH:MM:SS` desde a venda; vazio ou `00:00:00` = sem limite. */
    public static function tempoEsgotado(?string $limite, string $data_hora, int $agora): bool
    {
        if (empty($limite) || $limite === '00:00:00') return false;
        [$h, $m, $s] = array_map('intval', explode(':', $limite) + [0, 0, 0]);
        return $agora - (new DateTime($data_hora))->getTimestamp() > $h * 3600 + $m * 60 + $s;
    }

    private static function algum(array $itens, string $campo, string $valor): bool
    {
        foreach ($itens as $i) if (trim((string) ($i[$campo] ?? '')) === $valor) return true;
        return false;
    }
}
