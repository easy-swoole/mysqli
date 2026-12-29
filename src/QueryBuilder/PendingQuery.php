<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\QueryBuilder;

/**
 * @internal 构造器写时复制的待构建状态默认值。
 * 使用数组的写时复制保持克隆隔离。
 * @phpstan-type State array{
 *   joins: list<array>, whereConditions: list<array>,
 *   unionBranches: list<array>, havingConditions: list<array>,
 *   ordering: array<array-key, array>, groups: list<mixed>, queryOptions: list<string>,
 *   withTotalCount: bool, updateColumns: ?array,
 *   forUpdate: bool, lockInShareMode: bool, selectLockOption: string,
 *   limit: mixed, fields: ?array, indexHints: array{FORCE: list<string>, USE: list<string>, IGNORE: list<string>},
 *   fromSource: null|array{sql: string, params: array, alias: string}
 * }
 */
final class PendingQuery
{
    public const DEFAULTS = [
        'joins' => [], 'whereConditions' => [], 'unionBranches' => [],
        'havingConditions' => [], 'ordering' => [], 'groups' => [],
        'queryOptions' => [], 'withTotalCount' => false, 'updateColumns' => null,
        'forUpdate' => false, 'lockInShareMode' => false,
        'selectLockOption' => '', 'limit' => null, 'fields' => null,
        'indexHints' => ['FORCE' => [], 'USE' => [], 'IGNORE' => []],
        'fromSource' => null,
    ];

    /** @param State $state */
    public static function parts(array $state): QueryParts
    {
        return new QueryParts(
            joins: $state['joins'],
            where: $state['whereConditions'],
            groups: $state['groups'],
            having: $state['havingConditions'],
            unions: $state['unionBranches'],
            ordering: $state['ordering'],
            updateColumns: $state['updateColumns'],
            forUpdate: $state['forUpdate'],
            lockInShareMode: $state['lockInShareMode'],
            selectLockOption: $state['selectLockOption'],
        );
    }
}
