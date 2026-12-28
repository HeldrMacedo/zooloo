<?php

final class PainelGestao
{
    public static function consultar(PDO $db, array $entrada): ?array
    {
        if (!in_array(EscopoAcesso::perfil(), [EscopoAcesso::MASTER, EscopoAcesso::ADMIN, EscopoAcesso::GERENTE], true)) {
            return null;
        }

        $inicio = $entrada['inicio'] ?? date('Y-m-d', strtotime('-13 days'));
        $fim = $entrada['fim'] ?? date('Y-m-d');
        foreach ([$inicio, $fim] as $data) {
            $dia = is_string($data) ? DateTimeImmutable::createFromFormat('!Y-m-d', $data) : false;
            if (!$dia || $dia->format('Y-m-d') !== $data || $data < '0001-01-01') {
                throw new InvalidArgumentException('Informe datas válidas.');
            }
        }
        if ($inicio > $fim || (new DateTimeImmutable($inicio))->diff($dia)->days >= 366) {
            throw new InvalidArgumentException('Escolha até 366 dias, com início anterior ou igual ao fim.');
        }

        $modalidades = $db->query('SELECT modalidade_id, apresentacao FROM cad_modalidade ORDER BY apresentacao')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        $params = [];
        $area = EscopoAcesso::condicaoArea('ae.area_id', $params);
        $escopo = $area ? "AND EXISTS (SELECT 1 FROM cfg_area_extracao ae WHERE ae.extracao_id = e.extracao_id
                            AND ae.ativo AND {$area})" : '';
        $stmt = $db->prepare("SELECT e.extracao_id, e.descricao FROM cad_extracao e
            WHERE e.filtro_banca = 1 {$escopo} ORDER BY e.descricao");
        $stmt->execute($params);
        $extracoes = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $modalidade = self::opcao($entrada, 'modalidade', $modalidades);
        $extracao = self::opcao($entrada, 'extracao', [-1 => 'Só regulares'] + $extracoes);
        $posicao = self::opcao($entrada, 'posicao', array_fill(1, 10, true));
        $periodo = [':inicio' => $inicio, ':fim' => $fim];
        $movimento = self::movimento($db, $periodo, $modalidade);
        $historico = self::historico($db, $periodo, $extracao, $posicao, $extracoes);
        return compact('inicio', 'fim', 'modalidades', 'extracoes', 'modalidade', 'extracao', 'posicao',
                       'movimento', 'historico');
    }

    private static function opcao(array $entrada, string $nome, array $opcoes): int
    {
        $id = filter_var($entrada[$nome] ?? 0, FILTER_VALIDATE_INT);
        if ($id !== 0 && ($id === false || !isset($opcoes[$id]))) {
            throw new InvalidArgumentException('Filtro indisponível. Revise a seleção.');
        }
        return $id;
    }

    private static function movimento(PDO $db, array $params, int $modalidade): array
    {
        $area = EscopoAcesso::condicaoArea('jb.area_id', $params) ?? 'TRUE';
        $filtro = $modalidade ? 'AND js.modalidade_id = :modalidade' : '';
        if ($modalidade) {
            $params[':modalidade'] = $modalidade;
        }
        // Cada item pode gerar dois eventos em dias diferentes. Só a venda conta bilhete.
        $stmt = $db->prepare("
            WITH itens AS NOT MATERIALIZED (
                SELECT jb.jb_id, jb.data_hora, jb.cancelado, js.modalidade_id, js.total_sorteio,
                       js.comissao_sorteio, js.sorteado_valor, js.sorteado_pago, js.sorteado_valor_pago,
                       COALESCE(js.pago_em, jb.data_hora) AS pagamento
                FROM mov_jb jb JOIN mov_jb_sorteio js ON js.jb_id = jb.jb_id
                WHERE {$area} {$filtro}
            ), periodo AS (
                SELECT CAST(:inicio AS date) AS inicio, CAST(:fim AS date) + 1 AS limite
            ), eventos AS (
                SELECT data_hora::date AS dia, modalidade_id, jb_id AS bilhete, total_sorteio AS vendas,
                       comissao_sorteio AS comissoes, sorteado_valor AS premios, 0 AS pagos
                FROM itens CROSS JOIN periodo
                WHERE cancelado = 'N' AND data_hora >= inicio AND data_hora < limite
                UNION ALL
                SELECT pagamento::date, modalidade_id, NULL, 0, 0, 0, COALESCE(sorteado_valor_pago,0)
                FROM itens CROSS JOIN periodo
                WHERE sorteado_pago = 'S' AND pagamento >= inicio AND pagamento < limite
            )
            SELECT dia, modalidade_id, COUNT(DISTINCT bilhete) AS bilhetes, COUNT(bilhete) AS apostas,
                   COALESCE(SUM(vendas),0) AS vendas, COALESCE(SUM(comissoes),0) AS comissoes,
                   COALESCE(SUM(premios),0) AS premios, COALESCE(SUM(pagos),0) AS pagos,
                   COALESCE(SUM(vendas - comissoes - pagos),0) AS saldo
            FROM eventos GROUP BY GROUPING SETS ((), (dia), (modalidade_id))
            ORDER BY vendas DESC, modalidade_id, dia");
        $stmt->execute($params);
        $dados = ['dias' => [], 'modalidades' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            if ($linha['dia'] !== null) {
                $dados['dias'][$linha['dia']] = $linha;
            } elseif ($linha['modalidade_id'] !== null) {
                $dados['modalidades'][$linha['modalidade_id']] = $linha;
            } else {
                $dados['total'] = $linha;
            }
        }
        return $dados;
    }

    private static function historico(PDO $db, array $params, int $extracao, int $posicao, array $extracoes): array
    {
        $params[':ids'] = '{' . implode(',', $extracao > 0 ? [$extracao] : array_keys($extracoes)) . '}';
        $params[':posicao'] = $posicao;
        $regulares = $extracao === -1 ? "AND e.extracao_instantanea IS DISTINCT FROM 'S'" : '';
        // Uma extração instantânea pode ser comum a várias áreas, mas cada sorteio é de um item.
        $area = EscopoAcesso::condicaoArea('jb.area_id', $params);
        $escopo = $area ? "AND (e.extracao_instantanea IS DISTINCT FROM 'S' OR EXISTS (
            SELECT 1 FROM mov_jb_sorteio js JOIN mov_jb jb ON jb.jb_id = js.jb_id
            WHERE js.sorteio_id = s.sorteio_id AND {$area}))" : '';
        $stmt = $db->prepare("
            WITH resultados AS (
                SELECT s.sorteio_id, e.extracao_instantanea, lpad(trim(n.valor),4,'0') AS milhar
                FROM mov_sorteio s
                JOIN cad_extracao e ON e.extracao_id = s.extracao_id
                CROSS JOIN LATERAL unnest(string_to_array(s.numeros_sorteados, ',')) WITH ORDINALITY n(valor, pos)
                WHERE s.situacao = 'F' AND s.data_sorteio BETWEEN :inicio AND :fim
                  AND s.extracao_id = ANY(CAST(:ids AS integer[]))
                  {$regulares} {$escopo}
                  AND n.pos = COALESCE(NULLIF(CAST(:posicao AS integer),0), n.pos)
                  AND trim(n.valor) ~ '^[0-9]{1,4}$'
            ), numeros AS (
                SELECT sorteio_id, extracao_instantanea, milhar, right(milhar,2) AS dezena, g.grupo
                FROM resultados LEFT JOIN int_grupo g ON g.final_grupo_id = right(milhar,2)::integer
            ), contagens AS (
                SELECT CASE
                           WHEN GROUPING(milhar) = 0 THEN 'milhar'
                           WHEN GROUPING(dezena) = 0 THEN 'dezena'
                           WHEN GROUPING(grupo) = 0 THEN 'grupo'
                           ELSE 'total'
                       END AS tipo,
                       COALESCE(milhar, dezena, grupo) AS numero,
                       count(*) AS quantidade, count(DISTINCT sorteio_id) AS sorteios,
                       count(DISTINCT sorteio_id) FILTER (WHERE extracao_instantanea = 'S') AS instantaneos
                FROM numeros GROUP BY GROUPING SETS ((), (milhar), (dezena), (grupo))
            ), ranking AS (
                SELECT *, row_number() OVER (PARTITION BY tipo ORDER BY quantidade DESC, numero) AS ordem
                FROM contagens
            )
            SELECT * FROM ranking WHERE ordem <= 10 ORDER BY tipo, ordem");
        $stmt->execute($params);
        $dados = ['milhar' => [], 'dezena' => [], 'grupo' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            if ($linha['tipo'] === 'total') {
                $dados['total'] = $linha;
            } elseif ($linha['numero'] !== null) {
                $dados[$linha['tipo']][$linha['numero']] = $linha['quantidade'];
            }
        }
        return $dados;
    }
}
