<?php

/**
 * Depósito pelo Checkout InfinitePay, por Pix ou cartão. Crédito só depois do `payment_check`: aviso e volta do
 * navegador não têm assinatura e apenas dizem qual pagamento conferir. Estorno é feito à mão no aplicativo da
 * InfinitePay (a API não estorna) e registrado aqui pelo operador.
 */
class Deposito
{
    private const VALIDADE_MINUTOS = 30;
    private const METODOS = ['pix', 'credit_card'];
    /** Avisos por pedido: sem assinatura, quem tem o link poderia encher a tabela. */
    private const AVISOS_POR_PEDIDO = 20;

    /** Cria o pedido e o link de pagamento. A mesma chave devolve o pedido que já existe. */
    public static function criar(int $usuarioId, array $sessao, int $centavos, string $chave): int
    {
        $loja = self::loja();
        SiteLimite::consumir('depositar', (string) $usuarioId, 20, 3600);
        $pedido = SiteBanco::transacao(function (PDO $c) use ($usuarioId, $sessao, $centavos, $chave): array {
            SiteToken::travarSessao($c, $sessao);
            $colunas = 'SELECT deposito_id, order_nsu, valor_centavos, url, pago_em, expira_em, expira_em > now() AS valido FROM deposito';
            $existe = SiteBanco::linha($c, "{$colunas} WHERE usuario_id = ? AND chave = ?", [$usuarioId, $chave]);
            if ($existe !== null) {
                if ((int) $existe['valor_centavos'] !== $centavos) {
                    throw new BusinessException('Este pedido já foi enviado com outros dados.');
                }
                return $existe;
            }
            self::exigirPermitido($c, $usuarioId);
            self::exigirLimites($c, $usuarioId, $centavos);
            $novo = SiteBanco::linha(
                $c,
                'INSERT INTO deposito (usuario_id, chave, order_nsu, valor_centavos, expira_em) VALUES (?, ?, ?, ?, now() + make_interval(mins => ?))
                 RETURNING deposito_id, order_nsu, valor_centavos, url, pago_em, expira_em, true AS valido',
                [$usuarioId, $chave, 'site-' . bin2hex(random_bytes(16)), $centavos, self::VALIDADE_MINUTOS]
            );
            SiteAuditoria::registrar($c, $usuarioId, 'pediu_deposito', "depósito {$novo['deposito_id']}");
            return (array) $novo;
        });
        $id = (int) $pedido['deposito_id'];
        if ($pedido['url'] === null && $pedido['pago_em'] === null && $pedido['valido']) {
            self::abrirLink($id, $pedido, $loja);
        }
        return $id;
    }

    /** Motivo de não poder depositar agora, ou nada. */
    public static function bloqueio(PDO $c, int $usuarioId): ?string
    {
        try {
            self::exigirPermitido($c, $usuarioId);
            return null;
        } catch (BusinessException $e) {
            return $e->getMessage();
        }
    }

    /** Quanto a pessoa ainda pode depositar hoje. */
    public static function restanteHoje(PDO $c, int $usuarioId): int
    {
        $usado = (int) SiteBanco::rodar(
            $c,
            "SELECT COALESCE(sum(valor_centavos), 0)::bigint FROM deposito
              WHERE usuario_id = ? AND (pago_em IS NOT NULL OR expira_em > now()) AND " . self::hoje('criado_em'),
            [$usuarioId]
        )->fetchColumn();
        return max(0, Carteira::parametro($c, 'deposito_dia') - $usado);
    }

    /** Condição SQL: a data cai hoje, em São Paulo. */
    public static function hoje(string $coluna): string
    {
        return "{$coluna} >= date_trunc('day', now() AT TIME ZONE 'America/Sao_Paulo') AT TIME ZONE 'America/Sao_Paulo'";
    }

    /**
     * Aviso de pagamento, da InfinitePay ou da volta do navegador. Guarda a referência antes de conferir: sem ela não há
     * como perguntar de novo. Devolve se o pagamento já está resolvido (creditado ou na fila de estorno).
     *
     * @param int $teto avisos guardados por pedido, contra quem manda aviso forjado em quantidade
     */
    public static function avisar(mixed $orderNsu, mixed $transacao, mixed $slug, int $teto = self::AVISOS_POR_PEDIDO): bool
    {
        foreach ([$orderNsu, $transacao, $slug] as $dado) {
            if (!is_string($dado) || !preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $dado)) {
                return false;
            }
        }
        $pagamento = SiteBanco::transacao(function (PDO $c) use ($orderNsu, $transacao, $slug, $teto): ?array {
            // A trava no pedido conta os avisos em ordem.
            $pedido = SiteBanco::linha($c, 'SELECT deposito_id FROM deposito WHERE order_nsu = ? FOR UPDATE', [$orderNsu]);
            if ($pedido === null) {
                return null;
            }
            SiteBanco::rodar(
                $c,
                'INSERT INTO deposito_pagamento (deposito_id, transaction_nsu, slug)
                 SELECT ?::bigint, ?::varchar, ?::varchar WHERE (SELECT count(*) FROM deposito_pagamento WHERE deposito_id = ?) < ?
                 ON CONFLICT DO NOTHING',
                [$pedido['deposito_id'], $transacao, $slug, $pedido['deposito_id'], $teto]
            );
            $gravado = SiteBanco::linha($c, 'SELECT pagamento_id FROM deposito_pagamento WHERE deposito_id = ? AND transaction_nsu = ?', [$pedido['deposito_id'], $transacao]);
            if ($gravado === null) {
                error_log("site: depósito {$pedido['deposito_id']}: aviso recusado, já há {$teto} no pedido");
            }
            return $gravado;
        });
        return $pagamento !== null && self::conferir((int) $pagamento['pagamento_id'], $slug);
    }

    /**
     * Pergunta à InfinitePay e resolve o pagamento avisado. Falso: ainda não confirmado; pode tentar de novo.
     *
     * @param ?string $slug o do aviso de agora: o primeiro gravado pode ter vindo errado
     */
    public static function conferir(int $pagamentoId, ?string $slug = null): bool
    {
        $p = SiteBanco::transacao(fn (PDO $c) => self::pagamento($c, $pagamentoId));
        if ($p === null || $p['situacao'] !== 'conferir') {
            return $p !== null;
        }
        try {
            $visto = InfinitePay::consultar($p['order_nsu'], $p['transaction_nsu'], $slug ?? $p['slug'], self::loja());
        } catch (Exception $e) { // inclui a configuração retirada: a situação do pedido continua visível
            error_log("site: payment_check do pagamento {$pagamentoId}: " . SiteAuditoria::resumir($e));
            return false;
        }
        if ($visto === null) {
            return false;
        }
        return SiteBanco::transacao(function (PDO $c) use ($pagamentoId, $p, $visto): bool {
            $usuarioId = (int) $p['usuario_id'];
            $conta = SiteConta::travar($c, $usuarioId);
            SiteBanco::rodar($c, 'SELECT 1 FROM deposito WHERE deposito_id = ? FOR UPDATE', [$p['deposito_id']]);
            $agora = self::pagamento($c, $pagamentoId);
            if ($agora === null || $agora['situacao'] !== 'conferir') {
                return true; // outro aviso resolveu enquanto a consulta corria
            }
            $outro = "SELECT 1 FROM deposito_pagamento WHERE transaction_nsu = ? AND pagamento_id <> ? AND situacao <> 'conferir'";
            if (SiteBanco::linha($c, $outro, [$agora['transaction_nsu'], $pagamentoId]) !== null) {
                error_log("site: pagamento {$pagamentoId}: transação da InfinitePay já usada em outro pedido");
                return false;
            }
            self::travarTransacao($c, $agora['transaction_nsu']);
            if (SiteBanco::linha($c, 'SELECT 1 FROM transacao_estornada WHERE transaction_nsu = ?', [$agora['transaction_nsu']]) !== null) {
                SiteBanco::rodar(
                    $c,
                    "UPDATE deposito_pagamento SET situacao = 'estornado', estornado_em = now(), metodo = ?, pago_centavos = ?, motivo = 'Devolvido na InfinitePay antes do crédito'
                      WHERE pagamento_id = ?",
                    [substr($visto['capture_method'], 0, 30), $visto['valor']->centavos(), $pagamentoId]
                );
                return true;
            }
            $motivo = self::divergencia($conta, $agora, $visto);
            $lancamento = null;
            if ($motivo === null) {
                $lancamento = Carteira::lancar($c, $usuarioId, 'deposito', (int) $agora['valor_centavos'], "deposito:{$agora['deposito_id']}");
                SiteBanco::rodar($c, 'UPDATE deposito SET pago_em = now() WHERE deposito_id = ?', [$agora['deposito_id']]);
            }
            SiteBanco::rodar(
                $c,
                'UPDATE deposito_pagamento SET situacao = ?, metodo = ?, pago_centavos = ?, lancamento_id = ?, motivo = ? WHERE pagamento_id = ?',
                [$motivo === null ? 'creditado' : 'estornar', substr($visto['capture_method'], 0, 30), $visto['valor']->centavos(), $lancamento, $motivo, $pagamentoId]
            );
            SiteAuditoria::registrar($c, $usuarioId, $motivo === null ? 'depositou' : 'deposito_a_estornar', "depósito {$agora['deposito_id']}");
            return true;
        });
    }

    /** Quem credita e quem registra a devolução da mesma transação passam um de cada vez. */
    public static function travarTransacao(PDO $c, string $transacao): void
    {
        SiteBanco::rodar($c, "SELECT pg_advisory_xact_lock(hashtext('site-transacao:' || ?))", [$transacao]);
    }

    /** Pagamentos avisados deste pedido que ainda não foram confirmados. */
    public static function conferirPendentes(int $depositoId): void
    {
        $ids = SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar(
            $c,
            "SELECT pagamento_id FROM deposito_pagamento WHERE deposito_id = ? AND situacao = 'conferir' ORDER BY pagamento_id DESC LIMIT 3",
            [$depositoId]
        )->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $id) {
            self::conferir((int) $id);
        }
    }

    /**
     * Abre o estorno de um depósito creditado (pedido da pessoa ou contestação) e separa o valor, para não ser gasto
     * enquanto se decide. O que já foi gasto fica como falta, à vista do operador.
     */
    public static function pedirEstorno(int $pagamentoId, string $motivo): void
    {
        $motivo = OperadorSite::texto($motivo, 300, 'Informe o motivo do estorno.');
        self::decidir($pagamentoId, 'creditado', 'Este depósito não está creditado.', function (PDO $c, array $p, int $operador) use ($motivo): void {
            $retido = Carteira::reservarAte($c, (int) $p['usuario_id'], (int) $p['valor_centavos']);
            self::gravar($c, $p, 'estornar', $retido, $motivo, $operador);
            SiteAuditoria::registrar($c, (int) $p['usuario_id'], 'estorno_pedido', "depósito {$p['deposito_id']}, operador {$operador}");
        });
    }

    /** Há depósito em estorno cujo valor não está todo separado. */
    public static function estornoSemCobertura(PDO $c, int $usuarioId): bool
    {
        return SiteBanco::linha(
            $c,
            "SELECT 1 FROM deposito_pagamento p JOIN deposito d ON d.deposito_id = p.deposito_id
              WHERE d.usuario_id = ? AND p.situacao = 'estornar' AND p.lancamento_id IS NOT NULL AND p.retido_centavos < d.valor_centavos LIMIT 1",
            [$usuarioId]
        ) !== null;
    }

    /** O operador já estornou no aplicativo da InfinitePay. Tenta separar o que faltava antes de baixar. */
    public static function confirmarEstorno(int $pagamentoId): void
    {
        self::decidir($pagamentoId, 'estornar', 'Este pagamento não está aguardando estorno.', function (PDO $c, array $p, int $operador): void {
            $usuarioId = (int) $p['usuario_id'];
            $retido = (int) $p['retido_centavos'];
            if ($p['lancamento_id'] !== null) {
                $retido += Carteira::reservarAte($c, $usuarioId, (int) $p['valor_centavos'] - $retido);
                // O valor que falta está reservado no saque: baixar o estorno agora liberaria o Pix da mesma quantia.
                if ($retido < (int) $p['valor_centavos']
                    && SiteBanco::linha($c, "SELECT 1 FROM saque WHERE usuario_id = ? AND situacao IN ('solicitado', 'pagando') LIMIT 1", [$usuarioId]) !== null) {
                    throw new BusinessException('Falta saldo para este estorno e a pessoa tem saque pendente. Resolva o saque antes: recuse, ou registre o Pix se já foi feito.');
                }
                if ($retido > 0) {
                    Carteira::consumir($c, $usuarioId, 'estorno', $retido, "estorno:{$p['lancamento_id']}", (int) $p['lancamento_id']);
                }
            }
            self::gravar($c, $p, 'estornado', $retido, $p['motivo'], $operador);
            SiteBanco::rodar($c, 'UPDATE deposito_pagamento SET estornado_em = now() WHERE pagamento_id = ?', [$p['pagamento_id']]);
            SiteAuditoria::registrar($c, $usuarioId, 'estornou_deposito', "depósito {$p['deposito_id']}, operador {$operador}");
        });
    }

    /** Desiste do estorno de um depósito creditado e devolve o valor separado ao disponível. */
    public static function cancelarEstorno(int $pagamentoId): void
    {
        self::decidir($pagamentoId, 'estornar', 'Este pagamento não está aguardando estorno.', function (PDO $c, array $p, int $operador): void {
            if ($p['lancamento_id'] === null) {
                throw new BusinessException('Este pagamento não foi creditado: só resta estornar.');
            }
            Carteira::liberar($c, (int) $p['usuario_id'], (int) $p['retido_centavos']);
            self::gravar($c, $p, 'creditado', 0, null, $operador);
            SiteAuditoria::registrar($c, (int) $p['usuario_id'], 'estorno_cancelado', "depósito {$p['deposito_id']}, operador {$operador}");
        });
    }

    /** @param callable(PDO, array<string, mixed>, int): void $fn */
    private static function decidir(int $pagamentoId, string $situacao, string $recusa, callable $fn): void
    {
        $operador = OperadorSite::exigir();
        SiteBanco::painel(function (PDO $c) use ($pagamentoId, $situacao, $recusa, $fn, $operador): void {
            $p = self::pagamento($c, $pagamentoId);
            if ($p !== null) {
                SiteConta::travar($c, (int) $p['usuario_id']);
                SiteBanco::rodar($c, 'SELECT 1 FROM deposito WHERE deposito_id = ? FOR UPDATE', [$p['deposito_id']]);
                $p = self::pagamento($c, $pagamentoId);
            }
            if ($p === null || $p['situacao'] !== $situacao) {
                throw new BusinessException($recusa);
            }
            $fn($c, $p, $operador);
            $depois = self::pagamento($c, $pagamentoId);
            OperadorSite::registrar($c, 'estorno', (int) $p['usuario_id'], "depósito {$p['deposito_id']}", $p['situacao'], $depois['situacao'] ?? null, $depois['motivo'] ?? $p['motivo']);
        });
    }

    /** @param array<string, mixed> $p */
    private static function gravar(PDO $c, array $p, string $situacao, int $retido, ?string $motivo, int $operador): void
    {
        SiteBanco::rodar(
            $c,
            'UPDATE deposito_pagamento SET situacao = ?, retido_centavos = ?, motivo = ?, operador_id = ? WHERE pagamento_id = ?',
            [$situacao, $retido, $motivo, $operador, $p['pagamento_id']]
        );
    }

    /**
     * Por que este pagamento confirmado não pode virar crédito. Link vencido não impede: o dinheiro chegou.
     *
     * @param array<string, mixed>|null $conta
     * @param array<string, mixed> $p
     * @param array{capture_method: string, valor: Dinheiro, cobrado: Dinheiro} $visto
     */
    private static function divergencia(?array $conta, array $p, array $visto): ?string
    {
        return match (true) {
            $p['pago_em'] !== null => 'Pago de novo: este pedido já tinha sido creditado',
            $visto['cobrado']->centavos() !== (int) $p['valor_centavos'] || $visto['valor']->centavos() < (int) $p['valor_centavos']
                => 'Valor pago diferente do pedido',
            !in_array($visto['capture_method'], self::METODOS, true) => 'Meio de pagamento não aceito',
            $conta === null || $conta['excluido_em'] !== null => 'Conta excluída',
            $conta['bloqueado_em'] !== null => 'Conta bloqueada',
            default => null,
        };
    }

    /** @return array<string, mixed>|null */
    private static function pagamento(PDO $c, int $pagamentoId): ?array
    {
        return SiteBanco::linha(
            $c,
            'SELECT p.*, d.usuario_id, d.order_nsu, d.valor_centavos, d.pago_em
               FROM deposito_pagamento p JOIN deposito d ON d.deposito_id = p.deposito_id WHERE p.pagamento_id = ?',
            [$pagamentoId]
        );
    }

    private static function exigirPermitido(PDO $c, int $usuarioId): void
    {
        SiteConta::exigirLiberada($c, $usuarioId);
        // Os dois na mesma leitura: o Master pode fechar um e abrir o outro de uma vez.
        if (SiteBanco::linha($c, "SELECT 1 FROM parametro WHERE chave IN ('site_aberto', 'deposito_aberto') AND valor = 'S' HAVING count(*) = 2") === null) {
            throw new BusinessException('Os depósitos estão fechados no momento.');
        }
    }

    private static function exigirLimites(PDO $c, int $usuarioId, int $centavos): void
    {
        [$minimo, $maximo] = [Carteira::parametro($c, 'deposito_minimo'), Carteira::parametro($c, 'deposito_maximo')];
        if ($centavos < $minimo || $centavos > $maximo) {
            throw new BusinessException('O depósito deve ser de ' . Carteira::reais($minimo) . ' a ' . Carteira::reais($maximo) . '.');
        }
        $restante = self::restanteHoje($c, $usuarioId);
        if ($centavos > $restante) {
            throw new BusinessException('Limite de depósito do dia: você ainda pode depositar ' . Carteira::reais($restante) . ' hoje.');
        }
    }

    /**
     * @param array<string, mixed> $pedido
     * @param array<string, mixed> $loja
     */
    private static function abrirLink(int $id, array $pedido, array $loja): void
    {
        try {
            $url = InfinitePay::criarLink(
                $pedido['order_nsu'],
                Dinheiro::deCentavos((int) $pedido['valor_centavos']),
                $pedido['expira_em'],
                [],
                ['volta' => "{$loja['volta']}/carteira/deposito/{$id}"] + $loja
            );
        } catch (RuntimeException $e) {
            error_log("site: link do depósito {$id}: " . SiteAuditoria::resumir($e));
            // Sem link não há o que pagar: o pedido vence já e não ocupa o limite do dia.
            SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar($c, 'UPDATE deposito SET expira_em = now() WHERE deposito_id = ? AND url IS NULL', [$id]));
            throw new BusinessException('Não foi possível abrir o pagamento agora. Tente de novo em instantes.');
        }
        SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar($c, 'UPDATE deposito SET url = ? WHERE deposito_id = ? AND url IS NULL', [$url, $id]));
    }

    /**
     * Conta da InfinitePay do site, separada da conta da banca (`INFINITEPAY_*`). Fora de desenvolvimento e teste, os
     * endereços têm de ser https e o do aviso é obrigatório: sem ele, quem fecha a página paga e não recebe o crédito.
     *
     * @return array{handle: string, chave: string, descricao: string, aviso: string, volta: string, base: ?string}
     */
    private static function loja(): array
    {
        $env = fn (string $nome) => trim((string) getenv($nome));
        $local = in_array($env('APP_ENV'), ['development', 'test'], true);
        $loja = [
            'handle' => $env('SITE_INFINITEPAY_HANDLE'),
            'chave' => $env('SITE_INFINITEPAY_API_KEY'),
            'descricao' => 'Crédito Zooloo',
            'aviso' => $env('SITE_INFINITEPAY_URL_AVISO'),
            'volta' => rtrim($env('SITE_URL_PUBLICA'), '/'),
            // Provedor simulado da jornada de ponta a ponta.
            'base' => $env('APP_ENV') === 'test' ? ($env('SITE_INFINITEPAY_BASE') ?: null) : null,
        ];
        $https = fn (string $url) => str_starts_with($url, 'https://');
        if ($loja['handle'] === '' || $loja['volta'] === '' || (!$local && !($https($loja['aviso']) && $https($loja['volta'])))) {
            error_log('site: depósito sem SITE_INFINITEPAY_HANDLE, SITE_INFINITEPAY_URL_AVISO ou SITE_URL_PUBLICA (docs/design-docs/configuracao-ambiente.md)');
            throw new BusinessException('Os depósitos estão fechados no momento.');
        }
        return $loja;
    }
}
