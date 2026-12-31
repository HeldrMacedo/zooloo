<?php

/**
 * Saldo da pessoa no site, em centavos. Toda mudança passa por aqui, com a carteira travada, dentro da transação de
 * quem chamou. Soma dos lançamentos = disponível + reservado. Ordem das travas: conta, operação, carteira por último.
 */
class Carteira
{
    /**
     * Lança no disponível. Positivo entra, negativo sai. A mesma `$chave` não lança duas vezes: devolve o lançamento que
     * já existe, ou recusa se os dados forem outros.
     */
    public static function lancar(PDO $c, int $usuarioId, string $tipo, int $centavos, string $chave): int
    {
        $carteira = self::travar($c, $usuarioId);
        $existe = SiteBanco::linha($c, 'SELECT lancamento_id, tipo, valor_centavos FROM carteira_lancamento WHERE usuario_id = ? AND chave = ?', [$usuarioId, $chave]);
        if ($existe !== null) {
            if ($existe['tipo'] !== $tipo || (int) $existe['valor_centavos'] !== $centavos) {
                throw new BusinessException('Esta operação já foi registrada com outros dados.');
            }
            return (int) $existe['lancamento_id'];
        }
        self::exigir($centavos !== 0);
        self::exigirSaldo($carteira['disponivel'] + $centavos >= 0);
        self::mover($c, $usuarioId, $centavos, 0);
        $lancamento = self::inserir($c, $usuarioId, $tipo, $centavos, $chave, null);
        self::descontarDivida($c, $usuarioId);
        return $lancamento;
    }

    /** Separa parte do disponível para uma saída que ainda depende de alguém. */
    public static function reservar(PDO $c, int $usuarioId, int $centavos): void
    {
        self::exigir($centavos > 0);
        self::exigirSaldo(self::travar($c, $usuarioId)['disponivel'] >= $centavos);
        self::mover($c, $usuarioId, -$centavos, $centavos);
    }

    /** Separa até `$centavos` do que houver e devolve quanto conseguiu. */
    public static function reservarAte(PDO $c, int $usuarioId, int $centavos): int
    {
        $separado = min($centavos, self::travar($c, $usuarioId)['disponivel']);
        if ($separado > 0) {
            self::mover($c, $usuarioId, -$separado, $separado);
        }
        return $separado;
    }

    /** A saída não aconteceu: a reserva volta ao disponível. */
    public static function liberar(PDO $c, int $usuarioId, int $centavos): void
    {
        self::exigir($centavos >= 0 && self::travar($c, $usuarioId)['reservado'] >= $centavos);
        self::mover($c, $usuarioId, $centavos, -$centavos);
        self::descontarDivida($c, $usuarioId);
    }

    /** A saída aconteceu: a reserva vira lançamento negativo. Com `$estornaId`, é a correção daquele lançamento. */
    public static function consumir(PDO $c, int $usuarioId, string $tipo, int $centavos, string $chave, ?int $estornaId = null): int
    {
        self::exigir($centavos > 0 && self::travar($c, $usuarioId)['reservado'] >= $centavos);
        self::mover($c, $usuarioId, 0, -$centavos);
        return self::inserir($c, $usuarioId, $tipo, -$centavos, $chave, $estornaId);
    }

    /** Desfaz por inteiro um lançamento de saída, uma vez só. */
    public static function devolver(PDO $c, int $usuarioId, int $lancamentoId): int
    {
        self::travar($c, $usuarioId);
        $original = SiteBanco::linha($c, 'SELECT valor_centavos FROM carteira_lancamento WHERE lancamento_id = ? AND usuario_id = ?', [$lancamentoId, $usuarioId]);
        self::exigir($original !== null && $original['valor_centavos'] < 0);
        $centavos = -(int) $original['valor_centavos'];
        self::mover($c, $usuarioId, $centavos, 0);
        $lancamento = self::inserir($c, $usuarioId, 'estorno', $centavos, "estorno:{$lancamentoId}", $lancamentoId);
        self::descontarDivida($c, $usuarioId);
        return $lancamento;
    }

    /**
     * Correção para menos de um lançamento de entrada: tira até `$centavos` do disponível, ligado ao original, e devolve quanto
     * conseguiu. O que faltar é dívida, e quem chamou a registra.
     */
    public static function descontar(PDO $c, int $usuarioId, int $centavos, string $chave, int $estornaId): int
    {
        $desconto = min($centavos, self::travar($c, $usuarioId)['disponivel']);
        if ($desconto > 0) {
            self::mover($c, $usuarioId, -$desconto, 0);
            self::inserir($c, $usuarioId, 'estorno', -$desconto, $chave, $estornaId);
        }
        return $desconto;
    }

    /** @return array{disponivel: int, reservado: int} */
    public static function saldo(PDO $c, int $usuarioId): array
    {
        $linha = SiteBanco::linha($c, 'SELECT disponivel_centavos, reservado_centavos FROM carteira WHERE usuario_id = ?', [$usuarioId]);
        return ['disponivel' => (int) ($linha['disponivel_centavos'] ?? 0), 'reservado' => (int) ($linha['reservado_centavos'] ?? 0)];
    }

    /** O que a pessoa deve: depósito em estorno ou estornado sem cobertura e prêmio corrigido depois de gasto. */
    public static function divida(PDO $c, int $usuarioId): int
    {
        return (int) SiteBanco::rodar(
            $c,
            "SELECT (SELECT COALESCE(sum(d.valor_centavos - p.retido_centavos), 0) FROM deposito_pagamento p JOIN deposito d ON d.deposito_id = p.deposito_id
                      WHERE d.usuario_id = :id AND p.situacao IN ('estornar', 'estornado') AND p.lancamento_id IS NOT NULL)
                  + (SELECT COALESCE(sum(falta_centavos), 0) FROM aposta_premio WHERE usuario_id = :id)",
            ['id' => $usuarioId]
        )->fetchColumn();
    }

    /** Número inteiro de `site.parametro`. */
    public static function parametro(PDO $c, string $chave): int
    {
        $valor = SiteBanco::rodar($c, 'SELECT valor FROM parametro WHERE chave = ?', [$chave])->fetchColumn();
        if (!is_string($valor) || !preg_match('/^\d{1,9}$/D', $valor)) {
            throw new RuntimeException("Parâmetro {$chave} ausente ou inválido em site.parametro");
        }
        return (int) $valor;
    }

    /** Valor em centavos recebido do site: só inteiro, nunca texto ou decimal. */
    public static function centavos(mixed $valor): int
    {
        if (!is_int($valor) || $valor <= 0) {
            throw new BusinessException('Informe um valor válido.');
        }
        return $valor;
    }

    /** Chave criada pelo site para cada pedido: repetir o envio não cria outro. */
    public static function chave(mixed $valor): string
    {
        if (!is_string($valor) || !preg_match('/^[A-Za-z0-9-]{16,64}$/D', $valor)) {
            throw new BusinessException('Pedido inválido. Recarregue a página e tente de novo.');
        }
        return $valor;
    }

    public static function reais(int $centavos): string
    {
        return Dinheiro::deCentavos($centavos)->formatar();
    }

    /**
     * Depósito estornado ou prêmio corrigido depois de gasto deixa dívida. Tudo o que entra no disponível a paga primeiro:
     * depósitos e depois prêmios, da mais antiga para a mais nova. A carteira já está travada por quem chamou.
     */
    private static function descontarDivida(PDO $c, int $usuarioId): void
    {
        $dividas = SiteBanco::rodar(
            $c,
            "SELECT p.pagamento_id, p.lancamento_id, p.retido_centavos, d.valor_centavos - p.retido_centavos AS falta
               FROM deposito_pagamento p JOIN deposito d ON d.deposito_id = p.deposito_id
              WHERE d.usuario_id = ? AND p.situacao = 'estornado' AND p.lancamento_id IS NOT NULL AND p.retido_centavos < d.valor_centavos
              ORDER BY p.pagamento_id",
            [$usuarioId]
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($dividas as $d) {
            // O já retido só cresce: serve de número da parcela na chave.
            $desconto = self::descontar($c, $usuarioId, (int) $d['falta'], "estorno:{$d['lancamento_id']}:{$d['retido_centavos']}", (int) $d['lancamento_id']);
            if ($desconto > 0) {
                SiteBanco::rodar($c, 'UPDATE deposito_pagamento SET retido_centavos = retido_centavos + ? WHERE pagamento_id = ?', [$desconto, $d['pagamento_id']]);
            }
        }
        $premios = SiteBanco::rodar(
            $c,
            'SELECT jb_sorteio_id, lancamento_id, versao, falta_centavos FROM aposta_premio WHERE usuario_id = ? AND falta_centavos > 0 ORDER BY jb_sorteio_id',
            [$usuarioId]
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($premios as $p) {
            // Dentro da mesma versão a falta só diminui: serve de número da parcela na chave.
            $chave = "ajuste:{$p['jb_sorteio_id']}:{$p['versao']}:{$p['falta_centavos']}";
            $desconto = self::descontar($c, $usuarioId, (int) $p['falta_centavos'], $chave, (int) $p['lancamento_id']);
            if ($desconto > 0) {
                SiteBanco::rodar($c, 'UPDATE aposta_premio SET falta_centavos = falta_centavos - ? WHERE jb_sorteio_id = ?', [$desconto, $p['jb_sorteio_id']]);
            }
        }
    }

    /** @return array{disponivel: int, reservado: int} */
    public static function travar(PDO $c, int $usuarioId): array
    {
        SiteBanco::rodar($c, 'INSERT INTO carteira (usuario_id) VALUES (?) ON CONFLICT DO NOTHING', [$usuarioId]);
        SiteBanco::rodar($c, 'SELECT 1 FROM carteira WHERE usuario_id = ? FOR UPDATE', [$usuarioId]);
        return self::saldo($c, $usuarioId);
    }

    private static function mover(PDO $c, int $usuarioId, int $disponivel, int $reservado): void
    {
        SiteBanco::rodar(
            $c,
            'UPDATE carteira SET disponivel_centavos = disponivel_centavos + ?, reservado_centavos = reservado_centavos + ? WHERE usuario_id = ?',
            [$disponivel, $reservado, $usuarioId]
        );
    }

    private static function inserir(PDO $c, int $usuarioId, string $tipo, int $centavos, string $chave, ?int $estornaId): int
    {
        return (int) SiteBanco::rodar(
            $c,
            'INSERT INTO carteira_lancamento (usuario_id, tipo, valor_centavos, chave, estorna_id) VALUES (?, ?, ?, ?, ?) RETURNING lancamento_id',
            [$usuarioId, $tipo, $centavos, $chave, $estornaId]
        )->fetchColumn();
    }

    private static function exigirSaldo(bool $tem): void
    {
        if (!$tem) {
            throw new BusinessException('Saldo insuficiente.');
        }
    }

    /** Defeito de quem chamou, não da pessoa: vira erro técnico e desfaz a transação. */
    private static function exigir(bool $certo): void
    {
        if (!$certo) {
            throw new LogicException('Movimento de carteira inválido');
        }
    }
}
