<?php

/**
 * Pagamento de bilhete premiado: regra única do app (PremioRestService) e do painel
 * (PremiacaoList). Só o vendedor que vendeu paga pelo app; paga de uma vez todos os itens
 * premiados, não pagos e dentro do prazo (`cfg_parametros.dias_prazo_premio`, contado da data
 * do sorteio). O pagamento é idempotente pela chave gerada pelo cliente.
 * Spec: ../app-zooloo/docs/design-docs/pagamento-premio.md
 */
class PagamentoPremio
{
    public const PRAZO_PADRAO = 90;

    public static function validarChave($valor): string
    {
        $chave = trim((string) ($valor ?? ''));
        if ($chave === '') throw new BusinessException('chave_idempotencia é obrigatória');
        if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $chave))
        {
            throw new BusinessException('chave_idempotencia inválida');
        }
        return $chave;
    }

    /** Último dia (`Y-m-d`) em que o prêmio do sorteio ainda pode ser pago. */
    public static function prazoAte(string $data_sorteio, int $dias): string
    {
        return (new DateTimeImmutable($data_sorteio))->modify("+{$dias} day")->format('Y-m-d');
    }

    /**
     * Por que o bilhete não pode ser pago agora, ou `null` se há item a pagar. Itens no formato
     * de `situacao`. Com pagos e vencidos misturados (nada a pagar), vale o vencido.
     */
    public static function motivo(string $cancelado, array $itens): ?string
    {
        if ($cancelado === 'S') return 'Bilhete cancelado';
        if (empty($itens)) return 'Bilhete não premiado';

        $a_pagar = array_filter($itens, fn ($i) => $i['pago'] !== 'S' && !$i['expirado']);
        if (!empty($a_pagar)) return null;

        $vencidos = array_filter($itens, fn ($i) => $i['pago'] !== 'S' && $i['expirado']);
        if (!empty($vencidos))
        {
            $prazo = max(array_column($vencidos, 'prazo_ate'));
            return 'Prazo de pagamento expirado em ' . (new DateTimeImmutable($prazo))->format('d/m/Y');
        }

        $datas = array_filter(array_column($itens, 'pago_em'));
        if (empty($datas)) return 'Prêmio já pago';
        return 'Prêmio já pago em ' . (new DateTimeImmutable(max($datas)))->format('d/m/Y H:i');
    }
}
