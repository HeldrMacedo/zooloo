<?php

/** Ajuste de saldo pelo painel: um operador pede, com motivo e evidência, e outro aprova. Nunca edita saldo: vira lançamento. */
class AjusteSaldo
{
    /** Positivo credita, negativo debita. Pedir não movimenta nada. */
    public static function pedir(int $usuarioId, int $centavos, string $motivo, string $evidencia): int
    {
        $operador = OperadorSite::exigir();
        if ($centavos === 0 || abs($centavos) > 999999999) {
            throw new BusinessException('Informe um valor válido.');
        }
        $motivo = OperadorSite::texto($motivo, 300, 'Informe o motivo.');
        $evidencia = OperadorSite::texto($evidencia, 300, 'Informe a evidência: chamado, comprovante ou lançamento.');
        return SiteBanco::painel(function (PDO $c) use ($operador, $usuarioId, $centavos, $motivo, $evidencia): int {
            self::exigirConta($c, $usuarioId);
            $id = (int) SiteBanco::rodar(
                $c,
                'INSERT INTO ajuste (usuario_id, valor_centavos, motivo, evidencia, pedido_por) VALUES (?, ?, ?, ?, ?) RETURNING ajuste_id',
                [$usuarioId, $centavos, $motivo, $evidencia, $operador]
            )->fetchColumn();
            OperadorSite::registrar($c, 'ajuste_pedido', $usuarioId, "ajuste {$id}", null, Carteira::reais($centavos), $motivo);
            return $id;
        });
    }

    /** Só outro operador. O Master não é exceção. */
    public static function aprovar(int $ajusteId): void
    {
        self::decidir($ajusteId, function (PDO $c, array $a, int $operador): void {
            if ((int) $a['pedido_por'] === $operador) {
                throw new BusinessException('Outro operador precisa aprovar este ajuste.');
            }
            self::exigirConta($c, (int) $a['usuario_id']);
            $lancamento = Carteira::lancar($c, (int) $a['usuario_id'], 'ajuste', (int) $a['valor_centavos'], "manual:{$a['ajuste_id']}");
            SiteBanco::rodar(
                $c,
                "UPDATE ajuste SET situacao = 'aprovado', decidido_por = ?, decidido_em = now(), lancamento_id = ? WHERE ajuste_id = ?",
                [$operador, $lancamento, $a['ajuste_id']]
            );
            OperadorSite::registrar($c, 'ajuste_aprovado', (int) $a['usuario_id'], "ajuste {$a['ajuste_id']}", null, Carteira::reais((int) $a['valor_centavos']), $a['motivo']);
        });
    }

    /** Quem pediu também pode desistir. */
    public static function recusar(int $ajusteId, string $motivo): void
    {
        $motivo = OperadorSite::texto($motivo, 300, 'Informe o motivo da recusa.');
        self::decidir($ajusteId, function (PDO $c, array $a, int $operador) use ($motivo): void {
            SiteBanco::rodar($c, "UPDATE ajuste SET situacao = 'recusado', decidido_por = ?, decidido_em = now() WHERE ajuste_id = ?", [$operador, $a['ajuste_id']]);
            OperadorSite::registrar($c, 'ajuste_recusado', (int) $a['usuario_id'], "ajuste {$a['ajuste_id']}", Carteira::reais((int) $a['valor_centavos']), null, $motivo);
        });
    }

    /** Trava a conta, depois o ajuste; a carteira é a última. @param callable(PDO, array<string, mixed>, int): void $fn */
    private static function decidir(int $ajusteId, callable $fn): void
    {
        $operador = OperadorSite::exigir();
        SiteBanco::painel(function (PDO $c) use ($ajusteId, $fn, $operador): void {
            $dono = SiteBanco::linha($c, 'SELECT usuario_id FROM ajuste WHERE ajuste_id = ?', [$ajusteId]);
            if ($dono !== null) {
                SiteConta::travar($c, (int) $dono['usuario_id']);
            }
            $a = SiteBanco::linha($c, 'SELECT ajuste_id, usuario_id, valor_centavos, motivo, situacao, pedido_por FROM ajuste WHERE ajuste_id = ? FOR UPDATE', [$ajusteId]);
            if ($a === null || $a['situacao'] !== 'pedido') {
                throw new BusinessException('Este ajuste já foi decidido. Atualize a lista.');
            }
            $fn($c, $a, $operador);
        });
    }

    private static function exigirConta(PDO $c, int $usuarioId): void
    {
        $u = SiteConta::travar($c, $usuarioId);
        if ($u === null || $u['excluido_em'] !== null) {
            throw new BusinessException('Conta não encontrada ou excluída.');
        }
    }
}
