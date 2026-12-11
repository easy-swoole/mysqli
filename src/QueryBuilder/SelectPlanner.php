<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\QueryBuilder;

use EasySwoole\Mysqli\Expression;
use EasySwoole\Mysqli\QueryBuilder;

/**
 * @internal 按构建器的标识符规则规划 SELECT。
 */
final class SelectPlanner
{
    /** @return array{sql: string, params: array, alias: string} */
    public static function fromSub(?CompiledQuery $query, string $alias): array
    {
        return self::derivedSource($query, $alias, IdentifierSyntax::Standard);
    }

    public static function derivedSource(?CompiledQuery $query, string $alias, IdentifierSyntax $identifiers): array
    {
        if ($query === null || preg_match('/\A\s*(?:SELECT\b|WITH\b|\()/i', $query->sql) !== 1) {
            throw new \InvalidArgumentException('FROM requires a built SELECT query');
        }
        $quotedAlias = $identifiers->identifier($alias);
        return ['sql' => SqlList::parenthesized($query->sql) . ' AS ' . $quotedAlias,
            'params' => $query->parameters, 'alias' => $alias];
    }

    /**
     * JOIN 使用带别名的派生表，条件和写入值使用无别名的子查询。
     * @return array{sql: string, params: array, alias: ?string}
     */
    public static function subqueryReference(QueryBuilder $builder, bool $derivedTable): array
    {
        return self::subquery($builder, $derivedTable, IdentifierSyntax::Standard);
    }

    public static function subquery(QueryBuilder $builder, bool $derivedTable, IdentifierSyntax $identifiers): array
    {
        $query = $builder->getSubQuery();
        $sql = $query['query'] ?? null;
        if ($sql === null || trim($sql) === '') {
            throw new \InvalidArgumentException('Use a built QueryBuilder::subQuery()');
        }
        $alias = $query['alias'];
        $sql = SqlList::parenthesized($sql);
        if ($derivedTable) {
            if ($alias === null || $alias === '') {
                throw new \InvalidArgumentException('JOIN subqueries require an alias');
            }
            $sql .= ' ' . $identifiers->identifier($alias);
        } elseif ($alias !== null && $alias !== '') {
            throw new \InvalidArgumentException('Condition and value subqueries must not have an alias');
        }
        return ['sql' => $sql, 'params' => $query['params'], 'alias' => $alias];
    }

    /**
     * @param null|array{sql: string, params: array, alias: string} $fromSource
     * @return array{SqlBuffer, ?string} FROM 子句及按 SQL 顺序绑定的参数，另带显式投影。
     */
    public static function selectBody(
        mixed $tableName,
        mixed $columns,
        mixed $prefix,
        ?array $fromSource,
        array $indexHints,
    ): array {
        return self::source($tableName, $columns, $prefix, $fromSource, $indexHints, IdentifierSyntax::Standard);
    }

    public static function source(
        mixed $tableName, mixed $columns, mixed $prefix, ?array $fromSource, array $indexHints,
        IdentifierSyntax $identifiers,
    ): array {
        $select = new SqlBuffer('');
        $select->identifiers = $identifiers;
        $projection = $columns === null ? null : SelectCompiler::columns($columns, $select);
        if ($fromSource !== null) {
            if ($tableName !== null) {
                throw new \InvalidArgumentException('Use get(null) after fromSub(), or getFromSub()');
            }
            foreach ($indexHints as $indexes) {
                if ($indexes !== []) { throw new \InvalidArgumentException('Index hints belong inside the FROM subquery'); }
            }
            $tableSql = $fromSource['sql'];
            $table = $fromSource['alias'];
            $select->bindAll($fromSource['params']);
        } else {
            if (!is_string($tableName) || trim($tableName) === '') {
                throw new \InvalidArgumentException('SELECT requires a table or a FROM subquery');
            }
            ['sql' => $tableSql, 'name' => $table] = TableReference::parse($tableName, $prefix, $identifiers);
        }
        $select->sql = ' FROM ' . $tableSql . TableReference::renderIndexHints($indexHints, $identifiers);
        $select->tableName = $table;
        return [$select, $projection];
    }

    public static function aggregateExpression(string $function, string|Expression $column, string $alias, bool $hasUnion): Expression
    {
        return self::aggregate($function, $column, $alias, $hasUnion, IdentifierSyntax::Standard);
    }

    public static function aggregate(
        string $function, string|Expression $column, string $alias, bool $hasUnion, IdentifierSyntax $identifiers,
    ): Expression {
        $function = strtoupper(trim($function));
        if (!in_array($function, ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) {
            throw new \InvalidArgumentException('Unsupported aggregate function');
        }
        if ($hasUnion) {
            throw new \InvalidArgumentException('Use fromSub() to aggregate an entire UNION');
        }
        $sql = $column instanceof Expression ? $column->getSql()
            : ($column === '*' && $function === 'COUNT' ? '*' : $identifiers->column($column));
        $parameters = $column instanceof Expression ? $column->getParameters() : [];
        return new Expression($function . '(' . $sql . ') AS ' . $identifiers->identifier($alias), $parameters);
    }

}
