<?php

/**
 * Regras da coleta: o coletor/gerente (`cad_coletor`) recolhe dinheiro do ponto (vendedor) ou
 * paga o ponto. Cada lançamento é uma linha de `mov_caixa_lancamentos` com `coletor_id`; as
 * triggers existentes mantêm `mov_caixa`.
 *
 * - `coleta`    = operação COLETA, `tipo_dc = 'D'` (saída do caixa do ponto);
 * - `pagamento` = operação PAGAMENTO COLETA, `tipo_dc = 'C'` (entrada no caixa do ponto).
 *
 * Saldo do ponto (quanto ele ainda deve ao coletor; negativo = o coletor deve ao ponto):
 *   a recolher = bilhetes ativos (total - comissão) - prêmios pagos
 *   saldo      = a recolher - (coletas - pagamentos)
 * `saldo_dia` / `acertado_dia` olham só a data pedida; `saldo_atual` é o acumulado desde o início
 * da coleta (`cfg_parametros.coleta_data_inicio`) até o fim da data pedida. Comissão fica com o
 * ponto, por isso é descontada. Somas em centavos inteiros.
 *
 * Ponto que entra na coleta depois: `cad_vendedor.coleta_data_inicio` (vale se não for anterior à
 * global) e `coleta_saldo_inicial`, o saldo trazido de fora nessa data.
 * O saldo nunca lê `mov_caixa`; `mov_caixa.anterior` é sempre 0 e não representa saldo acumulado.
 *
 * Recebe a conexão PDO; não abre nem fecha transação.
 */
final class Coleta
{
    /** Primeiro argumento de `pg_advisory_xact_lock(int, int)`: espaço de chaves da coleta. */
    public const LOCK_NAMESPACE = 70002;
    public const TIPOS = ['coleta' => 'D', 'pagamento' => 'C'];
    public const MAX_LOTE = 100;
    public const MAX_VALOR = 9999999.99;
    public const MAX_OBSERVACAO = 200;
    /** Tira o vendedor SITE (`v`) da coleta: não há dinheiro com ele. */
    public const SEM_SITE = "NOT EXISTS (SELECT 1 FROM site.parametro s WHERE s.chave = 'aposta_vendedor' AND s.valor = v.vendedor_id::text)";

    /** @return array{coletor_id:int, nome:string, area_id:?int} */
    public static function resolverColetor(PDO $conn, $usuario_id): array
    {
        if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

        $stmt = $conn->prepare(
            "SELECT coletor_id, nome, area_id FROM cad_coletor
             WHERE usuario_id = :uid AND ativo = 'S' ORDER BY coletor_id LIMIT 1"
        );
        $stmt->execute([':uid' => $usuario_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new BusinessException('Acesso restrito ao coletor.');

        return [
            'coletor_id' => (int) $row['coletor_id'],
            'nome'       => (string) $row['nome'],
            'area_id'    => $row['area_id'] !== null ? (int) $row['area_id'] : null,
        ];
    }

    /**
     * Vendedores das áreas do coletor (`cfg_coletor_area` ativa), ativos ou não: o inativo só fica
     * na carteira com saldo ou lançamento na data, e quem decide é `saldos`. Mesma regra do escopo
     * do gerente no painel (EscopoAcesso); cada área tem no máximo um gerente. O vendedor SITE fica fora: não tem caixa.
     *
     * @return array<int,string> vendedor_id => nome
     */
    public static function pontos(PDO $conn, array $coletor): array
    {
        $stmt = $conn->prepare(
            "SELECT v.vendedor_id, v.nome FROM cad_vendedor v
             WHERE v.area_id IN (
                   SELECT ca.area_id FROM cfg_coletor_area ca WHERE ca.coletor_id = :cid AND ca.ativo)
               AND " . self::SEM_SITE . '
             ORDER BY v.nome, v.vendedor_id'
        );
        $stmt->execute([':cid' => $coletor['coletor_id']]);

        $pontos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pontos[(int) $r['vendedor_id']] = (string) $r['nome'];
        }
        return $pontos;
    }

    /**
     * Início da coleta (`cfg_parametros.coleta_data_inicio`, `Y-m-d`); null = sem corte. O que
     * foi vendido, pago ou lançado antes dessa data não entra no saldo (foi acertado fora).
     */
    public static function dataInicio(PDO $conn): ?string
    {
        $v = $conn->query(
            'SELECT coleta_data_inicio FROM cfg_parametros WHERE coleta_data_inicio IS NOT NULL ORDER BY parametros_id LIMIT 1'
        )->fetchColumn();
        return $v === false || $v === null ? null : substr((string) $v, 0, 10);
    }

    /**
     * Saldos dos pontos informados na data (`Y-m-d`).
     *
     * `saldo_atual` é o acumulado de `$inicio` (inclusive; null = todo o histórico) até o fim de
     * `$data`; consultar um dia passado mostra o saldo como estava ao fim daquele dia.
     *
     * Vendedor inativo sem saldo e sem lançamento na data fica fora do resultado.
     *
     * @param array<int,string> $pontos vendedor_id => nome
     * @return array<int,array<string,mixed>> vendedor_id => ponto, na ordem de `$pontos`
     */
    public static function saldos(PDO $conn, array $pontos, string $data, ?string $inicio = null): array
    {
        if (!$pontos) return [];

        $ids = '{' . implode(',', array_map('intval', array_keys($pontos))) . '}';
        $ini = $inicio ?? '1900-01-01';
        $df  = (new DateTime($data))->modify('+1 day')->format('Y-m-d');
        $periodo = [':ids' => $ids, ':ini' => $ini, ':di' => $data, ':df' => $df];

        // Início de cada ponto: a data mais recente entre a global e a do cadastro (GREATEST ignora nulo).
        $inicios = "JOIN (SELECT vendedor_id AS ponto_id, GREATEST(CAST(:ini AS date), coleta_data_inicio) AS inicio
                          FROM cad_vendedor WHERE vendedor_id = ANY(:ids::int[])) p";

        $stmtCadastro = $conn->prepare(
            "SELECT vendedor_id, ativo,
                    CASE WHEN coleta_data_inicio >= :ini AND coleta_data_inicio < :df
                         THEN COALESCE(coleta_saldo_inicial, 0) ELSE 0 END AS saldo_inicial,
                    EXISTS (SELECT 1 FROM mov_caixa_lancamentos l
                            WHERE l.vendedor_id = cad_vendedor.vendedor_id AND l.coletor_id IS NOT NULL AND l.data = :di) AS lancou_no_dia
             FROM cad_vendedor WHERE vendedor_id = ANY(:ids::int[])"
        );
        $stmtCadastro->execute($periodo);
        $cadastro = self::porVendedor($stmtCadastro->fetchAll(PDO::FETCH_ASSOC));

        // O Pix e o saldo do site caíram na conta da banca: do bilhete sobra só a comissão, crédito do vendedor.
        $recolher = "CASE WHEN meio_pagamento = 'DINHEIRO' THEN total_bilhete ELSE 0 END - COALESCE(comissao_valor, 0)";
        $stmtVendas = $conn->prepare(
            "SELECT vendedor_id,
                    COALESCE(SUM({$recolher}), 0) AS total,
                    COALESCE(SUM({$recolher}) FILTER (WHERE data_hora >= :di), 0) AS dia,
                    MAX(data_hora) AS ultima_venda
             FROM mov_jb {$inicios} ON p.ponto_id = vendedor_id
             WHERE cancelado = 'N' AND data_hora >= p.inicio AND data_hora < :df
               AND data_hora >= :ini -- redundante: o plano corta o histórico antes do início global
             GROUP BY vendedor_id"
        );
        $stmtVendas->execute($periodo);
        $vendas = self::porVendedor($stmtVendas->fetchAll(PDO::FETCH_ASSOC));

        // Prêmio conta no dia em que foi pago (`pago_em`); pagamentos antigos, sem data, pela data
        // da venda. Só o que o próprio ponto pagou. Mesmo critério do CaixaResumo.
        $stmtPremios = $conn->prepare(
            "SELECT pag.vendedor_id,
                    COALESCE(SUM(js.sorteado_valor_pago), 0) AS total,
                    COALESCE(SUM(js.sorteado_valor_pago) FILTER (WHERE COALESCE(js.pago_em, jb.data_hora) >= :di), 0) AS dia
             FROM mov_jb_sorteio js JOIN mov_jb jb ON jb.jb_id = js.jb_id
             " . PagamentoPremio::SQL_PAGADOR . "
             {$inicios} ON p.ponto_id = pag.vendedor_id
             WHERE js.pago_usuario_id IN (SELECT usuario_id FROM cad_vendedor WHERE vendedor_id = ANY(:ids::int[]))
               AND js.sorteado_pago = 'S'
               AND COALESCE(js.pago_em, jb.data_hora) >= p.inicio AND COALESCE(js.pago_em, jb.data_hora) < :df
             GROUP BY pag.vendedor_id"
        );
        $stmtPremios->execute($periodo);
        $premios = self::porVendedor($stmtPremios->fetchAll(PDO::FETCH_ASSOC));

        // Acertado = coletas - pagamentos (D positivo, C negativo).
        $stmtAcertado = $conn->prepare(
            "SELECT vendedor_id,
                    COALESCE(SUM(CASE WHEN tipo_dc = 'D' THEN valor ELSE -valor END), 0) AS total,
                    COALESCE(SUM(CASE WHEN tipo_dc = 'D' THEN valor ELSE -valor END) FILTER (WHERE data = :di), 0) AS dia
             FROM mov_caixa_lancamentos {$inicios} ON p.ponto_id = vendedor_id
             WHERE coletor_id IS NOT NULL AND data >= p.inicio AND data < :df
             GROUP BY vendedor_id"
        );
        $stmtAcertado->execute($periodo);
        $acertado = self::porVendedor($stmtAcertado->fetchAll(PDO::FETCH_ASSOC));

        $lista = [];
        foreach ($pontos as $id => $nome) {
            // Centavos inteiros: soma exata, sem acumular erro de float.
            $inicial = self::centavos($cadastro[$id]['saldo_inicial'] ?? 0);
            $saldo = $inicial + self::centavos($vendas[$id]['total'] ?? 0) - self::centavos($premios[$id]['total'] ?? 0)
                   - self::centavos($acertado[$id]['total'] ?? 0);
            $ativo = ($cadastro[$id]['ativo'] ?? 'N') === 'S';
            if (!$ativo && $saldo === 0 && !($cadastro[$id]['lancou_no_dia'] ?? false)) continue;
            $lista[$id] = [
                'vendedor_id'   => $id,
                'nome'          => $nome,
                'ativo'         => $ativo,
                'saldo_dia'     => self::deCentavos(self::centavos($vendas[$id]['dia'] ?? 0) - self::centavos($premios[$id]['dia'] ?? 0)),
                'acertado_dia'  => self::deCentavos(self::centavos($acertado[$id]['dia'] ?? 0)),
                'saldo_atual'   => self::deCentavos($saldo),
                'tipo_sugerido' => $saldo > 0 ? 'coleta' : ($saldo < 0 ? 'pagamento' : null),
                'ultima_venda'  => $vendas[$id]['ultima_venda'] ?? null,
            ];
        }
        return $lista;
    }

    /** @param list<array<string,mixed>> $pontos saída de `saldos` (valores). */
    public static function totaisSaldos(array $pontos): array
    {
        $c = ['saldo_dia' => 0, 'acertado_dia' => 0, 'saldo_atual' => 0, 'a_coletar' => 0, 'a_pagar' => 0];
        foreach ($pontos as $p) {
            $saldo = self::centavos($p['saldo_atual']);
            $c['saldo_dia']    += self::centavos($p['saldo_dia']);
            $c['acertado_dia'] += self::centavos($p['acertado_dia']);
            $c['saldo_atual']  += $saldo;
            if ($saldo > 0) $c['a_coletar'] += $saldo;
            if ($saldo < 0) $c['a_pagar']   += -$saldo;
        }
        return ['qtd_pontos' => count($pontos)] + array_map([self::class, 'deCentavos'], $c);
    }

    /**
     * Serializa lançamentos no mesmo ponto até o commit: a trigger do caixa faz "select; se não
     * existe, insert" em `mov_caixa` e, sem isso, o primeiro lançamento do dia concorrente duplica
     * o caixa. Ordem crescente evita deadlock entre lotes com pontos em ordens diferentes.
     *
     * @param list<int> $vendedor_ids
     */
    public static function travarPontos(PDO $conn, array $vendedor_ids): void
    {
        $ids = array_unique(array_map('intval', $vendedor_ids));
        sort($ids);
        $stmt = $conn->prepare('SELECT pg_advisory_xact_lock(:ns, :vid)');
        foreach ($ids as $id) {
            $stmt->execute([':ns' => self::LOCK_NAMESPACE, ':vid' => $id]);
        }
    }

    /**
     * Valida e normaliza o lote. Tudo ou nada: qualquer item inválido lança `BusinessException`.
     *
     * @return list<array{chave:string, vendedor_id:int, tipo:string, valor:float, observacao:?string}>
     */
    public static function validarLote($lancamentos): array
    {
        if (!is_array($lancamentos) || !$lancamentos) {
            throw new BusinessException('Informe ao menos um lançamento');
        }
        if (count($lancamentos) > self::MAX_LOTE) {
            throw new BusinessException('Máximo de ' . self::MAX_LOTE . ' lançamentos por lote');
        }

        $itens = [];
        $chaves = [];
        foreach (array_values($lancamentos) as $i => $l) {
            $n = $i + 1;
            if (!is_array($l)) throw new BusinessException("Lançamento {$n} inválido");
            foreach (['chave', 'tipo', 'valor', 'vendedor_id', 'observacao'] as $campo) {
                if (isset($l[$campo]) && !is_scalar($l[$campo])) {
                    throw new BusinessException("Campo {$campo} do lançamento {$n} inválido");
                }
            }
            $chave = trim((string) ($l['chave'] ?? ''));
            if ($chave === '' || strlen($chave) > 64) {
                throw new BusinessException("Chave do lançamento {$n} inválida");
            }
            if (isset($chaves[$chave])) {
                throw new BusinessException("Chave repetida no lote (lançamento {$n})");
            }
            $chaves[$chave] = true;

            $tipo = (string) ($l['tipo'] ?? '');
            if (!isset(self::TIPOS[$tipo])) {
                throw new BusinessException("Tipo do lançamento {$n} inválido (coleta ou pagamento)");
            }

            $valor = Dinheiro::exato($l['valor'] ?? null);
            if ($valor === null || !$valor->ehPositivo() || $valor->maiorQue(Dinheiro::de(self::MAX_VALOR))) {
                throw new BusinessException("Valor do lançamento {$n} inválido");
            }

            $vendedor_id = filter_var($l['vendedor_id'] ?? null, FILTER_VALIDATE_INT);
            if ($vendedor_id === false || $vendedor_id <= 0) {
                throw new BusinessException("Ponto do lançamento {$n} inválido");
            }

            $obs = isset($l['observacao']) ? trim((string) $l['observacao']) : '';
            if (mb_strlen($obs) > self::MAX_OBSERVACAO) {
                throw new BusinessException('Observação muito longa (máximo ' . self::MAX_OBSERVACAO . ' caracteres)');
            }

            $itens[] = [
                'chave'       => $chave,
                'vendedor_id' => $vendedor_id,
                'tipo'        => $tipo,
                'valor'       => $valor->paraFloat(),
                'observacao'  => $obs !== '' ? $obs : null,
            ];
        }
        return $itens;
    }

    /**
     * Grava o lote (idempotente por `chave`). Chamar dentro de transação.
     *
     * @param array<int,string> $pontos `pontos()` do coletor
     * @return list<array<string,mixed>> recibos na ordem do lote
     */
    public static function lancar(PDO $conn, array $coletor, array $pontos, array $itens, string $agora): array
    {
        // Trava antes de ler: a busca da chave, a checagem de chave excluída e o INSERT ficam
        // serializados com `excluir` e com outro lote no mesmo ponto.
        self::travarPontos($conn, array_column($itens, 'vendedor_id'));

        $operacoes = self::operacoes($conn);
        $data = substr($agora, 0, 10);
        $cid  = $coletor['coletor_id'];
        $inicio = self::dataInicio($conn);
        $doLote = array_intersect_key($pontos, array_flip(array_column($itens, 'vendedor_id')));
        $carteira = self::saldos($conn, $doLote, $data, $inicio); // sem os inativos já quitados

        $insert = $conn->prepare(
            "INSERT INTO mov_caixa_lancamentos
                (data, data_hora, vendedor_id, operacao_id, historico, valor, tipo_dc, lancado_usuario_id, coletor_id, chave_idempotencia)
             VALUES (:data, :agora, :vid, :op, :obs, :valor, :dc, (SELECT usuario_id FROM cad_coletor WHERE coletor_id = :cid), :cid2, :chave)
             ON CONFLICT (coletor_id, chave_idempotencia) WHERE chave_idempotencia IS NOT NULL DO NOTHING
             RETURNING lancamento_id"
        );
        $existente = $conn->prepare(
            "SELECT lancamento_id, vendedor_id, valor, tipo_dc, historico,
                    to_char(data_hora, 'YYYY-MM-DD HH24:MI:SS') AS data_hora
             FROM mov_caixa_lancamentos WHERE coletor_id = :cid AND chave_idempotencia = :chave"
        );
        $excluida = $conn->prepare(
            'SELECT 1 FROM mov_coleta_chave_excluida WHERE coletor_id = :cid AND chave_idempotencia = :chave'
        );
        $buscar = function (array $item) use ($existente, $cid): ?array {
            $existente->execute([':cid' => $cid, ':chave' => $item['chave']]);
            $e = $existente->fetch(PDO::FETCH_ASSOC);
            if (!$e) return null;
            if ((int) $e['vendedor_id'] !== $item['vendedor_id'] || $e['tipo_dc'] !== self::TIPOS[$item['tipo']]
                || self::centavos($e['valor']) !== self::centavos($item['valor'])) {
                throw new BusinessException('Chave de lançamento já usada com outros dados');
            }
            return $e;
        };

        $gravados = [];
        foreach ($itens as $i => $item) {
            $n = $i + 1;
            // Reenvio: devolve o original mesmo que o ponto tenha saído da carteira depois.
            $e = $buscar($item);
            if ($e === null) {
                $excluida->execute([':cid' => $cid, ':chave' => $item['chave']]);
                if ($excluida->fetchColumn() !== false) {
                    throw new BusinessException("O lançamento {$n} já foi registrado e depois excluído; confira em Lançamentos do dia");
                }
                if (!isset($carteira[$item['vendedor_id']])) {
                    throw new BusinessException("Ponto do lançamento {$n} não encontrado na sua carteira");
                }
                $insert->execute([
                    ':data' => $data, ':agora' => $agora, ':vid' => $item['vendedor_id'], ':op' => $operacoes[$item['tipo']],
                    ':obs' => $item['observacao'], ':valor' => $item['valor'], ':dc' => self::TIPOS[$item['tipo']],
                    ':cid' => $cid, ':cid2' => $cid, ':chave' => $item['chave'],
                ]);
                $id = $insert->fetchColumn();
                if ($id !== false) {
                    $gravados[] = ['item' => $item, 'lancamento_id' => (int) $id, 'repetido' => false, 'data_hora' => $agora];
                    continue;
                }
                // Mesma chave gravada por outra transação em outro ponto (não coberta pela trava).
                $e = $buscar($item);
                if ($e === null) throw new BusinessException('Chave de lançamento já usada com outros dados');
            }
            // O recibo de um reenvio é o do lançamento original (data, hora e observação).
            $item['observacao'] = $e['historico'];
            $gravados[] = ['item' => $item, 'lancamento_id' => (int) $e['lancamento_id'], 'repetido' => true, 'data_hora' => $e['data_hora']];
        }

        // Ponto que saiu da carteira: recibo com o nome, mas sem saldo (o coletor não vê mais o saldo dele).
        $nomes  = $pontos + self::nomesVendedores($conn, array_diff(array_column($itens, 'vendedor_id'), array_keys($pontos)));
        $saldos = self::saldos($conn, $doLote, $data, $inicio);
        $recibos = [];
        foreach ($gravados as $g) {
            $vid = $g['item']['vendedor_id'];
            $recibos[] = self::recibo(
                $g['lancamento_id'], $vid, $nomes[$vid] ?? '', $g['item']['tipo'],
                $g['item']['valor'], $g['item']['observacao'], $cid, $coletor['nome'], $g['data_hora'],
                $g['repetido'], $saldos[$vid]['saldo_atual'] ?? null
            );
        }
        return $recibos;
    }

    /**
     * @param list<int> $ids
     * @return array<int,string>
     */
    private static function nomesVendedores(PDO $conn, array $ids): array
    {
        if (!$ids) return [];
        $stmt = $conn->prepare('SELECT vendedor_id, nome FROM cad_vendedor WHERE vendedor_id = ANY(:ids::int[])');
        $stmt->execute([':ids' => '{' . implode(',', array_map('intval', $ids)) . '}']);
        $r = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $r[(int) $row['vendedor_id']] = (string) $row['nome'];
        return $r;
    }

    /**
     * Lançamentos da carteira na data, mais recentes primeiro. `permite_exclusao` = do próprio
     * coletor e lançado hoje (`$hoje`).
     */
    public static function lancamentos(PDO $conn, array $coletor, array $pontos, string $data, string $hoje): array
    {
        if (!$pontos) return [];

        $stmt = $conn->prepare(
            "SELECT l.lancamento_id, l.vendedor_id, l.valor, l.tipo_dc, l.historico, l.data, l.data_hora,
                    l.coletor_id, c.nome AS coletor_nome
             FROM mov_caixa_lancamentos l
             LEFT JOIN cad_coletor c ON c.coletor_id = l.coletor_id
             WHERE l.coletor_id IS NOT NULL AND l.data = :data AND l.vendedor_id = ANY(:ids::int[])
             ORDER BY l.data_hora DESC, l.lancamento_id DESC"
        );
        $stmt->execute([':data' => $data, ':ids' => '{' . implode(',', array_keys($pontos)) . '}']);

        $lista = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $vid = (int) $r['vendedor_id'];
            $lista[] = self::recibo(
                (int) $r['lancamento_id'], $vid, $pontos[$vid], $r['tipo_dc'] === 'D' ? 'coleta' : 'pagamento',
                self::reais($r['valor']), $r['historico'], (int) $r['coletor_id'], (string) $r['coletor_nome'],
                substr((string) $r['data_hora'], 0, 19), false, null
            ) + ['permite_exclusao' => (int) $r['coletor_id'] === $coletor['coletor_id'] && substr((string) $r['data'], 0, 10) === $hoje];
        }
        return $lista;
    }

    public static function totaisLancamentos(array $lancamentos): array
    {
        $c = ['coleta' => 0, 'pagamento' => 0];
        foreach ($lancamentos as $l) $c[$l['tipo']] += self::centavos($l['valor']);
        return ['quantidade' => count($lancamentos)] + array_map([self::class, 'deCentavos'], $c);
    }

    /**
     * Exclui o lançamento do próprio coletor feito hoje; a trigger BEFORE DELETE estorna
     * `mov_caixa`. A chave fica registrada em `mov_coleta_chave_excluida` para um reenvio atrasado
     * não recriar o lançamento.
     */
    public static function excluir(PDO $conn, array $coletor, int $lancamento_id, string $hoje): void
    {
        $sql = 'SELECT vendedor_id, data, chave_idempotencia FROM mov_caixa_lancamentos WHERE lancamento_id = :id AND coletor_id = :cid';
        $params = [':id' => $lancamento_id, ':cid' => $coletor['coletor_id']];

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        $l = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$l) throw new BusinessException('Lançamento não encontrado');

        // Mesma trava de `lancar`: um reenvio concorrente da chave espera a exclusão terminar.
        self::travarPontos($conn, [(int) $l['vendedor_id']]);
        $stmt = $conn->prepare($sql . ' FOR UPDATE');
        $stmt->execute($params);
        $l = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$l) throw new BusinessException('Lançamento não encontrado');
        if (substr((string) $l['data'], 0, 10) !== $hoje) {
            throw new BusinessException('O lançamento só pode ser excluído no dia em que foi feito');
        }

        if ($l['chave_idempotencia'] !== null) {
            $conn->prepare(
                'INSERT INTO mov_coleta_chave_excluida (coletor_id, chave_idempotencia, lancamento_id, vendedor_id)
                 VALUES (:cid, :chave, :id, :vid) ON CONFLICT DO NOTHING'
            )->execute([':cid' => $coletor['coletor_id'], ':chave' => $l['chave_idempotencia'], ':id' => $lancamento_id, ':vid' => (int) $l['vendedor_id']]);
        }
        $conn->prepare('DELETE FROM mov_caixa_lancamentos WHERE lancamento_id = :id')->execute([':id' => $lancamento_id]);
    }

    /** @return array{coleta:int, pagamento:int} */
    private static function operacoes(PDO $conn): array
    {
        $rows = $conn->query(
            "SELECT descricao, operacao_id FROM mov_caixa_operacao WHERE descricao IN ('COLETA', 'PAGAMENTO COLETA') AND ativo = 'S'"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!isset($rows['COLETA'], $rows['PAGAMENTO COLETA'])) {
            throw new Exception('Operações de coleta não cadastradas (migration 2026-11-29_coleta_lancamentos.sql)');
        }
        return ['coleta' => (int) $rows['COLETA'], 'pagamento' => (int) $rows['PAGAMENTO COLETA']];
    }

    private static function recibo(
        int $id, int $vendedor_id, string $vendedor_nome, string $tipo, float $valor, ?string $obs,
        int $coletor_id, string $coletor_nome, string $data_hora, bool $repetido, ?float $saldo_atual
    ): array {
        return [
            'lancamento_id' => $id,
            'vendedor_id'   => $vendedor_id,
            'vendedor_nome' => $vendedor_nome,
            'tipo'          => $tipo,
            'valor'         => self::reais($valor),
            'observacao'    => $obs,
            'data_hora'     => $data_hora,
            'coletor_id'    => $coletor_id,
            'coletor_nome'  => $coletor_nome,
            'repetido'      => $repetido,
            'saldo_atual'   => $saldo_atual,
        ];
    }

    private static function porVendedor(array $rows): array
    {
        $r = [];
        foreach ($rows as $row) $r[(int) $row['vendedor_id']] = $row;
        return $r;
    }

    private static function reais($v): float
    {
        return Dinheiro::de($v)->paraFloat();
    }

    /** Valor em reais (numeric do banco, string ou float) para centavos inteiros. */
    private static function centavos($v): int
    {
        return Dinheiro::de($v)->centavos();
    }

    private static function deCentavos(int $c): float
    {
        return Dinheiro::deCentavos($c)->paraFloat();
    }
}
