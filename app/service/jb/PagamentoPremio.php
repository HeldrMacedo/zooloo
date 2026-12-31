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
    public const PRAZO_PADRAO = 6;
    public const DIA_FECHADO = 'Dia fechado. Pagamentos só a partir do próximo dia.';
    public const SEM_PERMISSAO = 'Vendedor sem permissão para pagar prêmios';
    public const NAO_PREMIADO = 'Bilhete não premiado';
    public const PREMIO_ALTERADO = 'Prêmio alterado, consulte novamente';
    public const BILHETE_DO_SITE = 'Bilhete do site: o prêmio entra sozinho no saldo da pessoa';
    public const AGUARDA_ENCERRAMENTO = 'Prêmio só pode ser pago depois do encerramento do sorteio';

    /**
     * Quem pagou o item (`pag.vendedor_id`, `pag.nome`); NULL = a banca (painel ou histórico sem
     * pagador). Fragmento único dos quatro cálculos de caixa: espera `js` (mov_jb_sorteio) e `jb`
     * (mov_jb). usuario_id não é único em cad_vendedor: um pagador só por pagamento (o dono do bilhete, se
     * o usuário for dele; senão o menor id), para o valor nunca contar em dois vendedores.
     */
    public const SQL_PAGADOR = "LEFT JOIN LATERAL (
                        SELECT p.vendedor_id, p.nome FROM cad_vendedor p WHERE p.usuario_id = js.pago_usuario_id
                        ORDER BY (p.vendedor_id = jb.vendedor_id) DESC, p.vendedor_id LIMIT 1
                    ) pag ON TRUE";

    public const VERSAO_OBRIGATORIA = 'versao_pagamento é obrigatória. Atualize o aplicativo e consulte o bilhete novamente';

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

    /** `versao_pagamento` do cliente: ausente/vazia = `null` (modo compatível); só texto é aceito. */
    public static function validarVersao($valor): ?string
    {
        if ($valor === null) return null;
        if (!is_string($valor)) throw new BusinessException('versao_pagamento inválida');
        $valor = trim($valor);
        return $valor === '' ? null : $valor;
    }

    /** Último dia (`Y-m-d`) em que o prêmio do sorteio ainda pode ser pago. */
    public static function prazoAte(string $data_sorteio, int $dias): string
    {
        return (new DateTimeImmutable($data_sorteio))->modify("+{$dias} day")->format('Y-m-d');
    }

    /**
     * Por que o bilhete não pode ser pago agora, ou `null` se há item a pagar. Itens no formato
     * de `situacao`. Com pagos e vencidos misturados (nada a pagar), vale o vencido.
     * `$pode_pagar` = `cad_vendedor.pode_pagar`, só no app (o painel paga por qualquer vendedor).
     */
    public static function motivo(string $cancelado, array $itens, bool $pode_pagar = true): ?string
    {
        if (!$pode_pagar) return self::SEM_PERMISSAO;
        if ($cancelado === 'S') return 'Bilhete cancelado';
        if (empty($itens)) return self::NAO_PREMIADO;

        if (!empty(self::aPagar($itens))) return null;
        if (array_filter($itens, fn ($i) => !empty($i['aguarda_encerramento']))) return self::AGUARDA_ENCERRAMENTO;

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

    /** Não pagos, no prazo e de sorteio já encerrado. */
    private static function aPagar(array $itens): array
    {
        return array_filter($itens, fn ($i) => $i['pago'] !== 'S' && !$i['expirado'] && empty($i['aguarda_encerramento']));
    }

    /**
     * Versão obrigatória no pagamento novo (padrão, desde 2026-12-21: sem vendedores em produção, não
     * há cliente antigo a proteger). `PAGAMENTO_EXIGE_VERSAO=0` no ambiente do PHP volta ao modo
     * compatível (sem versão ainda paga), sem deploy.
     */
    public static function exigeVersao(): bool
    {
        return getenv('PAGAMENTO_EXIGE_VERSAO') !== '0';
    }

    /**
     * Versão opaca do que seria pago agora: vendedor, bilhete e, dos itens a pagar, IDs ordenados e
     * valores exatos (centavos). Muda se entra/sai item, troca de item, valor ou vencimento.
     */
    public static function versao(int $vendedor_id, int $jb_id, array $a_pagar): string
    {
        $linhas = array_map(
            fn ($i) => $i['jb_sorteio_id'] . ':' . Dinheiro::de($i['sorteado_valor'])->centavos(),
            $a_pagar
        );
        sort($linhas, SORT_STRING);
        return hash('sha256', "pagamento-premio|{$vendedor_id}|{$jb_id}|" . implode(',', $linhas));
    }

    public static function prazoDias(PDO $conn): int
    {
        $dias = $conn->query('SELECT dias_prazo_premio FROM cfg_parametros ORDER BY parametros_id LIMIT 1')->fetchColumn();
        return $dias === false || $dias === null ? self::PRAZO_PADRAO : (int) $dias;
    }

    /** Itens premiados do bilhete do vendedor, com o que falta pagar. `$hoje` = `Y-m-d` em São Paulo. */
    public static function situacao(PDO $conn, int $jb_id, int $vendedor_id, string $hoje, bool $pode_pagar = true): array
    {
        $jb = self::bilhete($conn, $jb_id, $vendedor_id, false);
        $itens = self::itensPremiados($conn, $jb_id, self::prazoDias($conn), $hoje);
        $motivo = $jb['meio_pagamento'] === MeioPagamento::SALDO ? self::BILHETE_DO_SITE : self::motivo($jb['cancelado'], $itens, $pode_pagar);
        if ($motivo === null && FechamentoDia::diaFechado($conn, $vendedor_id, $hoje)) $motivo = self::DIA_FECHADO;
        $a_pagar = self::aPagar($itens);

        return [
            'jb_id'              => (int) $jb['jb_id'],
            'bilhete_numero'     => (int) $jb['bilhete_numero'],
            'string_autorizacao' => $jb['string_autorizacao'],
            'cancelado'          => $jb['cancelado'],
            'itens'              => $itens,
            'total_a_pagar'      => $motivo === null ? self::somaValores($a_pagar)->paraFloat() : 0.0,
            'pode_pagar'         => $motivo === null,
            'motivo'             => $motivo,
            'versao_pagamento'   => $motivo === null ? self::versao($vendedor_id, $jb_id, $a_pagar) : null,
        ];
    }

    /**
     * Paga os itens premiados, não pagos e no prazo. Reenvio com a mesma chave devolve o
     * comprovante gravado (`reenvio: true`) sem revalidar. `$agora` = `Y-m-d H:i:s` em São Paulo.
     * Chamar dentro de transação: o `FOR UPDATE` no mov_jb serializa pagamentos do mesmo bilhete.
     * `$exigir_permissao` (app) recusa pagamento novo de quem não tem `cad_vendedor.pode_pagar`, lido
     * sob a trava do bilhete; o reenvio de um pagamento já feito continua devolvendo o comprovante. O
     * painel paga por qualquer vendedor.
     * `$versao` = `versao_pagamento` da consulta que o operador confirmou: sob as travas, se o
     * que seria pago agora já não é o que ele viu, recusa antes do UPDATE. Ausente é aceito só no
     * modo compatível (`PAGAMENTO_EXIGE_VERSAO=0`) (`$exigir` null = `exigeVersao()`).
     */
    public static function pagar(
        PDO $conn, int $jb_id, int $vendedor_id, int $usuario_id, $chave, string $agora,
        bool $exigir_permissao = false, $versao = null, ?bool $exigir = null
    ): array
    {
        if (!$conn->inTransaction())
        {
            throw new LogicException('PagamentoPremio::pagar exige transação aberta');
        }

        $chave = self::validarChave($chave);
        $jb = self::bilhete($conn, $jb_id, $vendedor_id, true);
        if ($jb['meio_pagamento'] === MeioPagamento::SALDO) throw new BusinessException(self::BILHETE_DO_SITE);

        $usada = $conn->prepare('SELECT 1 FROM mov_jb_sorteio WHERE jb_id = :jb AND pagamento_chave = :chave LIMIT 1');
        $usada->execute([':jb' => $jb_id, ':chave' => $chave]);
        if ($usada->fetchColumn())
        {
            return self::comprovante($conn, $jb, $chave, true);
        }
        // Só pagamento novo olha a versão: o reenvio de chave já paga devolve o comprovante acima.
        $versao = self::validarVersao($versao);
        if ($exigir_permissao) self::exigirPermissao($conn, $vendedor_id, $usuario_id);

        // O pagamento entra no caixa do dia (`pago_em`) de quem paga: mesmo lock e mesma trava da venda,
        // para não mudar um dia já fechado. Ver FechamentoDia. Em ordem de id, para dois pagamentos
        // cruzados não se travarem com um fechamento no meio.
        $caixas = array_unique([$vendedor_id, self::vendedorPagador($conn, $vendedor_id, $usuario_id) ?? $vendedor_id]);
        sort($caixas);
        foreach ($caixas as $caixa) FechamentoDia::travarVenda($conn, $caixa);
        foreach ($caixas as $caixa)
        {
            if (FechamentoDia::diaFechado($conn, $caixa, substr($agora, 0, 10)))
            {
                throw new BusinessException(self::DIA_FECHADO);
            }
        }

        // Espera uma correção de resultado em andamento antes de ler os ganhadores. Mesma ordem de
        // travas do ResultadoGravacao::travarItens, para não haver deadlock.
        $conn->prepare('SELECT 1 FROM mov_jb_sorteio WHERE jb_id = :jb ORDER BY jb_sorteio_id FOR UPDATE')
             ->execute([':jb' => $jb_id]);

        $itens = self::itensPremiados($conn, $jb_id, self::prazoDias($conn), substr($agora, 0, 10));
        $motivo = self::motivo($jb['cancelado'], $itens);
        // Correção que tirou todos os prêmios: para quem confirmou uma versão, o conjunto mudou.
        if ($motivo === self::NAO_PREMIADO && $versao !== null) $motivo = self::PREMIO_ALTERADO;
        if ($motivo !== null) throw new BusinessException($motivo);

        $a_pagar = self::aPagar($itens);
        if ($versao === null)
        {
            if ($exigir ?? self::exigeVersao()) throw new BusinessException(self::VERSAO_OBRIGATORIA);
        }
        elseif (!hash_equals(self::versao($vendedor_id, $jb_id, $a_pagar), $versao))
        {
            throw new BusinessException(self::PREMIO_ALTERADO);
        }

        $ids = array_column($a_pagar, 'jb_sorteio_id');
        $update = $conn->prepare(
            "UPDATE mov_jb_sorteio
                SET sorteado_pago = 'S', sorteado_valor_pago = sorteado_valor,
                    pago_em = :agora, pago_usuario_id = :usuario, pagamento_chave = :chave
              WHERE jb_sorteio_id = ANY(CAST(:ids AS int[])) AND sorteado_pago = 'N'
                AND sorteado = 'S' AND sorteado_valor > 0"
        );
        $update->execute([
            ':agora'   => $agora,
            ':usuario' => $usuario_id,
            ':chave'   => $chave,
            ':ids'     => '{' . implode(',', $ids) . '}',
        ]);
        if ($update->rowCount() !== count($ids))
        {
            throw new BusinessException(self::PREMIO_ALTERADO);
        }

        return self::comprovante($conn, $jb, $chave, false);
    }

    /** Vendedor em cujo caixa o pagamento cai (mesma regra do SQL_PAGADOR); null = banca. */
    private static function vendedorPagador(PDO $conn, int $vendedor_id, int $usuario_id): ?int
    {
        $stmt = $conn->prepare(
            'SELECT vendedor_id FROM cad_vendedor WHERE usuario_id = :usuario
              ORDER BY (vendedor_id = :vid) DESC, vendedor_id LIMIT 1'
        );
        $stmt->execute([':usuario' => $usuario_id, ':vid' => $vendedor_id]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** `FOR SHARE`: uma revogação ou vale para este pagamento ou espera o commit dele. */
    private static function exigirPermissao(PDO $conn, int $vendedor_id, int $usuario_id): void
    {
        $stmt = $conn->prepare(
            "SELECT 1 FROM cad_vendedor
              WHERE vendedor_id = :vid AND usuario_id = :usuario AND ativo = 'S' AND pode_pagar = 'S' FOR SHARE"
        );
        $stmt->execute([':vid' => $vendedor_id, ':usuario' => $usuario_id]);
        if (!$stmt->fetchColumn()) throw new BusinessException(self::SEM_PERMISSAO);
    }

    private static function bilhete(PDO $conn, int $jb_id, int $vendedor_id, bool $travar): array
    {
        $stmt = $conn->prepare(
            'SELECT jb.jb_id, jb.bilhete_numero, jb.string_autorizacao, jb.cancelado, jb.meio_pagamento, v.nome AS vendedor_nome
               FROM mov_jb jb JOIN cad_vendedor v ON v.vendedor_id = jb.vendedor_id
              WHERE jb.jb_id = :jb AND jb.vendedor_id = :vid' . ($travar ? ' FOR UPDATE OF jb' : '')
        );
        $stmt->execute([':jb' => $jb_id, ':vid' => $vendedor_id]);
        $jb = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$jb) throw new BusinessException('Bilhete não encontrado');
        return $jb;
    }

    private static function itensPremiados(PDO $conn, int $jb_id, int $dias, string $hoje): array
    {
        $itens = self::itens(
            $conn,
            "js.jb_id = :jb AND js.sorteado = 'S' AND js.sorteado_valor > 0 AND ms.data_sorteio IS NOT NULL",
            [':jb' => $jb_id]
        );
        return array_map(function ($i) use ($dias, $hoje) {
            $prazo_ate = self::prazoAte($i['data_sorteio'], $dias);
            $em_aberto = $i['sorteado_pago'] !== 'S' && !$i['encerrado'];
            $i = array_diff_key($i, ['sorteado_valor_pago' => 0, 'encerrado' => 0]);
            $expirado = $i['sorteado_pago'] !== 'S' && $hoje > $prazo_ate;
            return $i + [
                'pago'      => $i['sorteado_pago'],
                'pago_em'   => $i['pago_em'],
                'prazo_ate' => $prazo_ate,
                'expirado'  => $expirado,
                'aguarda_encerramento' => $em_aberto && !$expirado,
            ];
        }, $itens);
    }

    /**
     * Comprovante por `pagamento_chave`: usa `sorteado_valor_pago` (gravado no momento do
     * pagamento) como `sorteado_valor` do item e no `total_pago`, para não mudar com uma
     * correção de resultado posterior (trigger de apuração pode zerar `sorteado_valor`).
     */
    private static function comprovante(PDO $conn, array $jb, string $chave, bool $reenvio): array
    {
        $itens = self::itens($conn, 'js.jb_id = :jb AND js.pagamento_chave = :chave', [':jb' => $jb['jb_id'], ':chave' => $chave]);
        $pago_em = $itens[0]['pago_em'] ?? null;
        $itens = array_map(function ($i) {
            $i['sorteado_valor'] = $i['sorteado_valor_pago'] ?? $i['sorteado_valor'];
            return array_diff_key($i, ['sorteado_pago' => 0, 'pago_em' => 0, 'sorteado_valor_pago' => 0, 'encerrado' => 0]);
        }, $itens);

        return [
            'jb_id'              => (int) $jb['jb_id'],
            'bilhete_numero'     => (int) $jb['bilhete_numero'],
            'string_autorizacao' => $jb['string_autorizacao'],
            'vendedor_nome'      => $jb['vendedor_nome'],
            'itens'              => $itens,
            'total_pago'         => self::somaValores($itens)->paraFloat(),
            'pago_em'            => $pago_em,
            'reenvio'            => $reenvio,
        ];
    }

    private static function itens(PDO $conn, string $where, array $params): array
    {
        $stmt = $conn->prepare(
            "SELECT js.jb_sorteio_id, ms.data_sorteio::text AS data_sorteio,
                    COALESCE(e.descricao_mobile, e.descricao) AS extracao_descricao,
                    m.apresentacao AS modalidade_apresentacao, js.palpites, js.sorteado_colocacao,
                    js.sorteado_valor, js.sorteado_valor_pago, js.sorteado_pago,
                    (ms.situacao = 'F' OR e.extracao_instantanea = 'S') AS encerrado,
                    to_char(js.pago_em, 'YYYY-MM-DD HH24:MI:SS') AS pago_em
               FROM mov_jb_sorteio js
               JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
               JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
               JOIN cad_modalidade m ON m.modalidade_id = js.modalidade_id
              WHERE {$where}
              ORDER BY ms.data_sorteio, js.jb_sorteio_id"
        );
        $stmt->execute($params);
        return array_map(fn ($i) => [
            'jb_sorteio_id'           => (int) $i['jb_sorteio_id'],
            'data_sorteio'            => $i['data_sorteio'],
            'extracao_descricao'      => $i['extracao_descricao'],
            'modalidade_apresentacao' => $i['modalidade_apresentacao'],
            'palpites'                => explode(',', $i['palpites']),
            'sorteado_colocacao'      => trim((string) $i['sorteado_colocacao']),
            'sorteado_valor'          => Dinheiro::de($i['sorteado_valor'])->paraFloat(),
            'sorteado_valor_pago'     => $i['sorteado_valor_pago'] === null ? null : Dinheiro::de($i['sorteado_valor_pago'])->paraFloat(),
            'sorteado_pago'           => $i['sorteado_pago'],
            'pago_em'                 => $i['pago_em'],
            'encerrado'               => (bool) $i['encerrado'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function somaValores(array $itens): Dinheiro
    {
        return Dinheiro::soma(array_map(fn ($i) => Dinheiro::de($i['sorteado_valor']), $itens));
    }
}
