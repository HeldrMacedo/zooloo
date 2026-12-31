<?php

/**
 * Meios de pagamento da venda e seus bloqueios (`cfg_meio_pagamento_bloqueio`) por banca, área ou
 * vendedor: o meio só está disponível se nenhum dos três níveis o bloqueia. Recebe a conexão PDO.
 */
final class MeioPagamento
{
    public const DINHEIRO = 'DINHEIRO';
    public const PIX      = 'PIX';
    /** Aposta do site, paga com o saldo da pessoa. Fora de NOMES: ninguém vende nem bloqueia por aqui. */
    public const SALDO    = 'SALDO';
    public const NOMES    = [self::DINHEIRO => 'Dinheiro', self::PIX => 'Pix'];

    /** Meio enviado pelo app. Ausente = app antigo, que só vende em dinheiro. */
    public static function ler($valor): string
    {
        if ($valor === null) return self::DINHEIRO;
        if (!is_string($valor) || !isset(self::NOMES[$valor])) throw new BusinessException('Meio de pagamento inválido.');
        return $valor;
    }

    /** @return list<string> meios liberados para o vendedor (`area_id`, `vendedor_id`) */
    public static function disponiveis(PDO $conn, $vendedor): array
    {
        $stmt = $conn->prepare(
            'SELECT DISTINCT meio FROM cfg_meio_pagamento_bloqueio
              WHERE (area_id IS NULL AND vendedor_id IS NULL) OR area_id = :area OR vendedor_id = :vid'
        );
        $stmt->execute([':area' => (int) $vendedor->area_id, ':vid' => (int) $vendedor->vendedor_id]);
        $bloqueados = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!InfinitePay::configurada()) $bloqueados[] = self::PIX;
        return array_values(array_diff(array_keys(self::NOMES), $bloqueados));
    }

    public static function exigir(PDO $conn, string $meio, $vendedor): void
    {
        if (!in_array($meio, self::disponiveis($conn, $vendedor), true))
        {
            throw new BusinessException('Pagamento em ' . self::NOMES[$meio] . ' não está liberado para este vendedor.');
        }
    }

    /** Sem área e sem vendedor bloqueia a banca inteira. Bloqueio repetido não muda nada. */
    public static function bloquear(PDO $conn, $meio, ?int $area_id, ?int $vendedor_id): void
    {
        if (!is_string($meio) || !isset(self::NOMES[$meio])) throw new BusinessException('Escolha o meio de pagamento.');
        if ($area_id && $vendedor_id) throw new BusinessException('Escolha a área ou o vendedor, não os dois.');
        $conn->prepare('INSERT INTO cfg_meio_pagamento_bloqueio (meio, area_id, vendedor_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING')
            ->execute([$meio, $area_id ?: null, $vendedor_id ?: null]);
    }

    public static function liberar(PDO $conn, int $bloqueio_id): void
    {
        $conn->prepare('DELETE FROM cfg_meio_pagamento_bloqueio WHERE bloqueio_id = ?')->execute([$bloqueio_id]);
    }
}
