<?php

use Adianti\Control\TAction;
use Adianti\Widget\Datagrid\TPageNavigation;

/**
 * Helper compartilhado para paginação de consultas SQL em listagens e relatórios.
 */
class RelatorioPaginacaoHelper
{
    public const DEFAULT_LIMIT = 10;

    public const FIRST_PAGE_PARAMS = [
        'offset'     => 0,
        'first_page' => 1,
        'page'       => 1,
    ];

    /**
     * Instancia e inicializa um TPageNavigation padrão com contadores habilitados.
     */
    public static function createPageNavigation(object $controller, string $method, $width, int $limit = self::DEFAULT_LIMIT): TPageNavigation
    {
        $nav = new TPageNavigation;
        $nav->enableCounters();
        $nav->setAction(new TAction([$controller, $method]));
        $nav->setWidth($width);
        self::applyPageNavigation($nav, 0, [], $limit);

        return $nav;
    }

    /**
     * Normaliza parâmetros de paginação e calcula limit/offset.
     *
     * @return array{param: array, limit: int, offset: int}
     */
    public static function resolveParams($param, int $limit = self::DEFAULT_LIMIT): array
    {
        $param  = is_array($param) ? $param : [];
        $offset = isset($param['offset'])
            ? max(0, (int) $param['offset'])
            : max(0, ((int) ($param['page'] ?? 1) - 1) * $limit);

        if (!isset($param['page']) && $offset > 0) {
            $param['page'] = (int) floor($offset / $limit) + 1;
        }

        return [
            'param'  => $param,
            'limit'  => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * Atualiza o TPageNavigation com total, propriedades atuais e limite.
     */
    public static function applyPageNavigation(TPageNavigation $nav, int $count, array $param = [], int $limit = self::DEFAULT_LIMIT): void
    {
        $nav->setCount($count);
        $nav->setProperties($param);
        $nav->setLimit($limit);
    }

    /**
     * Executa consulta paginada (COUNT + LIMIT/OFFSET) garantindo tipos PDO corretos.
     *
     * @return array{rows: array<int, object>, total: int}
     */
    public static function fetchPaginated(\PDO $conn, string $sql, array $params, int $limit, int $offset, ?string $countSql = null): array
    {
        $countQuery = $countSql ?? "SELECT COUNT(*) FROM ({$sql}) AS _pag_total";
        $stmtCount  = $conn->prepare($countQuery);
        self::bindParams($stmtCount, $params);
        $stmtCount->execute();
        $total = (int) $stmtCount->fetchColumn();

        $stmtRows = $conn->prepare("{$sql} LIMIT :_pag_limit OFFSET :_pag_offset");
        self::bindParams($stmtRows, $params);
        $stmtRows->bindValue(':_pag_limit', $limit, \PDO::PARAM_INT);
        $stmtRows->bindValue(':_pag_offset', $offset, \PDO::PARAM_INT);
        $stmtRows->execute();
        $rows = $stmtRows->fetchAll(\PDO::FETCH_OBJ);

        return [
            'rows'  => $rows,
            'total' => $total,
        ];
    }

    /**
     * Totais do rodapé sobre a consulta inteira (sem LIMIT). Devolve string numérica do banco
     * por coluna; a soma é do SQL (ADR-001).
     *
     * @param array<string, string> $colunas alias => expressão SQL sobre as colunas da consulta
     * @return array<string, string>
     */
    public static function fetchTotais(\PDO $conn, string $sql, array $params, array $colunas): array
    {
        $select = [];
        foreach ($colunas as $alias => $expr) {
            $select[] = "COALESCE(SUM({$expr}), 0) AS {$alias}";
        }
        $stmt = $conn->prepare('SELECT ' . implode(', ', $select) . " FROM ({$sql}) AS _totais");
        self::bindParams($stmt, $params);
        $stmt->execute();

        return array_map('strval', (array) $stmt->fetch(\PDO::FETCH_ASSOC));
    }

    /**
     * Vincula parâmetros nomeados preservando inteiros e booleanos no PDO.
     */
    public static function bindParams(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $key => $value) {
            $type = is_int($value) ? \PDO::PARAM_INT : (is_bool($value) ? \PDO::PARAM_BOOL : \PDO::PARAM_STR);
            $stmt->bindValue($key, $value, $type);
        }
    }
}
