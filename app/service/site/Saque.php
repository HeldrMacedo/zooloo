<?php

/**
 * Saque Pix pago à mão: a pessoa pede, o valor fica reservado e o pedido aparece para o operador, que paga no banco,
 * confere o nome do titular e registra o comprovante. A InfinitePay não envia Pix por API.
 */
class Saque
{
    /** Pede o saque e reserva o valor. A mesma chave devolve o pedido que já existe. Chamar com a senha já conferida. */
    public static function pedir(PDO $c, int $usuarioId, int $centavos, mixed $tipo, mixed $destino, string $chave): int
    {
        [$tipo, $pix] = self::chavePix($tipo, $destino);
        SiteConta::travar($c, $usuarioId); // o envio repetido espera aqui e acha o pedido do primeiro
        $existe = SiteBanco::linha($c, 'SELECT saque_id, valor_centavos, tipo_chave, chave_pix FROM saque WHERE usuario_id = ? AND chave = ?', [$usuarioId, $chave]);
        if ($existe !== null) {
            if ([(int) $existe['valor_centavos'], $existe['tipo_chave'], $existe['chave_pix']] !== [$centavos, $tipo, $pix]) {
                throw new BusinessException('Este pedido já foi enviado com outros dados.');
            }
            return (int) $existe['saque_id'];
        }
        $minimo = Carteira::parametro($c, 'saque_minimo');
        if ($centavos < $minimo) {
            throw new BusinessException('O saque mínimo é de ' . Carteira::reais($minimo) . '.');
        }
        $restante = self::restanteHoje($c, $usuarioId);
        if ($centavos > $restante) {
            throw new BusinessException('Limite de saque do dia: você ainda pode sacar ' . Carteira::reais($restante) . ' hoje.');
        }
        Carteira::reservar($c, $usuarioId, $centavos);
        $id = (int) SiteBanco::rodar(
            $c,
            'INSERT INTO saque (usuario_id, chave, valor_centavos, tipo_chave, chave_pix) VALUES (?, ?, ?, ?, ?) RETURNING saque_id',
            [$usuarioId, $chave, $centavos, $tipo, $pix]
        )->fetchColumn();
        SiteAuditoria::registrar($c, $usuarioId, 'pediu_saque', "saque {$id}");
        return $id;
    }

    /** Quanto a pessoa ainda pode sacar hoje. Pedido recusado ou devolvido não conta. */
    public static function restanteHoje(PDO $c, int $usuarioId): int
    {
        $usado = (int) SiteBanco::rodar(
            $c,
            "SELECT COALESCE(sum(valor_centavos), 0)::bigint FROM saque
              WHERE usuario_id = ? AND situacao NOT IN ('recusado', 'devolvido') AND " . Deposito::hoje('criado_em'),
            [$usuarioId]
        )->fetchColumn();
        return max(0, Carteira::parametro($c, 'saque_dia') - $usado);
    }

    /** Fim do prazo: tantos dias úteis depois do pedido, no fim do dia. */
    public static function prazo(string $criadoEm, int $dias): DateTimeImmutable
    {
        // shortcut: não conhece feriado, melhorar se o prazo em feriado gerar reclamação
        $dia = (new DateTimeImmutable($criadoEm))->setTimezone(new DateTimeZone('America/Sao_Paulo'));
        return $dia->modify("+{$dias} weekdays")->setTime(23, 59, 59);
    }

    /** O operador assume o pedido antes de pagar: outro não paga o mesmo. */
    public static function assumir(int $saqueId): void
    {
        self::decidir($saqueId, ['solicitado'], 'pagando', 'saque_assumido', function (PDO $c, array $s): array {
            // Pagar aqui deixaria o estorno sem cobertura: a pessoa ficaria com o Pix e com a compra devolvida.
            Carteira::travar($c, (int) $s['usuario_id']); // a apuração pode estar corrigindo um prêmio agora
            if (SiteBanco::linha($c, 'SELECT 1 FROM aposta_premio WHERE usuario_id = ? AND falta_centavos > 0 LIMIT 1', [$s['usuario_id']]) !== null) {
                throw new BusinessException('Esta pessoa tem prêmio corrigido depois de reservado ou gasto. Recuse o saque: o valor volta e paga a diferença.');
            }
            if (Deposito::estornoSemCobertura($c, (int) $s['usuario_id'])) {
                throw new BusinessException('Esta pessoa tem estorno em aberto sem saldo que o cubra. Recuse o saque ou cancele o estorno.');
            }
            return [];
        });
    }

    /** Volta à fila. Só quando o Pix não foi feito, e quem sabe disso é quem assumiu. */
    public static function soltar(int $saqueId): void
    {
        self::decidir($saqueId, ['pagando'], 'solicitado', 'saque_solto', function (PDO $c, array $s, int $operador): array {
            self::exigirQuemAssumiu($s, $operador);
            return [];
        });
    }

    /** O Pix saiu do banco: baixa a reserva e guarda o identificador do comprovante. Só quem assumiu. */
    public static function pagar(int $saqueId, string $comprovante): void
    {
        $comprovante = OperadorSite::texto($comprovante, 100, 'Informe o identificador do comprovante do Pix.');
        self::decidir($saqueId, ['pagando'], 'pago', 'saque_pago', function (PDO $c, array $s, int $operador) use ($comprovante): array {
            if ((int) $s['operador_id'] !== $operador) {
                throw new BusinessException('Outro operador assumiu este saque.');
            }
            // Um Pix paga um saque só. A trava vale para saques de pessoas diferentes registrados ao mesmo tempo.
            $c->exec("SELECT pg_advisory_xact_lock(hashtext('site.saque.comprovante'))");
            $usado = SiteBanco::linha($c, 'SELECT saque_id FROM saque WHERE lower(comprovante) = lower(?) LIMIT 1', [$comprovante]);
            if ($usado !== null) {
                throw new BusinessException("Este comprovante já está no saque {$usado['saque_id']}.");
            }
            Carteira::consumir($c, (int) $s['usuario_id'], 'saque', (int) $s['valor_centavos'], "saque:{$s['saque_id']}");
            return ['comprovante' => $comprovante];
        });
    }

    /** Recusa e devolve o valor ao disponível. A pessoa vê o motivo. */
    public static function recusar(int $saqueId, string $motivo): void
    {
        $motivo = OperadorSite::texto($motivo, 300, 'Informe o motivo da recusa.');
        self::decidir($saqueId, ['solicitado', 'pagando'], 'recusado', 'saque_recusado', function (PDO $c, array $s, int $operador) use ($motivo): array {
            self::exigirQuemAssumiu($s, $operador);
            Carteira::liberar($c, (int) $s['usuario_id'], (int) $s['valor_centavos']);
            return ['motivo' => $motivo];
        });
    }

    /** O Pix pago voltou ao banco: o valor volta à carteira, por um lançamento ligado ao do saque. */
    public static function devolver(int $saqueId, string $motivo): void
    {
        $motivo = OperadorSite::texto($motivo, 300, 'Informe o motivo da devolução.');
        self::decidir($saqueId, ['pago'], 'devolvido', 'saque_devolvido', function (PDO $c, array $s) use ($motivo): array {
            $lancamento = SiteBanco::linha($c, 'SELECT lancamento_id FROM carteira_lancamento WHERE usuario_id = ? AND chave = ?', [$s['usuario_id'], "saque:{$s['saque_id']}"]);
            Carteira::devolver($c, (int) $s['usuario_id'], (int) ($lancamento['lancamento_id'] ?? 0));
            return ['motivo' => $motivo];
        });
    }

    /** Destino para mostrar à pessoa. */
    public static function mascarar(string $tipo, ?string $pix): string
    {
        return match (true) {
            $pix === null => 'chave apagada',
            $tipo === 'email' => SiteConta::mascararEmail($pix),
            $tipo === 'cpf' => '***.' . substr($pix, 3, 3) . '.' . substr($pix, 6, 3) . '-**',
            default => '(' . substr($pix, 3, 2) . ') *****-' . substr($pix, -4),
        };
    }

    /** @return array{string, string} tipo e chave no formato do Pix */
    public static function chavePix(mixed $tipo, mixed $valor): array
    {
        $digitos = is_string($valor) ? (string) preg_replace('/\D/', '', $valor) : '';
        return match ($tipo) {
            'cpf' => ['cpf', self::cpfValido($digitos) ? $digitos : throw new BusinessException('Informe um CPF válido.')],
            'email' => ['email', SiteConta::email($valor)],
            'telefone' => ['telefone', '+55' . (SiteConta::telefone($valor) ?? throw new BusinessException('Informe o telefone com DDD.'))],
            default => throw new BusinessException('Escolha o tipo da chave Pix.'),
        };
    }

    private static function cpfValido(string $cpf): bool
    {
        if (!preg_match('/^\d{11}$/D', $cpf) || preg_match('/^(\d)\1{10}$/D', $cpf)) {
            return false;
        }
        foreach ([9, 10] as $n) {
            $soma = 0;
            for ($i = 0; $i < $n; $i++) {
                $soma += (int) $cpf[$i] * ($n + 1 - $i);
            }
            if ((int) $cpf[$n] !== $soma * 10 % 11 % 10) {
                return false;
            }
        }
        return true;
    }

    /**
     * Outro operador não sabe se o Pix já saiu. Só o Master passa por cima, para o caso de quem assumiu estar ausente.
     *
     * @param array<string, mixed> $s
     */
    private static function exigirQuemAssumiu(array $s, int $operador): void
    {
        if ($s['situacao'] === 'pagando' && (int) $s['operador_id'] !== $operador && EscopoAcesso::perfil() !== EscopoAcesso::MASTER) {
            throw new BusinessException('Outro operador assumiu este saque. Só ele ou o Master pode mudar.');
        }
    }

    /**
     * @param list<string> $de
     * @param callable(PDO, array<string, mixed>, int): array<string, string> $fn colunas a gravar junto
     */
    private static function decidir(int $saqueId, array $de, string $para, string $evento, callable $fn): void
    {
        $operador = OperadorSite::exigir();
        SiteBanco::painel(function (PDO $c) use ($saqueId, $de, $para, $evento, $fn, $operador): void {
            $dono = SiteBanco::linha($c, 'SELECT usuario_id FROM saque WHERE saque_id = ?', [$saqueId]);
            if ($dono !== null) {
                SiteConta::travar($c, (int) $dono['usuario_id']);
            }
            $s = SiteBanco::linha($c, 'SELECT saque_id, usuario_id, valor_centavos, situacao, operador_id FROM saque WHERE saque_id = ? FOR UPDATE', [$saqueId]);
            if ($s === null || !in_array($s['situacao'], $de, true)) {
                throw new BusinessException('A situação deste saque mudou. Atualize a lista.');
            }
            $mais = $fn($c, $s, $operador);
            SiteBanco::rodar(
                $c,
                'UPDATE saque SET situacao = ?, operador_id = ?, decidido_em = now(), comprovante = COALESCE(?, comprovante), motivo = COALESCE(?, motivo) WHERE saque_id = ?',
                [$para, $para === 'solicitado' ? null : $operador, $mais['comprovante'] ?? null, $mais['motivo'] ?? null, $saqueId]
            );
            SiteAuditoria::registrar($c, (int) $s['usuario_id'], $evento, "saque {$saqueId}, operador {$operador}");
            OperadorSite::registrar($c, $evento, (int) $s['usuario_id'], "saque {$saqueId}", $s['situacao'], $para, $mais['motivo'] ?? null);
        });
    }
}
