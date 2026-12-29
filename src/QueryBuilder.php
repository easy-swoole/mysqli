<?php

namespace EasySwoole\Mysqli;

use EasySwoole\Mysqli\Exception\Exception;
use EasySwoole\Mysqli\QueryBuilder\{
    CompiledQuery,
    ComparisonOperator,
    ConditionConjunction,
    ExpressionFactory,
    IdentifierSyntax,
    JoinType,
    LockWaitPolicy,
    PendingQuery,
    QueryCompiler,
    SelectCompiler,
    SelectPlanner,
    SortDirection,
    SqlList,
    TableLockMode,
    TableReference,
    WriteCompiler
};

/**
 * 公开链式接口；查询规划和 SQL 编译委托给内部协作类。
 * @phpstan-import-type State from PendingQuery
 * @phpstan-import-type QuoteMode from CompiledQuery
 */
class QueryBuilder
{
    private mixed $prefix = '';
    private string $tableLockMethod = 'READ';
    private bool $isSubQuery = false;
    private ?string $subQueryAlias = '';

    /** @var State 写时复制状态；克隆对象不会共享可变状态对象。 */
    private array $pending = PendingQuery::DEFAULTS;
    private ?CompiledQuery $compiled = null;
    private ?CompiledQuery $totalCountQuery = null;
    /** @var QuoteMode NO_BACKSLASH_ESCAPES、ANSI_QUOTES 和可选的 Big5 扫描模式。 */
    private array $quoteMode = [false, false];

    const TS_OP_START = 1;
    const TS_OP_COMMIT = 2;
    const TS_OP_ROLLBACK = 3;
    const TS_OP_LOCK_TABLE = 4;
    const TS_OP_UNLOCK_TABLE = 5;
    const TS_OP_LOCK_IN_SHARE = 6;
    const TS_OP_LOCK_FOR_UPDATE = 7;

    /** 创建普通查询或带别名的子查询构造器。 */
    public function __construct(bool $isSubQuery = false, string|null $subQueryAlias = null)
    {
        if ($isSubQuery) {
            $this->isSubQuery = true;
            $this->subQueryAlias = $subQueryAlias;
        }
    }

    // 投影、索引与分页

    /** 设置查询的返回数量或偏移及数量。 */
    public function limit(int $one, int|null $two = null): QueryBuilder
    {
        if ($two !== null) {
            $this->pending['limit'] = [$one, $two];
        } else {
            $this->pending['limit'] = $one;
        }
        return $this;
    }

    /** 获取待构建查询的 LIMIT 条数。 */
    public function getLimitRowCount(): ?int
    {
        $limit = $this->pending['limit'];
        return is_array($limit) ? $limit[1] : $limit;
    }

    /** 对所选列的组合去重，仅影响下一次构建的查询。 */
    public function distinct(bool $isDistinct = true): QueryBuilder
    {
        return $this->toggleQueryOption('DISTINCT', $isDistinct);
    }

    /** 为下一次 SELECT 的主表指定强制使用的索引；重复调用覆盖之前的设置。 传入空数组可取消设置，索引名按标识符引用，不接受 SQL 片段。 */
    public function forceIndex(string|array $indexes): QueryBuilder
    {
        $this->pending['indexHints']['FORCE'] = TableReference::normalizeIndexes($indexes);
        return $this;
    }

    /** 建议下一次 SELECT 主表使用的索引；与 FORCE INDEX 互斥。 */
    public function useIndex(string|array $indexes): QueryBuilder
    {
        $this->pending['indexHints']['USE'] = TableReference::normalizeIndexes($indexes);
        return $this;
    }

    /** 排除下一次 SELECT 主表的索引。 */
    public function ignoreIndex(string|array $indexes): QueryBuilder
    {
        $this->pending['indexHints']['IGNORE'] = TableReference::normalizeIndexes($indexes);
        return $this;
    }

    /** 设置查询字段或写入时允许的字段。 */
    public function fields(mixed $fields): QueryBuilder
    {
        if (!is_array($fields)) {
            $fields = [$fields];
        }
        $this->pending['fields'] = $fields;
        return $this;
    }

    /** 获取显式配置的字段，未配置时返回 null。 */
    public function getField(): ?array
    {
        return $this->pending['fields'];
    }

    /** 添加带绑定参数的 SELECT 表达式；首次调用替换隐式默认字段 *。 */
    public function selectRaw(string $sql, array $parameters = []): QueryBuilder
    {
        $expression = new Expression($sql, $parameters);
        $this->pending['fields'][] = $expression;
        return $this;
    }

    // WHERE 条件

    /** 判断待构建查询是否已添加 WHERE 条件。 */
    public function hasWhere(): bool
    {
        return $this->pending['whereConditions'] !== [];
    }

    public function whereRaw(string $sql, array $parameters = [], ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->addRawCondition($this->pending['whereConditions'], $sql, $parameters, $cond);
    }

    public function whereColumn(string $first, string $second, ComparisonOperator|string $operator = '=', ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->addColumnCondition($this->pending['whereConditions'], $first, $second, $operator, $cond);
    }

    public function orWhereColumn(string $first, string $second, ComparisonOperator|string $operator = '='): QueryBuilder
    {
        return $this->whereColumn($first, $second, $operator, 'OR');
    }

    /** WHERE 条件。 */
    public function where(mixed $whereProp, mixed $whereValue = ConditionValue::Raw, ComparisonOperator|string $operator = '=', ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->addValueCondition($this->pending['whereConditions'], $whereProp, $whereValue, $operator, $cond);
    }

    /** 通过 OR 连接的 WHERE 条件。 */
    public function orWhere(mixed $whereProp, mixed $whereValue = ConditionValue::Raw, ComparisonOperator|string $operator = '='): QueryBuilder
    {
        return $this->where($whereProp, $whereValue, $operator, 'OR');
    }

    /** 集合条件；空数组生成恒假条件。 */
    public function whereIn(string $column, array|QueryBuilder $values, ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        if ($values === []) {
            return $this->where('0 = 1', ConditionValue::Raw, '=', $cond);
        }
        return $this->where($column, $values, 'IN', $cond);
    }

    /** 排除集合；空数组生成恒真条件。 */
    public function whereNotIn(string $column, array|QueryBuilder $values, ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        if ($values === []) {
            return $this->where('1 = 1', ConditionValue::Raw, '=', $cond);
        }
        return $this->where($column, $values, 'NOT IN', $cond);
    }

    public function whereNull(string $column, ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->where($column, null, 'IS', $cond);
    }

    public function whereNotNull(string $column, ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->where($column, null, 'IS NOT', $cond);
    }

    public function whereBetween(string $column, array $bounds, ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        if (count($bounds) !== 2) {
            throw new \InvalidArgumentException('BETWEEN requires exactly two bounds');
        }
        return $this->where($column, $bounds, 'BETWEEN', $cond);
    }

    /** pattern 由调用方提供，% 和 _ 保持 SQL 通配符含义。 */
    public function whereLike(string $column, string $pattern, ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->where($this->identifiers()->column($column) . ' LIKE ?', [$pattern], '=', $cond);
    }

    public function whereExists(QueryBuilder $subquery, ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->addExistsCondition($subquery, 'EXISTS', $cond);
    }

    public function whereNotExists(QueryBuilder $subquery, ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->addExistsCondition($subquery, 'NOT EXISTS', $cond);
    }

    /** 将全部已有 WHERE 条件作为一组，便于继续追加必须同时满足的约束。 */
    public function groupExistingWhere(): QueryBuilder
    {
        if ($this->pending['whereConditions'] !== []) {
            $this->pending['whereConditions'] = [['group' => $this->pending['whereConditions'], 'concat' => '']];
        }
        return $this;
    }

    /** 闭包仅收集 WHERE 条件，支持嵌套；空条件组会被拒绝。 */
    public function whereGroup(callable $callback): QueryBuilder
    {
        return $this->addWhereGroup($callback, 'AND');
    }

    public function orWhereGroup(callable $callback): QueryBuilder
    {
        return $this->addWhereGroup($callback, 'OR');
    }

    // 排序、分组与 HAVING 条件

    public function orderByRaw(string $sql, array $parameters = []): QueryBuilder
    {
        $expression = new Expression($sql, $parameters);
        $this->pending['ordering'][] = ['field' => $expression, 'direction' => '', 'params' => []];
        return $this;
    }

    public function orderByAsc(string $column): QueryBuilder
    {
        return $this->orderBy($column, SortDirection::Asc);
    }

    public function orderByDesc(string $column): QueryBuilder
    {
        return $this->orderBy($column, SortDirection::Desc);
    }

    /** ORDER BY 排序条件。 */
    public function orderBy(mixed $orderByField, SortDirection|string $orderbyDirection = "DESC", mixed $customFieldsOrRegExp = null): QueryBuilder
    {
        [$key, $order] = SelectCompiler::order($orderByField, $orderbyDirection, $customFieldsOrRegExp);
        $this->pending['ordering'][$key] = $order;
        return $this;
    }

    /** 清除待构建查询的全部排序，保留其他条件。 */
    public function reorder(): QueryBuilder
    {
        $this->pending['ordering'] = [];
        return $this;
    }

    /** GROUP BY 分组条件。 */
    public function groupBy(mixed $groupByField): QueryBuilder
    {
        $this->pending['groups'][] = $groupByField;
        return $this;
    }

    /** HAVING 聚合筛选条件。 */
    public function having(mixed $havingProp, mixed $havingValue = ConditionValue::Raw, ComparisonOperator|string $operator = '=', ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->addValueCondition($this->pending['havingConditions'], $havingProp, $havingValue, $operator, $cond);
    }

    /** 通过 OR 连接的 HAVING 条件。 */
    public function orHaving(mixed $havingProp, mixed $havingValue = ConditionValue::Raw, ComparisonOperator|string $operator = '='): QueryBuilder
    {
        return $this->having($havingProp, $havingValue, $operator, 'OR');
    }

    public function havingRaw(string $sql, array $parameters = [], ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->addRawCondition($this->pending['havingConditions'], $sql, $parameters, $cond);
    }

    public function havingColumn(string $first, string $second, ComparisonOperator|string $operator = '=', ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->addColumnCondition($this->pending['havingConditions'], $first, $second, $operator, $cond);
    }

    public function orHavingColumn(string $first, string $second, ComparisonOperator|string $operator = '='): QueryBuilder
    {
        return $this->havingColumn($first, $second, $operator, 'OR');
    }

    public function havingGroup(callable $callback): QueryBuilder
    {
        return $this->addConditionGroup($this->pending['havingConditions'], $callback, 'AND', 'havingConditions', 'HAVING');
    }

    public function orHavingGroup(callable $callback): QueryBuilder
    {
        return $this->addConditionGroup($this->pending['havingConditions'], $callback, 'OR', 'havingConditions', 'HAVING');
    }

    // JOIN 与 UNION

    /** JOIN 关联查询。 */
    public function join(mixed $joinTable, mixed $joinCondition, JoinType|string $joinType = ''): QueryBuilder
    {
        $joinType = $joinType instanceof JoinType ? $joinType->value : strtoupper(trim($joinType));
        if (JoinType::tryFrom($joinType) === null) {
            throw new Exception('Wrong JOIN type: ' . $joinType);
        }
        $parameters = [];
        if ($joinTable instanceof QueryBuilder) {
            $source = SelectPlanner::subqueryReference($joinTable, true, $this->identifiers());
            $conditionKey = $source['alias'];
            $joinTable = '  ' . $source['sql'];
            $parameters = $source['params'];
        } elseif ($joinTable instanceof Expression) {
            $conditionKey = $joinTable->getSql();
            $parameters = $joinTable->getParameters();
            $joinTable = '  ' . $conditionKey . ' ';
        } else {
            $conditionKey = (string)$joinTable;
            $joinTable = TableReference::parse($joinTable, $this->prefix, $this->identifiers(), quoteBare: false)['sql'];
        }
        $this->pending['joins'][] = [
            'type' => $joinType,
            'source' => $joinTable,
            'condition' => $joinCondition,
            'key' => $conditionKey,
            'parameters' => $parameters,
            'on' => [],
        ];
        return $this;
    }

    /** 为关联表的 ON 子句追加 AND 条件。 */
    public function joinWhere(mixed $whereJoin, mixed $whereProp, mixed $whereValue = ConditionValue::Raw, ComparisonOperator|string $operator = '=', ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        $index = $this->joinIndex((string)$whereJoin);
        return $this->addValueCondition($this->pending['joins'][$index]['on'], $whereProp, $whereValue, $operator, $cond, on: true);
    }

    /** 为关联表的 ON 子句追加 OR 条件。 */
    public function joinOrWhere(mixed $whereJoin, mixed $whereProp, mixed $whereValue = ConditionValue::Raw, ComparisonOperator|string $operator = '=', ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        return $this->joinWhere($whereJoin, $whereProp, $whereValue, $operator, 'OR');
    }

    public function joinOn(string $table, string $first, string $second, ComparisonOperator|string $operator = '=', ConditionConjunction|string $cond = 'AND'): QueryBuilder
    {
        $index = $this->joinIndex($table);
        return $this->addColumnCondition($this->pending['joins'][$index]['on'], $first, $second, $operator, $cond, true);
    }

    public function joinOrOn(string $table, string $first, string $second, ComparisonOperator|string $operator = '='): QueryBuilder
    {
        return $this->joinOn($table, $first, $second, $operator, 'OR');
    }

    public function joinWhereGroup(string $table, callable $callback): QueryBuilder
    {
        return $this->addJoinGroup($table, $callback, 'AND');
    }

    public function joinOrWhereGroup(string $table, callable $callback): QueryBuilder
    {
        return $this->addJoinGroup($table, $callback, 'OR');
    }

    /** 构建UNION语句 */
    public function union(mixed $cond, mixed $isUnionAll = false): QueryBuilder
    {
        if (!is_bool($isUnionAll)) {
            throw new \TypeError('UNION ALL flag must be a boolean');
        }
        if ($cond instanceof QueryBuilder) {
            $query = $cond->getLastCompiledQuery();
            if ($query === null) {
                throw new \InvalidArgumentException('UNION requires a built query');
            }
            $this->pending['unionBranches'][] = [$query->sql, $query->parameters, $isUnionAll,
                $query->unionOperandNeedsParentheses];
        } else {
            if (!is_string($cond)) {
                throw new \TypeError('UNION requires a QueryBuilder or SQL string');
            }
            // 原始 SQL 可能已包含局部排序、分页或其他 UNION。
            $this->pending['unionBranches'][] = [$cond, [], $isUnionAll, true];
        }
        return $this;
    }

    // 锁与查询选项

    /** InnoDB 共享行锁。 */
    public function lockInShareMode(mixed $isLock = true): QueryBuilder
    {
        if (!is_bool($isLock)) {
            throw new \TypeError('Shared lock flag must be a boolean');
        }
        if ($isLock) {
            $this->setQueryOption(['LOCK IN SHARE MODE']);
        } else {
            $this->pending['lockInShareMode'] = false;
        }
        return $this;
    }

    /** InnoDB 排他行锁（SELECT FOR UPDATE）。 */
    public function selectForUpdate(mixed $isLock = true, LockWaitPolicy|string|null $option = null): QueryBuilder
    {
        if (!is_bool($isLock)) {
            throw new \TypeError('FOR UPDATE flag must be a boolean');
        }
        if ($isLock) {
            $waitOption = $option === null ? null : $this->lockWaitOption($option);
            $this->setQueryOption(['FOR UPDATE']);
            if ($waitOption !== null) {
                $this->pending['selectLockOption'] = $waitOption;
            }
        } else {
            $this->pending['forUpdate'] = false;
            $this->pending['selectLockOption'] = '';
        }
        return $this;
    }

    /** selectForUpdate() 的简写，保留旧接口。 */
    public function forUpdate(bool $isLock = true): QueryBuilder
    {
        return $this->selectForUpdate($isLock);
    }

    /** 开启 FOR UPDATE 并跳过已锁定的行。 */
    public function skipLocked(): QueryBuilder
    {
        return $this->selectForUpdate(true, LockWaitPolicy::SkipLocked);
    }

    /** 开启 FOR UPDATE，遇到锁立即报错。 */
    public function nowait(): QueryBuilder
    {
        return $this->selectForUpdate(true, LockWaitPolicy::Nowait);
    }

    /** 锁表模式(读/写) */
    public function setLockTableMode(TableLockMode|string $method): QueryBuilder
    {
        $mode = $method instanceof TableLockMode ? $method : TableLockMode::tryFrom(strtoupper($method));
        if ($mode === null) {
            throw new Exception('Bad lock type: Can be either READ or WRITE');
        }
        $this->tableLockMethod = $mode->value;
        return $this;
    }

    /** 获得表锁 */
    public function lockTable(mixed $table): QueryBuilder
    {
        $tables = is_array($table) ? $table : [$table];
        if ($tables === []) {
            throw new \InvalidArgumentException('LOCK TABLES requires at least one table');
        }
        $references = [];
        foreach ($tables as $name) {
            if (!IdentifierSyntax::isNonEmptyName($name)) {
                throw new \InvalidArgumentException('Lock table names must be non-empty strings without NUL bytes');
            }
            $references[] = TableReference::parse($name, $this->prefix, $this->identifiers())['sql'] . ' ' . $this->tableLockMethod;
        }
        return $this->completeBuild('LOCK TABLES ' . implode(', ', $references), [], self::TS_OP_LOCK_TABLE);
    }

    /** 释放表锁 */
    public function unlockTable(): QueryBuilder
    {
        return $this->completeBuild('UNLOCK TABLES', [], self::TS_OP_UNLOCK_TABLE);
    }

    /** 设置查询条件 */
    public function setQueryOption(mixed $options): QueryBuilder
    {
        if (!is_array($options)) {
            $options = [$options];
        }
        $normalized = [];
        foreach ($options as $option) {
            $option = strtoupper($option);
            if (!QueryCompiler::knowsOption($option)) {
                throw new Exception('Wrong query option: ' . $option);
            }
            $normalized[] = $option;
        }
        foreach ($normalized as $option) {
            if ($option == 'FOR UPDATE') {
                $this->pending['forUpdate'] = true;
            } elseif ($option == 'LOCK IN SHARE MODE') {
                $this->pending['lockInShareMode'] = true;
            } elseif (!in_array($option, $this->pending['queryOptions'], true)) {
                $this->pending['queryOptions'][] = $option;
            }
        }
        return $this;
    }

    /** 设置排他锁查询的等待选项。 */
    public function setSelectLockOption(LockWaitPolicy|string $option): QueryBuilder
    {
        $this->pending['selectLockOption'] = $this->lockWaitOption($option);
        return $this;
    }

    /** 设置表前缀 */
    public function setPrefix(mixed $prefix = ''): QueryBuilder
    {
        $this->prefix = $prefix;
        return $this;
    }

    /** 按当前表前缀解析可用于限定列名的表名或别名。 */
    public function resolveTableTarget(string $tableName): ?string
    {
        return TableReference::parse($tableName, $this->prefix, $this->identifiers())['target'];
    }

    /** 按当前字符集引用单个字面名称，名称中的点保持原义。 */
    public function quoteIdentifier(string $name): string
    {
        return $this->identifiers()->identifier($name);
    }

    /**
     * 解析限定列名，返回 SQL 引用和末段原名。
     * @return array{sql: string, field: string}
     */
    public function columnReference(string $name): array
    {
        $sql = $this->identifiers()->column($name, $field);
        return ['sql' => $sql, 'field' => $field];
    }

    /** 设置下一次 get() 是否同时编译独立的总数查询。 */
    public function withTotalCount(bool $enabled = true): QueryBuilder
    {
        $this->pending['withTotalCount'] = $enabled;
        return $this;
    }

    /** 读取待构建查询的总数开关。 */
    public function isWithTotalCount(): bool
    {
        return $this->pending['withTotalCount'];
    }

    // SELECT 与聚合

    /** 保存带参数的 FROM 子查询快照；使用 get(null) 或 getFromSub() 完成查询。 */
    public function fromSub(QueryBuilder $subquery, string $alias): QueryBuilder
    {
        $this->pending['fromSource'] = SelectPlanner::fromSub($subquery->getLastCompiledQuery(), $alias, $this->identifiers());
        return $this;
    }

    public function getFromSub(QueryBuilder $subquery, string $alias, mixed $numRows = null, mixed $columns = null): QueryBuilder
    {
        return $this->fromSub($subquery, $alias)->get(null, $numRows, $columns);
    }

    /** SELECT查询 */
    public function get(mixed $tableName, mixed $numRows = null, mixed $columns = null): QueryBuilder
    {
        [$count, $query] = $this->compileSelect(
            $tableName, $numRows, $columns, countAlias: $this->pending['withTotalCount'] ? 'aggregate' : null,
        );
        return $this->publishBuild($query, $count);
    }

    /** 统计筛选结果的行数或分组数，忽略整体排序、分页和锁。 */
    public function count(mixed $tableName, string $alias = 'aggregate'): QueryBuilder
    {
        [$query] = $this->compileSelect($tableName, countAlias: $alias, includeData: false);
        return $this->publishBuild($query);
    }

    /**
     * @internal 从同一份待构建状态生成计数和数据语句。
     * @return array{CompiledQuery, CompiledQuery}
     */
    final public function compilePage(?string $table, int $offset, int $perPage, string $alias): array
    {
        return $this->compileSelect($table, [$offset, $perPage], countAlias: $alias);
    }

    /** 按当前字符集生成可加入投影的聚合表达式。 */
    public function aggregateExpression(string $function, string|Expression $column, string $alias = 'aggregate'): Expression
    {
        return SelectPlanner::aggregateExpression($function, $column, $alias, false, $this->identifiers());
    }

    /** 构建聚合 SELECT；UNION 整体聚合应先使用 fromSub()。 */
    public function aggregate(mixed $tableName, string $function, string|Expression $column, string $alias = 'aggregate'): QueryBuilder
    {
        $expression = SelectPlanner::aggregateExpression(
            $function, $column, $alias, $this->pending['unionBranches'] !== [], $this->identifiers()
        );
        $fields = $this->getField() ?? [];
        $fields[] = $expression;
        return $this->get($tableName, null, $fields);
    }

    public function sum(mixed $tableName, string|Expression $column, string $alias = 'aggregate'): QueryBuilder
    { return $this->aggregate($tableName, 'SUM', $column, $alias); }

    public function avg(mixed $tableName, string|Expression $column, string $alias = 'aggregate'): QueryBuilder
    { return $this->aggregate($tableName, 'AVG', $column, $alias); }

    public function min(mixed $tableName, string|Expression $column, string $alias = 'aggregate'): QueryBuilder
    { return $this->aggregate($tableName, 'MIN', $column, $alias); }

    public function max(mixed $tableName, string|Expression $column, string $alias = 'aggregate'): QueryBuilder
    { return $this->aggregate($tableName, 'MAX', $column, $alias); }

    /** SELECT LIMIT1查询 */
    public function getOne(mixed $tableName, mixed $columns = null): QueryBuilder
    {
        return $this->get($tableName, 1, $columns);
    }

    /** 指定拆分 SQL 表达式列表时是否按 NO_BACKSLASH_ESCAPES 解释引号。 */
    public function noBackslashEscapes(bool $enabled = true): QueryBuilder
    {
        $this->quoteMode[0] = $enabled;
        return $this;
    }

    /** 会话开启 ANSI_QUOTES 时，将双引号按标识符规则处理。 */
    public function ansiQuotes(bool $enabled = true): QueryBuilder
    {
        $this->quoteMode[1] = $enabled;
        return $this;
    }

    private function identifiers(): IdentifierSyntax
    {
        return IdentifierSyntax::forMode($this->quoteMode);
    }

    /** 按 MySQL Big5 字符边界拆分字段和展开调试 SQL。 */
    public function big5(bool $enabled = true): QueryBuilder
    {
        if ($enabled) {
            $this->quoteMode['big5'] = true;
        } else {
            unset($this->quoteMode['big5']);
        }
        return $this;
    }

    /** SELECT 获取某一列的数据 */
    public function getColumn(mixed $tableName, mixed $columns = null, mixed $numRows = null): ?QueryBuilder
    {
        if ($columns === null) {
            $columns = $this->pending['fields'];
            if ($columns !== null && $columns !== []) {
                $first = reset($columns);
                $columns = $first instanceof Expression ? $first
                    : SqlList::firstColumn($first, $this->quoteMode);
            }
        } elseif (!is_string($columns) && !($columns instanceof Expression)) {
            throw new \TypeError('Column must be a string, Expression or null');
        }
        return $this->get($tableName, $numRows, $columns);
    }

    /** SELECT 获取某一列第一行的数据 */
    public function getScalar(mixed $tableName, mixed $columns = null): ?QueryBuilder
    {
        return $this->getColumn($tableName, $columns, 1);
    }

    // 写入语句

    /** 插入数据 */
    public function insert(mixed $tableName, mixed $insertData): QueryBuilder
    {
        return $this->compileWrite('INSERT', $tableName, $insertData);
    }

    /** 构造使用多个 VALUES 分组的批量插入语句。 */
    public function insertAll(mixed $tableName, mixed $insertData, mixed $option = []): QueryBuilder
    {
        $batch = WriteCompiler::batchOptions($option, $this->pending['fields']);
        return $this->compileWrite($batch['statement'], $tableName, $insertData, batch: true, fields: $batch['fields']);
    }

    /** 依据表的主键或唯一键约束执行批量插入或更新。 */
    public function upsert(mixed $tableName, array $rows, array $updateColumns): QueryBuilder
    {
        if ($updateColumns === []) { throw new \InvalidArgumentException('Upsert requires update columns'); }
        $this->onDuplicate($updateColumns);
        return $this->insertAll($tableName, $rows);
    }

    /** REPLACE插入 */
    public function replace(mixed $tableName, mixed $insertData): QueryBuilder
    {
        return $this->compileWrite('REPLACE', $tableName, $insertData);
    }

    /** 设置插入时的重复键更新（onDuplicate）。 */
    public function onDuplicate(mixed $updateColumns): QueryBuilder
    {
        if ($updateColumns !== null && !is_array($updateColumns)) {
            throw new \TypeError('Duplicate update columns must be an array or null');
        }
        $this->pending['updateColumns'] = $updateColumns === null
            ? null : array_map($this->snapshotSubqueryValue(...), $updateColumns);
        return $this;
    }

    /** 获取待构建语句的重复键更新配置。 */
    public function getDuplicateColumns(): ?array
    {
        return $this->pending['updateColumns'];
    }

    /** UPDATE 更新查询。 */
    public function update(mixed $tableName, mixed $tableData, mixed $numRows = null): ?QueryBuilder
    {
        return $this->compileWrite('UPDATE', $tableName, $tableData, $numRows);
    }

    /** DELETE 删除查询。 */
    public function delete(mixed $tableName, mixed $numRows = null): ?QueryBuilder
    {
        return $this->compileWrite('DELETE', $tableName, numRows: $numRows);
    }

    // 状态重置与表达式工厂

    /** 重置构造器 */
    public function reset(): QueryBuilder
    {
        $this->pending = PendingQuery::DEFAULTS;
        return $this;
    }

    public static function rawExpression(string $sql, array $parameters = []): Expression
    {
        return new Expression($sql, $parameters);
    }

    /** MySQL 函数及当前时间表达式的快捷方法。 */
    public static function now(mixed $diff = null, mixed $func = "NOW()"): array
    {
        return ExpressionFactory::now($diff, $func);
    }

    /** MySQL 递增表达式。 */
    public static function inc(mixed $num = 1): array
    {
        return ExpressionFactory::inc($num);
    }

    /** MySQL 递减表达式。 */
    public static function dec(mixed $num = 1): array
    {
        return ExpressionFactory::dec($num);
    }

    /** MySQL 逻辑取反表达式。 */
    public static function not(mixed $col = null): array
    {
        return ExpressionFactory::not($col);
    }

    /** MySQL 函数表达式。 */
    public static function func(mixed $expr, mixed $bindParams = null): array
    {
        return ExpressionFactory::func($expr, $bindParams);
    }

    /** 创建一个子查询 */
    public static function subQuery(string|null $subQueryAlias = null): QueryBuilder
    {
        return new self(true, $subQueryAlias);
    }

    // 构建结果

    /** 获取最近一次已发布的只读编译结果。 */
    public function getLastCompiledQuery(): ?CompiledQuery
    {
        return $this->compiled;
    }

    /** 返回独立的总数构造器，沿用编译时的字符集和引号模式。 */
    public function getTotalCountBuilder(): ?QueryBuilder
    {
        $count = $this->totalCountQuery;
        if ($count === null) {
            return null;
        }
        $builder = new self();
        $builder->quoteMode = $count->quoteMode;
        return $builder->publishBuild($count);
    }

    /** 获取构建的SQL */
    public function getLastPrepareQuery(): ?string
    {
        return $this->compiled?->sql;
    }

    /** 获取最近一次构建的事务操作标记。 */
    public function getLastTransactionOp(): ?int
    {
        return $this->compiled?->transactionOp;
    }

    /** 获取最后绑定的参数 */
    public function getLastBindParams(): array
    {
        return $this->compiled?->parameters ?? [];
    }

    /** 获取最后的查询参数 */
    public function getLastQueryOptions(): array
    {
        return $this->compiled?->options ?? [];
    }

    /** 获取当前查询选项。 */
    public function getQueryOptions(): array
    {
        return $this->pending['queryOptions'];
    }

    /** 按需生成最近一次构建的调试 SQL。 */
    public function getLastQuery(): mixed
    {
        return $this->compiled?->toDebugSql();
    }

    /** 获取子查询 */
    public function getSubQuery(): ?array
    {
        if (!$this->isSubQuery) {
            return null;
        }
        $val = [
            'query'  => $this->compiled?->sql,
            'params' => $this->compiled?->parameters ?? [],
            'alias'  => $this->subQueryAlias
        ];
        return $val;
    }

    /** 当前是否子查询 */
    public function isSubQuery(): bool
    {
        return $this->isSubQuery;
    }

    /** 构造开始事务的 SQL。 */
    public function startTransaction(): void
    {
        $this->completeBuild('start transaction', [], self::TS_OP_START);
    }

    /** 构造提交事务的 SQL。 */
    public function commit(): void
    {
        $this->completeBuild('commit', [], self::TS_OP_COMMIT);
    }

    /** 构造回滚事务的 SQL。 */
    public function rollback(): void
    {
        $this->completeBuild('rollback', [], self::TS_OP_ROLLBACK);
    }

    /** 保存原始 SQL 和绑定参数。 */
    public function raw(mixed $sql, mixed $param = []): QueryBuilder
    {
        if (!is_string($sql)) {
            throw new \TypeError('Raw SQL must be a string');
        }
        // 按值复制以解除数组元素的引用，避免外部赋值改变已发布的参数快照。
        $parameters = array_map(static fn($value) => $value, array_values($param));
        return $this->completeBuild($sql, $parameters, null);
    }

    // 条件构建与选项处理

    private function toggleQueryOption(string $option, bool $enabled): QueryBuilder
    {
        if ($enabled) {
            return $this->setQueryOption($option);
        }
        $this->pending['queryOptions'] = array_values(array_filter(
            $this->pending['queryOptions'],
            static fn(string $configured): bool => $configured !== $option
        ));
        return $this;
    }

    private function conditionConjunction(ConditionConjunction|string $cond, bool $strict = true): string
    {
        if ($cond instanceof ConditionConjunction) { return $cond->value; }
        // 旧 WHERE/HAVING/ON 字符串保留原有拼写及可扩展的 SQL 语法。
        if (!$strict) { return $cond; }
        $conjunction = ConditionConjunction::tryFrom(strtoupper(trim($cond)));
        if ($conjunction === null) {
            throw new \InvalidArgumentException('Condition conjunction must be AND or OR');
        }
        return $conjunction->value;
    }

    /** JOIN 的基础 ON 已在前面，追加的首项也需要连接符。 */
    private function conditionPrefix(array $conditions, string $conjunction, bool $on = false): string
    {
        return $on || $conditions !== [] ? $conjunction : '';
    }

    private function comparisonOperator(ComparisonOperator|string $operator, bool $strict = false): string
    {
        if ($operator instanceof ComparisonOperator) { return $operator->value; }
        // 普通条件也接受 LIKE、IN、BETWEEN 等已有 SQL 运算符。
        if (!$strict) { return $operator; }
        $comparison = ComparisonOperator::tryFrom(strtoupper(trim($operator)));
        if ($comparison === null) {
            throw new \InvalidArgumentException('Unsupported column comparison operator');
        }
        return $comparison->value;
    }

    private function addValueCondition(
        array &$conditions,
        mixed $field,
        mixed $value,
        ComparisonOperator|string $operator,
        ConditionConjunction|string $cond,
        bool $on = false,
    ): QueryBuilder {
        $conditions[] = [
            $this->conditionPrefix($conditions, $this->conditionConjunction($cond, false), $on),
            $field,
            $this->comparisonOperator($operator),
            $this->snapshotSubqueryValue($value),
        ];
        return $this;
    }

    private function addRawCondition(array &$conditions, string $sql, array $parameters, ConditionConjunction|string $cond): QueryBuilder
    {
        $concat = $this->conditionConjunction($cond);
        $expression = new Expression($sql, $parameters);
        $conditions[] = ['expression' => $expression, 'concat' => $this->conditionPrefix($conditions, $concat)];
        return $this;
    }

    private function addColumnCondition(array &$conditions, string $first, string $second, ComparisonOperator|string $operator, ConditionConjunction|string $cond, bool $on = false): QueryBuilder
    {
        $operator = $this->comparisonOperator($operator, true);
        $concat = $this->conditionConjunction($cond);
        $conditions[] = ['column' => [$first, $operator, $second], 'concat' => $this->conditionPrefix($conditions, $concat, $on)];
        return $this;
    }

    private function snapshotSubqueryValue(mixed $value): mixed
    {
        if ($value instanceof QueryBuilder) {
            $subquery = SelectPlanner::subqueryReference($value, derivedTable: false);
            return new Expression($subquery['sql'], $subquery['params']);
        }
        return $value;
    }

    private function addExistsCondition(QueryBuilder $subquery, string $operator, ConditionConjunction|string $cond): QueryBuilder
    {
        $cond = $this->conditionConjunction($cond, false);
        $this->pending['whereConditions'][] = [
            'exists' => $this->snapshotSubqueryValue($subquery),
            'operator' => $operator,
            'concat' => $this->conditionPrefix($this->pending['whereConditions'], $cond),
        ];
        return $this;
    }

    private function joinIndex(string $table): int
    {
        $index = null;
        foreach ($this->pending['joins'] as $position => $join) {
            if ($join['key'] !== $table) {
                continue;
            }
            if ($index !== null) {
                throw new \InvalidArgumentException('Ambiguous JOIN condition target: ' . $table);
            }
            $index = $position;
        }
        return $index ?? throw new \InvalidArgumentException('JOIN condition target was not joined: ' . $table);
    }

    private function addWhereGroup(callable $callback, string $concat): QueryBuilder
    {
        return $this->addConditionGroup($this->pending['whereConditions'], $callback, $concat, 'whereConditions', 'WHERE');
    }

    private function addJoinGroup(string $table, callable $callback, string $concat): QueryBuilder
    {
        $index = $this->joinIndex($table);
        return $this->addConditionGroup($this->pending['joins'][$index]['on'], $callback, $concat, 'whereConditions', 'ON', true);
    }

    private function addConditionGroup(array &$conditions, callable $callback, string $concat, string $source, string $label, bool $on = false): QueryBuilder
    {
        $group = new self();
        $group->setPrefix($this->prefix);
        $group->quoteMode = $this->quoteMode;
        $callback($group);
        if ($group->pending[$source] === []) {
            throw new \InvalidArgumentException($label . ' groups must contain at least one condition');
        }
        $conditions[] = ['group' => $group->pending[$source], 'concat' => $this->conditionPrefix($conditions, $concat, $on)];
        return $this;
    }

    private function lockWaitOption(LockWaitPolicy|string $option): string
    {
        // 自定义 SQL 尾部由调用方指定，固定等待策略统一按枚举值比较。
        $next = $option instanceof LockWaitPolicy ? $option->value
            : (LockWaitPolicy::tryFrom(strtoupper(trim($option)))?->value ?? $option);
        $current = $this->pending['selectLockOption'];
        if ($current !== '' && $next !== '' && $current !== $next) {
            throw new \InvalidArgumentException('Clear the current FOR UPDATE option before setting a different one');
        }
        return $next;
    }

    // 语句编译与结果发布

    /** @return array{?CompiledQuery, ?CompiledQuery} */
    private function compileSelect(
        mixed $tableName,
        mixed $numRows = null,
        mixed $columns = null,
        ?string $countAlias = null,
        bool $includeData = true,
    ): array {
        return QueryCompiler::selectFromState(
            $this->pending, $tableName, $this->prefix, $columns, $numRows, $countAlias, $includeData, $this->quoteMode,
        );
    }

    /** @param 'INSERT'|'REPLACE'|'UPDATE'|'DELETE' $statement */
    private function compileWrite(
        string $statement,
        mixed $tableName,
        mixed $tableData = null,
        mixed $numRows = null,
        bool $batch = false,
        ?array $fields = null,
    ): QueryBuilder {
        if ($this->isSubQuery) {
            $operation = $statement === 'INSERT' || $statement === 'REPLACE' ? 'INSERT or REPLACE' : $statement;
            throw new \LogicException('A subquery builder cannot build ' . $operation);
        }
        return $this->publishBuild(QueryCompiler::writeFromState(
            $this->pending, $statement, $tableName, $this->prefix, $numRows, $tableData, $fields, $batch, $this->quoteMode,
        ));
    }

    private function completeBuild(string $sql, array $parameters, ?int $operation): QueryBuilder
    {
        $query = new CompiledQuery($sql, $parameters, $this->pending['queryOptions'], $operation,
            quoteMode: $this->quoteMode);
        return $this->publishBuild($query);
    }

    private function publishBuild(CompiledQuery $query, ?CompiledQuery $count = null): QueryBuilder
    {
        $this->compiled = $query;
        $this->totalCountQuery = $count;
        $this->pending = PendingQuery::DEFAULTS;
        return $this;
    }

}
