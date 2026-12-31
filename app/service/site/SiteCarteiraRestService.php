<?php

/** Carteira da própria pessoa: saldo, extrato, depósito e saque. Contrato em docs/references/api-contract-site.md. */
class SiteCarteiraRestService
{
    private const POR_PAGINA = 20;
    private const TIPOS = ['deposito', 'saque', 'aposta', 'premio', 'estorno', 'ajuste'];
    private const SITUACOES = ['pendente', 'concluido', 'recusado', 'vencido', 'estornado'];
    private const ISO = 'YYYY-MM-DD"T"HH24:MI:SS"-03:00"';

    /**
     * Movimentos efetivados, mais o que ainda não virou lançamento: depósito sem pagamento e saque em análise ou
     * recusado. `ref` desempata e serve de marcador de página.
     */
    private const EXTRATO = "
        SELECT 'l' || lpad(l.lancamento_id::text, 12, '0') AS ref, l.tipo, l.valor_centavos, 'concluido' AS situacao, l.criado_em,
               CASE WHEN COALESCE(o.tipo, l.tipo) IN ('deposito', 'saque') THEN COALESCE(o.tipo, l.tipo) END AS operacao,
               CASE WHEN COALESCE(o.tipo, l.tipo) IN ('deposito', 'saque') THEN split_part(COALESCE(o.chave, l.chave), ':', 2)::bigint END AS operacao_id
          FROM carteira_lancamento l LEFT JOIN carteira_lancamento o ON o.lancamento_id = l.estorna_id
         WHERE l.usuario_id = :usuario
        UNION ALL
        SELECT 'd' || lpad(d.deposito_id::text, 12, '0'), 'deposito', d.valor_centavos,
               CASE WHEN p.estornar OR (p.estornar IS NULL AND d.expira_em > now()) THEN 'pendente' WHEN p.estornar IS NULL THEN 'vencido' ELSE 'estornado' END,
               d.criado_em, 'deposito', d.deposito_id
          FROM deposito d
          LEFT JOIN LATERAL (SELECT bool_or(situacao = 'estornar') AS estornar FROM deposito_pagamento
                              WHERE deposito_id = d.deposito_id AND situacao IN ('estornar', 'estornado')) p ON true
         WHERE d.usuario_id = :usuario AND d.pago_em IS NULL
        UNION ALL
        SELECT 's' || lpad(saque_id::text, 12, '0'), 'saque', -valor_centavos, CASE WHEN situacao = 'recusado' THEN 'recusado' ELSE 'pendente' END,
               criado_em, 'saque', saque_id
          FROM saque WHERE usuario_id = :usuario AND situacao IN ('solicitado', 'pagando', 'recusado')";

    /**
     * @param array<mixed> $param
     * @return array<string, mixed>
     */
    public static function saldo($param): array
    {
        return SiteBanco::transacao(fn (PDO $c) => self::resumo($c, self::usuario($param)));
    }

    /**
     * @param array<mixed> $param
     * @return array{itens: list<array<string, mixed>>, proxima: ?string}
     */
    public static function extrato($param): array
    {
        $filtros = ['usuario' => self::usuario($param)];
        $onde = 'true';
        foreach (['tipo' => self::TIPOS, 'situacao' => self::SITUACOES] as $campo => $aceitos) {
            if (($param[$campo] ?? null) !== null) {
                if (!in_array($param[$campo], $aceitos, true)) {
                    throw new BusinessException('Filtro inválido.');
                }
                $onde .= " AND {$campo} = :{$campo}";
                $filtros[$campo] = $param[$campo];
            }
        }
        foreach (['de' => '>=', 'ate' => '<'] as $campo => $sinal) {
            if (($param[$campo] ?? null) !== null) {
                $dia = is_string($param[$campo]) ? DateTimeImmutable::createFromFormat('!Y-m-d', $param[$campo]) : false;
                if ($dia === false || $dia->format('Y-m-d') !== $param[$campo]) {
                    throw new BusinessException('Informe um período válido.');
                }
                $onde .= " AND criado_em {$sinal} (:{$campo}::date + " . ($campo === 'ate' ? 1 : 0) . ")::timestamp AT TIME ZONE 'America/Sao_Paulo'";
                $filtros[$campo] = $param[$campo];
            }
        }
        if (($param['depois'] ?? null) !== null) {
            if (!is_string($param['depois']) || !preg_match('/^(\d{1,12}\.\d{6})_([lds]\d{12})$/D', $param['depois'], $m)) {
                throw new BusinessException('Página inválida.');
            }
            $onde .= ' AND (criado_em, ref) < (to_timestamp(0) + make_interval(secs => :instante::numeric), :ref)';
            $filtros += ['instante' => $m[1], 'ref' => $m[2]];
        }
        $linhas = SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
            $c,
            'SELECT ref, tipo, valor_centavos, situacao, operacao, operacao_id, extract(epoch FROM criado_em)::numeric(18,6) AS instante,
                    to_char(criado_em AT TIME ZONE \'America/Sao_Paulo\', \'' . self::ISO . '\') AS criado_em
               FROM (' . self::EXTRATO . ") e WHERE {$onde} ORDER BY e.criado_em DESC, ref DESC LIMIT " . (self::POR_PAGINA + 1),
            $filtros
        )->fetchAll(PDO::FETCH_ASSOC));
        $tem = count($linhas) > self::POR_PAGINA;
        $itens = array_slice($linhas, 0, self::POR_PAGINA);
        $ultima = end($itens);
        return [
            'itens' => array_map(fn (array $l) => array_diff_key($l, ['instante' => 1]), $itens),
            'proxima' => $tem && $ultima ? "{$ultima['instante']}_{$ultima['ref']}" : null,
        ];
    }

    /**
     * @param array<mixed> $param
     * @return array<string, mixed>
     */
    public static function depositar($param): array
    {
        $id = Deposito::criar(self::usuario($param), $param['_site'], Carteira::centavos($param['valor_centavos'] ?? null), Carteira::chave($param['chave'] ?? null));
        return self::operacao(self::usuario($param), 'deposito', $id);
    }

    /**
     * @param array<mixed> $param
     * @return array<string, mixed>
     */
    public static function sacar($param): array
    {
        $centavos = Carteira::centavos($param['valor_centavos'] ?? null);
        $chave = Carteira::chave($param['chave'] ?? null);
        $id = SiteContaRestService::comSenha($param, fn (PDO $c) => Saque::pedir(
            $c,
            self::usuario($param),
            $centavos,
            $param['tipo_chave'] ?? null,
            $param['chave_pix'] ?? null,
            $chave
        ));
        return self::operacao(self::usuario($param), 'saque', $id);
    }

    /**
     * Situação de um depósito ou saque. No depósito em aberto, pergunta à InfinitePay; a volta do Checkout manda
     * `transaction_nsu` e `slug`, que só dizem qual pagamento conferir.
     *
     * @param array<mixed> $param
     * @return array<string, mixed>
     */
    public static function consultarOperacao($param): array
    {
        [$usuario, $tipo, $id] = [self::usuario($param), $param['tipo'] ?? null, $param['id'] ?? null];
        if (!in_array($tipo, ['deposito', 'saque'], true) || !is_int($id)) {
            throw new BusinessException('Operação não encontrada.');
        }
        $operacao = self::operacao($usuario, $tipo, $id);
        // Volta com pagamento informado é conferida mesmo no pedido já concluído: pode ser um segundo pagamento, a devolver.
        $informado = isset($param['transaction_nsu'], $param['slug']);
        if ($tipo === 'saque' || (!$informado && in_array($operacao['situacao'], ['concluido', 'estornado', 'em_estorno'], true))) {
            return $operacao;
        }
        // Já resolvido: a tela repete a mesma volta a cada visita, e isso não gasta o limite de consultas.
        if ($informado && is_string($param['transaction_nsu']) && SiteBanco::transacao(fn (PDO $c) => SiteBanco::linha(
            $c,
            "SELECT 1 FROM deposito_pagamento WHERE deposito_id = ? AND transaction_nsu = ? AND situacao <> 'conferir'",
            [$id, $param['transaction_nsu']]
        )) !== null) {
            return $operacao;
        }
        SiteLimite::consumir('conferir-deposito', (string) $usuario, 60, 900);
        $nsu = SiteBanco::transacao(fn (PDO $c) => SiteBanco::linha($c, 'SELECT order_nsu FROM deposito WHERE deposito_id = ?', [$id]))['order_nsu'];
        if ($informado) {
            Deposito::avisar($nsu, $param['transaction_nsu'], $param['slug']);
        } else {
            Deposito::conferirPendentes($id);
        }
        return self::operacao($usuario, $tipo, $id);
    }

    /** @return array<string, mixed> */
    private static function resumo(PDO $c, int $usuarioId): array
    {
        $saldo = Carteira::saldo($c, $usuarioId);
        $depositoMaximo = min(Carteira::parametro($c, 'deposito_maximo'), Deposito::restanteHoje($c, $usuarioId));
        return [
            'disponivel_centavos' => $saldo['disponivel'],
            'reservado_centavos' => $saldo['reservado'],
            'deposito' => [
                'bloqueio' => Deposito::bloqueio($c, $usuarioId),
                'minimo_centavos' => Carteira::parametro($c, 'deposito_minimo'),
                'maximo_centavos' => $depositoMaximo,
            ],
            'saque' => [
                'minimo_centavos' => Carteira::parametro($c, 'saque_minimo'),
                'maximo_centavos' => min($saldo['disponivel'], Saque::restanteHoje($c, $usuarioId)),
                'prazo_dias_uteis' => Carteira::parametro($c, 'saque_prazo_dias'),
            ],
        ];
    }

    /** Operação da própria pessoa; de outra, é como se não existisse. @return array<string, mixed> */
    private static function operacao(int $usuarioId, string $tipo, int $id): array
    {
        $quando = fn (string $coluna) => "to_char({$coluna} AT TIME ZONE 'America/Sao_Paulo', '" . self::ISO . "')";
        $sql = $tipo === 'deposito'
            ? "SELECT d.deposito_id AS id, 'deposito' AS tipo, d.valor_centavos, {$quando('d.criado_em')} AS criado_em, {$quando("CASE WHEN p.situacao = 'estornado' THEN p.estornado_em ELSE d.pago_em END")} AS concluido_em,
                      CASE WHEN p.situacao = 'creditado' THEN 'concluido' WHEN p.situacao = 'estornar' THEN 'em_estorno'
                           WHEN p.situacao = 'estornado' THEN 'estornado' WHEN d.expira_em > now() THEN 'pendente' ELSE 'vencido' END AS situacao,
                      p.metodo, CASE WHEN p.situacao IS NULL AND d.expira_em > now() THEN d.url END AS url
                 FROM deposito d LEFT JOIN LATERAL (
                      SELECT situacao, metodo, estornado_em FROM deposito_pagamento WHERE deposito_id = d.deposito_id AND situacao <> 'conferir'
                       ORDER BY lancamento_id IS NULL, pagamento_id LIMIT 1) p ON true
                WHERE d.deposito_id = ? AND d.usuario_id = ?"
            : "SELECT saque_id AS id, 'saque' AS tipo, valor_centavos, {$quando('criado_em')} AS criado_em,
                      CASE WHEN situacao IN ('pago', 'recusado', 'devolvido') THEN {$quando('decidido_em')} END AS concluido_em,
                      CASE situacao WHEN 'pago' THEN 'concluido' WHEN 'recusado' THEN 'recusado' WHEN 'devolvido' THEN 'estornado' ELSE 'pendente' END AS situacao,
                      tipo_chave, chave_pix, comprovante, motivo
                 FROM saque WHERE saque_id = ? AND usuario_id = ?";
        return SiteBanco::transacao(function (PDO $c) use ($sql, $tipo, $id, $usuarioId): array {
            $o = SiteBanco::linha($c, $sql, [$id, $usuarioId]) ?? throw new BusinessException('Operação não encontrada.');
            if ($tipo === 'saque') {
                $o['destino'] = Saque::mascarar($o['tipo_chave'], $o['chave_pix']);
                $o['prazo'] = Saque::prazo($o['criado_em'], Carteira::parametro($c, 'saque_prazo_dias'))->format('Y-m-d');
                unset($o['chave_pix']);
            }
            return $o;
        });
    }

    /** @param array<mixed> $param */
    private static function usuario(array $param): int
    {
        return (int) $param['_site']['usuario_id'];
    }
}
