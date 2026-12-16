<?php

namespace EasySwoole\Mysqli\QueryBuilder;

use EasySwoole\Mysqli\QueryBuilder;

/**
 * @internal 按语句类型及参数绑定顺序协调各子句编译器。
 * @phpstan-import-type State from PendingQuery
 * @phpstan-import-type QuoteMode from CompiledQuery
 */
final class QueryCompiler
{
    // 按 MySQL 语法顺序列出各语句可用的修饰符。
    private const MODIFIERS = [
        'ALL' => ['SELECT'],
        'DISTINCT' => ['SELECT'],
        'DISTINCTROW' => ['SELECT'],
        'LOW_PRIORITY' => ['INSERT', 'REPLACE', 'UPDATE', 'DELETE'],
        'HIGH_PRIORITY' => ['SELECT', 'INSERT'],
        'STRAIGHT_JOIN' => ['SELECT'],
        'SQL_SMALL_RESULT' => ['SELECT'],
        'SQL_BIG_RESULT' => ['SELECT'],
        'SQL_BUFFER_RESULT' => ['SELECT'],
        'SQL_NO_CACHE' => ['SELECT'],
        'SQL_CALC_FOUND_ROWS' => ['SELECT'],
        'QUICK' => ['DELETE'],
        'IGNORE' => ['INSERT', 'UPDATE', 'DELETE'],
    ];

    public static function knowsOption(string $option): bool
    {
        return isset(self::MODIFIERS[$option]) || $option === 'FOR UPDATE' || $option === 'LOCK IN SHARE MODE';
    }

    public static function modifierSql(string $statement, array $options): string
    {
        if ($options === []) {
            return '';
        }
        foreach ($options as $option) {
            if (!in_array($statement, self::MODIFIERS[$option] ?? [], true)) {
                throw new \InvalidArgumentException($option . ' is not supported for ' . $statement);
            }
        }
        $selected = array_fill_keys($options, true);
        if (count(array_intersect_key($selected, ['ALL' => true, 'DISTINCT' => true, 'DISTINCTROW' => true])) > 1
            || (isset($selected['LOW_PRIORITY'], $selected['HIGH_PRIORITY']))) {
            throw new \InvalidArgumentException('Conflicting modifiers for ' . $statement);
        }
        return implode(' ', array_keys(array_intersect_key(self::MODIFIERS, $selected)));
    }

    /**
     * @param 'INSERT'|'REPLACE'|'UPDATE'|'DELETE' $statement
     * @param array{sql: string, name: string, target: ?string, baseName: ?string} $table
     */
    private static function writeHead(string $statement, array $table, array $options, bool $hasJoins, IdentifierSyntax $identifiers): SqlBuffer
    {
        $target = '';
        if ($statement === 'DELETE' && $hasJoins) {
            if ($table['target'] === null) {
                throw new \InvalidArgumentException('DELETE with JOIN requires an identifiable target table');
            }
            $target = $table['target'] . ' ';
        }
        $modifiers = self::modifierSql($statement, $options);
        $sql = match ($statement) {
            'INSERT', 'REPLACE' => $statement . ' ' . $modifiers . ' INTO ' . $table['sql'],
            'UPDATE' => rtrim('UPDATE ' . $modifiers) . ' ' . $table['sql'],
            'DELETE' => rtrim('DELETE ' . $modifiers) . ' ' . $target . 'FROM ' . $table['sql'],
        };
        $buffer = new SqlBuffer($sql, tableName: $table['name']);
        $buffer->identifiers = $identifiers;
        $buffer->baseTableName = $table['baseName'];
        return $buffer;
    }

    /**
     * @param State $state
     * @return array{?CompiledQuery, ?CompiledQuery} 计数语句、数据语句
     */
    public static function selectFromState(
        array $state, mixed $tableName, mixed $prefix, mixed $columns, mixed $numRows,
        ?string $countAlias, bool $includeData, array $quoteMode,
    ): array {
        $identifiers = IdentifierSyntax::forMode($quoteMode);
        $quotedCountAlias = $countAlias === null ? null : $identifiers->identifier($countAlias);
        [$buffer, $projection] = SelectPlanner::selectBody(
            $tableName, $columns ?? $state['fields'], $prefix,
            $state['fromSource'], $state['indexHints'], $identifiers,
        );
        $parts = PendingQuery::parts($state);
        $options = $state['queryOptions'];
        $conditions = new ConditionCompiler($buffer);
        $select = new SelectCompiler($buffer, $conditions);
        self::appendSelectBody($parts, $select, $conditions);
        // 计数在追加外层排序、分页和行锁之前生成。
        $count = $quotedCountAlias === null ? null
            : self::compileCount($buffer, $parts, $projection, $options, $quoteMode, $quotedCountAlias);
        if (!$includeData) {
            return [$count, null];
        }

        $operation = self::appendSelectTail($buffer, $parts, $select, $numRows ?? $state['limit']);
        $buffer->sql = self::selectHead($projection ?? '*', $options) . $buffer->sql;
        return [$count, CompiledQuery::fromBuffer($buffer, $options, $operation, $quoteMode)];
    }

    private static function appendSelectBody(
        QueryParts $parts,
        SelectCompiler $select,
        ConditionCompiler $conditions,
    ): void {
        if ($parts->updateColumns !== null && $parts->updateColumns !== []) {
            throw new \InvalidArgumentException('ON DUPLICATE KEY UPDATE requires INSERT');
        }
        $select->appendJoins($parts->joins);
        $conditions->append('WHERE', $parts->where);
        $select->appendGroups($parts->groups);
        $conditions->append('HAVING', $parts->having);
        $select->appendUnions($parts->unions);
    }

    private static function appendSelectTail(
        SqlBuffer $buffer,
        QueryParts $parts,
        SelectCompiler $select,
        mixed $numRows,
    ): ?int {
        if ($parts->forUpdate && $parts->lockInShareMode) {
            throw new \InvalidArgumentException('FOR UPDATE and LOCK IN SHARE MODE cannot be combined');
        }
        if ($parts->unions !== [] && ($parts->forUpdate || $parts->lockInShareMode)) {
            throw new \InvalidArgumentException('UNION row locks must be set on individual query branches');
        }
        $select->appendOrder($parts->ordering);
        $select->appendLimit($numRows);
        $operation = null;
        if ($parts->forUpdate) {
            $buffer->sql .= ' FOR UPDATE';
            if ($parts->selectLockOption !== '') {
                $buffer->sql .= ' ' . $parts->selectLockOption;
            }
            $operation = QueryBuilder::TS_OP_LOCK_FOR_UPDATE;
        } elseif ($parts->lockInShareMode) {
            $buffer->sql .= ' LOCK IN SHARE MODE';
            $operation = QueryBuilder::TS_OP_LOCK_IN_SHARE;
        }
        $buffer->unionOperandNeedsParentheses = $parts->unions !== [] || $parts->ordering !== []
            || $numRows !== null || $operation !== null;
        return $operation;
    }

    /** @param QuoteMode $quoteMode */
    private static function compileCount(
        SqlBuffer $buffer,
        QueryParts $parts,
        ?string $projection,
        array $options,
        array $quoteMode,
        string $quotedAlias,
    ): CompiledQuery {
        // 顶层 SELECT 的专用选项不能带进计数派生表。
        $options = array_values(array_diff($options, ['SQL_CALC_FOUND_ROWS', 'SQL_BUFFER_RESULT', 'HIGH_PRIORITY']));
        if ($projection === null) {
            $usesProjection = $parts->groups !== [] || $parts->having !== [] || $parts->unions !== []
                || array_intersect(['DISTINCT', 'DISTINCTROW'], $options) !== [];
            $projection = $usesProjection ? '*' : '1';
        }
        $source = self::selectHead($projection, $options) . $buffer->sql;
        $sql = 'SELECT COUNT(*) AS ' . $quotedAlias . ' FROM ' . SqlList::parenthesized($source)
            . ' AS `__mysqli_count` LIMIT 1';
        return new CompiledQuery($sql, $buffer->parameters, [], null, quoteMode: $quoteMode);
    }

    private static function selectHead(string $projection, array $options): string
    {
        return 'SELECT ' . self::modifierSql('SELECT', $options) . ' ' . $projection;
    }

    /** @param State $state */
    public static function writeFromState(
        array $state, string $statement, mixed $tableName, mixed $prefix, mixed $numRows,
        mixed $tableData, ?array $fields, bool $batch, array $quoteMode,
    ): CompiledQuery {
        $identifiers = IdentifierSyntax::forMode($quoteMode);
        $table = TableReference::parse($tableName, $prefix, $identifiers);
        $allowedFields = $batch || $statement === 'DELETE' ? $fields : WriteCompiler::fieldKeys($state['fields']);
        $parts = PendingQuery::parts($state);
        $options = $state['queryOptions'];
        $buffer = self::writeHead($statement, $table, $options, $parts->joins !== [], $identifiers);
        self::compileWrite($buffer, $parts, $statement, $numRows ?? $state['limit'], $tableData, $allowedFields, $batch);
        return CompiledQuery::fromBuffer($buffer, $options, null, $quoteMode);
    }

    /**
     * @param 'INSERT'|'REPLACE'|'UPDATE'|'DELETE' $statement
     * @param array<string, true>|null $fields
     */
    private static function compileWrite(
        SqlBuffer $buffer,
        QueryParts $parts,
        string $statement,
        mixed $numRows,
        mixed $tableData,
        ?array $fields,
        bool $batch
    ): void {
        if ($parts->groups !== [] || $parts->having !== [] || $parts->unions !== []
            || $parts->forUpdate || $parts->lockInShareMode) {
            throw new \InvalidArgumentException('GROUP BY, HAVING, UNION and row locks require SELECT');
        }
        if ($statement !== 'INSERT' && $parts->updateColumns !== null && $parts->updateColumns !== []) {
            throw new \InvalidArgumentException('ON DUPLICATE KEY UPDATE requires INSERT');
        }

        if ($statement === 'INSERT' || $statement === 'REPLACE') {
            if ($parts->joins !== [] || $parts->where !== []
                || $parts->ordering !== [] || $numRows !== null) {
                throw new \InvalidArgumentException('INSERT and REPLACE do not support JOIN, WHERE, ORDER BY or LIMIT');
            }
            (new WriteCompiler($buffer))->appendInsert($tableData, $fields, $batch, $parts->updateColumns);
            return;
        }

        if ($parts->joins !== [] && ($parts->ordering !== [] || $numRows !== null)) {
            throw new \InvalidArgumentException('UPDATE and DELETE with JOIN do not support ORDER BY or LIMIT');
        }
        if (is_array($numRows)) {
            throw new \InvalidArgumentException('UPDATE and DELETE LIMIT accept a row count only');
        }

        $conditions = new ConditionCompiler($buffer);
        $clauses = new SelectCompiler($buffer, $conditions);
        $clauses->appendJoins($parts->joins);
        if ($statement === 'UPDATE') {
            (new WriteCompiler($buffer))->appendUpdate($tableData, $fields);
        }
        $conditions->append('WHERE', $parts->where);
        $clauses->appendOrder($parts->ordering);
        $clauses->appendLimit($numRows);
    }
}
