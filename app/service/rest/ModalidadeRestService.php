<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

class ModalidadeRestService {
    /**
     * Jogos compostos: a trigger `func_trg_mv_jb_sorteio_atualiza_palpites` grava as linhas
     * expandidas com o `modalidade_id` da Milhar/Centena/Dezena e aplica `cfg_palpite_cotado`
     * por esse id. A cotação cadastrada na própria modalidade composta é ignorada.
     */
    private const COMPONENTES = [
        'MC'  => ['M', 'C'],
        'MCD' => ['M', 'C', 'D'],
        'CD'  => ['C', 'D'],
        'MI'  => ['M'],
        'CI'  => ['C'],
        'MCI' => ['M', 'C'],
    ];

    /**
     * Jogos da Home, por filtro_banca. `parametro` = coluna de cfg_parametros que liga o jogo para
     * a banca toda (o Jogo do Bicho não tem).
     */
    private const JOGOS = [
        1 => ['sigla' => 'JB',  'nome' => 'Jogo do Bicho', 'parametro' => null],
        2 => ['sigla' => 'QUI', 'nome' => 'Quininha',      'parametro' => 'ativo_quininha'],
        3 => ['sigla' => 'SEN', 'nome' => 'Seninha',       'parametro' => 'ativo_seninha'],
        4 => ['sigla' => 'LOT', 'nome' => 'Lotinha',       'parametro' => 'ativo_lotinha'],
        // Milhar, Centena, Dezena e Grupo instantâneos (JogoInstantaneo::FILTRO_BANCA).
        5 => ['sigla' => 'INST', 'nome' => 'Mod. Instantânea', 'parametro' => 'ativo_instantaneo'],
    ];

    /**
     * O jogo (filtro_banca) está desligado em cfg_parametros? Sem parâmetros cadastrados = ligado.
     * Mesma regra de `jogos`, usada também pelo BilheteRestService::registrar.
     */
    public static function jogoDesligado(\PDO $conn, int $filtroBanca): bool
    {
        $parametro = self::JOGOS[$filtroBanca]['parametro'] ?? null;
        if ($parametro === null)
        {
            return false;
        }
        $valor = $conn->query("SELECT {$parametro} FROM cfg_parametros ORDER BY parametros_id LIMIT 1")->fetchColumn();
        return trim((string) $valor) === 'N';
    }

    /** cfg_parametros.modo_resultado_instantaneo (N, C ou A). Sem parâmetros ou valor fora = N. */
    public static function modoResultadoInstantaneo(\PDO $conn): string
    {
        $valor = trim((string) $conn->query(
            'SELECT modo_resultado_instantaneo FROM cfg_parametros ORDER BY parametros_id LIMIT 1'
        )->fetchColumn());
        return in_array($valor, ['N', 'C', 'A'], true) ? $valor : 'N';
    }

    /** Nome do jogo para mensagens ("Quininha"). */
    public static function nomeDoJogo(int $filtroBanca): string
    {
        return self::JOGOS[$filtroBanca]['nome'] ?? 'Jogo';
    }

    /**
     * Jogos que o app oferece na Home: int_jogo ativo com ao menos uma modalidade ativa e, nos
     * jogos de dezenas, cfg_parametros.ativo_<jogo> diferente de 'N' (sem parâmetros cadastrados
     * = ligado). Vale para a banca toda, exceto os instantâneos, que dependem da área do
     * vendedor (cfg_area_extracao). Devolve [{filtro_banca, sigla, nome}] na ordem JB,
     * Quininha, Seninha, Lotinha, Mod. Instantânea; o item 5 traz também `modo_resultado`
     * (N, C ou A).
     */
    public static function jogos($param)
    {
        try
        {
            TTransaction::open('permission');
            $conn = TTransaction::get();

            $comModalidade = $conn->query(
                "SELECT DISTINCT j.filtro_banca
                 FROM int_jogo j
                 JOIN cad_modalidade m ON m.jogo_id = j.jogo_id
                 WHERE j.ativo = 'S' AND m.ativo = 'S'"
            )->fetchAll(\PDO::FETCH_COLUMN);
            $comModalidade = array_map('intval', $comModalidade);

            // Os instantâneos só aparecem na área ligada à extração deles (cfg_area_extracao).
            $stmt = $conn->prepare("SELECT area_id FROM cad_vendedor WHERE usuario_id = ? AND ativo = 'S' LIMIT 1");
            $stmt->execute([$param['_auth']['id'] ?? 0]);
            $area = $stmt->fetchColumn();
            if ($area !== false && JogoInstantaneo::foraDaArea($conn, (int) $area))
            {
                $comModalidade = array_diff($comModalidade, [JogoInstantaneo::FILTRO_BANCA]);
            }

            $result = [];
            foreach (self::JOGOS as $filtro => $jogo)
            {
                if (in_array($filtro, $comModalidade, true) && !self::jogoDesligado($conn, $filtro))
                {
                    $item = ['filtro_banca' => $filtro, 'sigla' => $jogo['sigla'], 'nome' => $jogo['nome']];
                    if ($filtro === 5)
                    {
                        // Como o app mostra o resultado da venda instantânea (revelação em cartas).
                        $item['modo_resultado'] = self::modoResultadoInstantaneo($conn);
                    }
                    $result[] = $item;
                }
            }

            TTransaction::close();
            return $result;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Lista as modalidades cadastradas filtradas por filtro_banca (1=JB, 2=Quininha, 3=Seninha,
     * 4=Lotinha, 5=jogos instantâneos). Os instantâneos têm `filtro_banca` 5 no int_jogo, por isso
     * não saem na lista do Jogo do Bicho.
     */
    public static function listar($param)
    {
        try
        {
            $filtro_banca = (int) ($param["data"]["filtro_banca"] ?? $param["filtro_banca"] ?? 1);

            TTransaction::open("permission");
            $conn = TTransaction::get();

            $sql = "
                SELECT
                    m.modalidade_id,
                    m.apresentacao,
                    m.ordem,
                    m.limite_palpite,
                    m.limite_aceite,
                    m.limite_descarga,
                    m.multiplicador,
                    m.multiplicador_colocacao_01,
                    m.multiplicador_colocacao_02,
                    m.multiplicador_colocacao_03,
                    m.multiplicador_colocacao_04,
                    m.multiplicador_colocacao_05,
                    m.qtd_dezenas_grade,
                    m.qtd_premios,
                    m.qtd_max_palpites,
                    m.ativo,
                    j.jogo_id,
                    j.filtro_banca,
                    j.descricao_grupo,
                    j.descricao AS jogo_descricao,
                    TRIM(j.abreviacao) AS abreviacao,
                    j.tamanho_max,
                    j.qtd_colocacao_premio,
                    j.informar_valores_modalidade,
                    j.orientacao
                FROM cad_modalidade m
                JOIN int_jogo j ON j.jogo_id = m.jogo_id
                WHERE j.filtro_banca = :filtro_banca
                  AND j.ativo = 'S'
                ORDER BY m.ordem ASC, m.modalidade_id ASC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute([':filtro_banca' => $filtro_banca]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            $palpitesCotados = self::palpitesCotadosPorModalidade($conn, $rows);

            TTransaction::close();

            $result = [];
            foreach ($rows as $row)
            {
                $modalidade_id = (int) $row['modalidade_id'];
                $result[] = [
                    'modalidade_id'               => $modalidade_id,
                    'id'                          => $modalidade_id,
                    'apresentacao'                => $row['apresentacao'],
                    'nome'                        => $row['apresentacao'],
                    'ordem'                       => (int) $row['ordem'],
                    'multiplicador'               => (float) $row['multiplicador'],
                    'limite_palpite'              => Dinheiro::de($row['limite_palpite'])->paraFloat(),
                    'limite_aceite'               => Dinheiro::de($row['limite_aceite'])->paraFloat(),
                    'limite_descarga'             => Dinheiro::de($row['limite_descarga'])->paraFloat(),
                    'ativo'                       => $row['ativo'],
                    'ativa'                       => $row['ativo'] === 'S',
                    'jogo_id'                     => (int) $row['jogo_id'],
                    'filtro_banca'                => (int) $row['filtro_banca'],
                    'descricao_grupo'             => $row['descricao_grupo'],
                    'jogo_descricao'              => $row['jogo_descricao'],
                    'sigla'                       => trim($row['abreviacao']),
                    'abreviacao'                  => trim($row['abreviacao']),
                    'digitos'                     => (int) $row['tamanho_max'],
                    'tamanho_max'                 => (int) $row['tamanho_max'],
                    'qtd_colocacao_premio'        => (int) $row['qtd_colocacao_premio'],
                    'informar_valores_modalidade' => $row['informar_valores_modalidade'],
                    'orientacao'                  => $row['orientacao'],
                    'multiplicador_colocacao_01'  => (float) $row['multiplicador_colocacao_01'],
                    'multiplicador_colocacao_02'  => (float) $row['multiplicador_colocacao_02'],
                    'multiplicador_colocacao_03'  => (float) $row['multiplicador_colocacao_03'],
                    'multiplicador_colocacao_04'  => (float) $row['multiplicador_colocacao_04'],
                    'multiplicador_colocacao_05'  => (float) $row['multiplicador_colocacao_05'],
                    'palpites_cotados'            => $palpitesCotados[$modalidade_id] ?? [],
                    // Quininha/Seninha/Lotinha: marcar qtd_dezenas dezenas de 01 a qtd_dezenas_grade.
                    'qtd_dezenas'                 => (int) $row['multiplicador'],
                    'qtd_dezenas_grade'           => (int) $row['qtd_dezenas_grade'],
                    // Jogos instantâneos: colocação até qtd_premios; qtd_max_palpites null = sem limite.
                    'qtd_premios'                 => (int) $row['qtd_premios'],
                    'qtd_max_palpites'            => $row['qtd_max_palpites'] === null ? null : (int) $row['qtd_max_palpites'],
                ];
            }

            return $result;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Retorna as modalidades disponíveis para um sorteio na área do vendedor.
     * Inclui cotação (cfg_area_cotacao), limite da área (cfg_area_limite) e
     * informações do jogo (int_jogo) necessárias para a UI do app.
     */
    public static function disponiveis($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            $sorteio_id = (int) ($param['sorteio_id'] ?? 0);

            if (!$usuario_id)
            {
                throw new BusinessException('Usuário não autenticado');
            }
            if (!$sorteio_id)
            {
                throw new BusinessException('sorteio_id é obrigatório');
            }

            TTransaction::open('permission');

            $vendedor   = self::getVendedor($usuario_id);
            $area_id    = $vendedor->area_id;

            $conn = TTransaction::get();

            // Busca o sorteio para obter extracao_id
            $stmtS = $conn->prepare(
                'SELECT ms.extracao_id, e.filtro_banca FROM mov_sorteio ms
                 JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
                 WHERE ms.sorteio_id = :id AND ms.situacao = \'A\''
            );
            $stmtS->execute([':id' => $sorteio_id]);
            $sorteio = $stmtS->fetch(\PDO::FETCH_ASSOC);

            if (!$sorteio)
            {
                TTransaction::close();
                throw new BusinessException('Sorteio não encontrado ou não está aberto');
            }

            $extracao_id = (int) $sorteio['extracao_id'];

            $sql = "
                SELECT
                    m.modalidade_id,
                    m.apresentacao,
                    m.ordem,
                    m.limite_palpite                     AS limite_palpite_modalidade,
                    m.limite_aceite,
                    m.multiplicador_colocacao_01,
                    m.multiplicador_colocacao_02,
                    m.multiplicador_colocacao_03,
                    m.multiplicador_colocacao_04,
                    m.multiplicador_colocacao_05,
                    j.jogo_id,
                    j.descricao_grupo,
                    j.descricao                          AS jogo_descricao,
                    j.abreviacao,
                    j.tamanho_max,
                    j.qtd_colocacao_premio,
                    j.informar_valores_modalidade,
                    j.orientacao,
                    COALESCE(ac.multiplicador, m.multiplicador) AS multiplicador,
                    COALESCE(al.limite_palpite, m.limite_palpite) AS limite_palpite
                FROM cad_modalidade m
                JOIN int_jogo j ON j.jogo_id = m.jogo_id
                -- Uma cotação só, na ordem da trigger de palpites (TODAS vence a da extração)
                LEFT JOIN LATERAL (
                    SELECT c.multiplicador FROM cfg_area_cotacao c
                    WHERE c.modalidade_id = m.modalidade_id AND c.area_id = :area_id
                      AND (c.extracao_id = :extracao_id OR c.extracao_id IS NULL)
                    ORDER BY c.extracao_id NULLS FIRST
                    LIMIT 1
                ) ac ON true
                LEFT JOIN cfg_area_limite al
                    ON al.modalidade_id = m.modalidade_id
                    AND al.area_id = :area_id2
                WHERE m.ativo = 'S'
                  AND j.ativo = 'S'
                  -- Só os jogos que a extração apura (mesma regra do registrar).
                  AND j.filtro_banca = :filtro_banca
                  AND " . self::sqlModalidadeNaExtracao((string) $extracao_id, 'm.modalidade_id') . "
                ORDER BY j.descricao_grupo, m.ordem
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute([
                ':area_id'      => $area_id,
                ':extracao_id'  => $extracao_id,
                ':area_id2'     => $area_id,
                ':filtro_banca' => (int) $sorteio['filtro_banca'],
            ]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            // Busca palpites com cotação especial (cfg_palpite_cotado)
            $palpitesCotados = self::palpitesCotadosPorModalidade($conn, $rows);

            TTransaction::close();

            // Agrupa por descricao_grupo para facilitar a UI
            $grupos = [];
            foreach ($rows as $row)
            {
                $grupo = $row['descricao_grupo'];
                if (!isset($grupos[$grupo]))
                {
                    $grupos[$grupo] = ['grupo' => $grupo, 'modalidades' => []];
                }

                $modalidade_id = (int) $row['modalidade_id'];
                $grupos[$grupo]['modalidades'][] = [
                    'modalidade_id'               => $modalidade_id,
                    'apresentacao'                => $row['apresentacao'],
                    'ordem'                       => (int) $row['ordem'],
                    'multiplicador'               => (float) $row['multiplicador'],
                    'limite_palpite'              => Dinheiro::de($row['limite_palpite'])->paraFloat(),
                    'limite_aceite'               => Dinheiro::de($row['limite_aceite'])->paraFloat(),
                    'jogo_id'                     => (int) $row['jogo_id'],
                    'jogo_descricao'              => $row['jogo_descricao'],
                    'jogo_abreviacao'             => $row['abreviacao'],
                    'tamanho_max'                 => (int) $row['tamanho_max'],
                    'qtd_colocacao_premio'        => (int) $row['qtd_colocacao_premio'],
                    'informar_valores_modalidade' => $row['informar_valores_modalidade'],
                    'orientacao'                  => $row['orientacao'],
                    'mult_col_01'                 => (float) $row['multiplicador_colocacao_01'],
                    'mult_col_02'                 => (float) $row['multiplicador_colocacao_02'],
                    'mult_col_03'                 => (float) $row['multiplicador_colocacao_03'],
                    'mult_col_04'                 => (float) $row['multiplicador_colocacao_04'],
                    'mult_col_05'                 => (float) $row['multiplicador_colocacao_05'],
                    'palpites_cotados'            => $palpitesCotados[$modalidade_id] ?? [],
                ];
            }

            return array_values($grupos);
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    private static function getVendedor($usuario_id)
    {
        $repo = new TRepository('Vendedor');
        $criteria = new TCriteria;
        $criteria->add(new TFilter('usuario_id', '=', $usuario_id));
        $criteria->add(new TFilter('ativo', '=', 'S'));
        $lista = $repo->load($criteria);

        if (empty($lista))
        {
            throw new BusinessException('Vendedor não encontrado');
        }
        return $lista[0];
    }

    /**
     * cfg_extracao_modalidade como restrição opcional: extração sem linhas aceita todas as
     * modalidades; com linhas, só as listadas. Argumentos: expressões SQL (coluna ou inteiro já
     * convertido), nunca texto vindo do cliente. Usada aqui e no BilheteRestService.
     */
    public static function sqlModalidadeNaExtracao(string $extracao, string $modalidade): string
    {
        return "(NOT EXISTS (SELECT 1 FROM cfg_extracao_modalidade em WHERE em.extracao_id = {$extracao})
                 OR EXISTS (SELECT 1 FROM cfg_extracao_modalidade em
                            WHERE em.extracao_id = {$extracao} AND em.modalidade_id = {$modalidade}))";
    }

    /** Palpites cotados ativos que a trigger aplica na modalidade ({palpite, cotacao, componente}). */
    public static function palpitesCotados(\PDO $conn, int $modalidade_id, string $sigla): array
    {
        return self::palpitesCotadosPorModalidade($conn, [['modalidade_id' => $modalidade_id, 'abreviacao' => $sigla]])[$modalidade_id];
    }

    /**
     * Palpites cotados que a trigger aplica em cada modalidade, com `componente` = sigla da
     * modalidade cujo `cfg_palpite_cotado` vale (a própria, ou M/C/D para jogos compostos).
     * Devolve [modalidade_id => [{palpite, cotacao, componente}]].
     */
    private static function palpitesCotadosPorModalidade($conn, array $rows): array
    {
        if (empty($rows))
        {
            return [];
        }

        $base = self::getModalidadesBase($conn);
        $ids  = array_map('intval', array_merge(array_column($rows, 'modalidade_id'), array_values($base)));
        $cotados = self::getPalpitesCotados($conn, array_values(array_unique($ids)));

        $result = [];
        foreach ($rows as $row)
        {
            $id    = (int) $row['modalidade_id'];
            $sigla = trim((string) $row['abreviacao']);
            $origens = isset(self::COMPONENTES[$sigla])
                ? array_map(fn ($comp) => [$comp, $base[$comp] ?? null], self::COMPONENTES[$sigla])
                : [[$sigla, $id]];

            $lista = [];
            foreach ($origens as [$componente, $origemId])
            {
                foreach ($origemId ? ($cotados[$origemId] ?? []) : [] as $c)
                {
                    $lista[] = $c + ['componente' => $componente];
                }
            }
            $result[$id] = $lista;
        }
        return $result;
    }

    /**
     * Modalidades base que a trigger usa para os jogos compostos: Milhar (`jogo_id = 2`),
     * Centena e Dezena; a de menor id, como nas triggers
     * (migration 2026-11-29_modalidade_base_deterministica.sql).
     */
    private static function getModalidadesBase($conn): array
    {
        $stmt = $conn->query(
            "SELECT TRIM(j.abreviacao) AS sigla, MIN(m.modalidade_id) AS modalidade_id
             FROM int_jogo j
             JOIN cad_modalidade m ON m.jogo_id = j.jogo_id
             WHERE (TRIM(j.abreviacao) = 'M' AND j.jogo_id = 2) OR TRIM(j.abreviacao) IN ('C', 'D')
             GROUP BY TRIM(j.abreviacao)"
        );
        $base = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r)
        {
            $base[$r['sigla']] = (int) $r['modalidade_id'];
        }
        return $base;
    }

    private static function getPalpitesCotados($conn, array $modalidade_ids)
    {
        if (empty($modalidade_ids))
        {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($modalidade_ids), '?'));
        $stmt = $conn->prepare(
            "SELECT modalidade_id, palpite, cotacao FROM cfg_palpite_cotado
             WHERE ativo = 'S' AND modalidade_id IN ({$placeholders})"
        );
        $stmt->execute($modalidade_ids);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $map = [];
        foreach ($rows as $r)
        {
            $map[(int) $r['modalidade_id']][] = [
                'palpite' => trim((string) $r['palpite']),
                'cotacao' => (float) $r['cotacao'],
            ];
        }
        return $map;
    }
}
