<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests;

use EasySwoole\Mysqli\QueryBuilder;
use EasySwoole\Mysqli\Exception\Exception;
use PHPUnit\Framework\TestCase;

final class QueryBuilderStateTest extends TestCase
{
    private function buildResult(QueryBuilder $builder): array
    {
        return [$builder->getLastPrepareQuery(), $builder->getLastBindParams(), $builder->getLastQueryOptions(),
            $builder->getLastTransactionOp(), $builder->getLastQuery()];
    }

    public function testRawDetachesReferencedParametersFromTheCompiledQuery(): void
    {
        $id = 17;
        $name = 'Alice';
        $builder = (new QueryBuilder())->raw('SELECT ?, ?', ['id' => &$id, 8 => &$name]);
        $query = $builder->getLastCompiledQuery();
        $id = 18;
        $name = 'Bob';
        self::assertSame([17, 'Alice'], $builder->getLastBindParams());
        $builder->raw('SELECT ?', [$id]);
        self::assertSame([17, 'Alice'], $query->parameters);
        self::assertSame("SELECT 17, 'Alice'", $query->toDebugSql());
    }

    public function testTotalCountKeepsAnIndependentSnapshotUntilTheNextSuccessfulBuild(): void
    {
        $builder = new QueryBuilder();
        self::assertFalse($builder->isWithTotalCount());
        self::assertNull($builder->getTotalCountBuilder());
        $builder->big5()->noBackslashEscapes()->where('name', "O'Reilly")->withTotalCount();
        self::assertNull($builder->getTotalCountBuilder());
        $builder->get('users', 1);
        self::assertFalse($builder->isWithTotalCount());
        $data = $builder->getLastCompiledQuery();
        $counter = $builder->getTotalCountBuilder();
        $count = $counter->getLastCompiledQuery();
        self::assertSame($data->quoteMode, $count->quoteMode);
        self::assertSame(["O'Reilly"], $count->parameters);
        self::assertStringNotContainsString("O'Reilly", $count->sql);
        self::assertStringContainsString("'O''Reilly'", $counter->getLastQuery());
        self::assertNull($counter->getTotalCountBuilder());

        $builder->big5(false)->noBackslashEscapes(false)->withTotalCount()->reset();
        self::assertFalse($builder->isWithTotalCount());
        $counter->get('other');
        $saved = $builder->getTotalCountBuilder();
        self::assertSame($count, $saved->getLastCompiledQuery());
        self::assertSame($data, $builder->getLastCompiledQuery());
        $builder->get('users');
        self::assertNull($builder->getTotalCountBuilder());
        self::assertSame($count, $saved->getLastCompiledQuery());
        $builder->withTotalCount()->get('orders')->where('id', 1)->update('orders', ['status' => 'paid']);
        self::assertNull($builder->getTotalCountBuilder());
    }

    public function testTotalCountBuilderInheritsModesFromCompilationEvenAfterSourceChanges(): void
    {
        $builder = (new QueryBuilder())->big5()->ansiQuotes()->noBackslashEscapes()
            ->withTotalCount()->get('users');
        $builder->big5(false)->ansiQuotes(false)->noBackslashEscapes(false);
        $counter = $builder->getTotalCountBuilder();
        $name = "\xA5\x60";
        self::assertSame("`{$name}`", $counter->quoteIdentifier($name));

        // 重新构建才能验证构造器本身的模式，原 COUNT 快照已记录引号规则。
        $counter->reset()->raw('SELECT ?', ["O'Reilly"]);
        self::assertSame("SELECT 'O''Reilly'", $counter->getLastQuery());
        self::assertSame($builder->getLastCompiledQuery()->quoteMode, $counter->getLastCompiledQuery()->quoteMode);
    }

    public function testFailedSelectTailDoesNotPublishAPartialCount(): void
    {
        $builder = (new QueryBuilder())->withTotalCount()->where('id', 1)->get('users');
        $data = $builder->getLastCompiledQuery();
        $count = $builder->getTotalCountBuilder()->getLastCompiledQuery();
        try {
            $builder->withTotalCount()->where('id', 2)->forUpdate()->lockInShareMode()->get('orders');
            self::fail('Expected conflicting locks');
        } catch (\InvalidArgumentException) {
            self::assertSame($data, $builder->getLastCompiledQuery());
            self::assertSame($count, $builder->getTotalCountBuilder()->getLastCompiledQuery());
        }
    }

    public function testGetFieldDistinguishesImplicitAndExplicitFields(): void
    {
        $builder = new QueryBuilder();
        self::assertNull($builder->getField());
        self::assertSame(['*'], $builder->fields('*')->getField());
        self::assertSame([], $builder->fields([])->getField());
        self::assertSame(['id'], $builder->fields('id')->getField());
        self::assertSame(['id', 'name'], $builder->fields(['id', 'name'])->getField());
        self::assertNull($builder->get('users')->getField());

        $fields = $builder->selectRaw('COALESCE(name, ?)', ['guest'])->getField();
        self::assertCount(1, $fields);
        self::assertSame('COALESCE(name, ?)', $fields[0]->getSql());
        self::assertSame(['guest'], $fields[0]->getParameters());
        self::assertNull($builder->reset()->getField());
    }

    public function testLimitRowCountReadsPendingCountWithoutTheOffset(): void
    {
        $builder = new QueryBuilder();
        self::assertNull($builder->getLimitRowCount());
        self::assertSame(20, $builder->limit(20)->getLimitRowCount());
        self::assertSame(1, $builder->limit(10, 1)->getLimitRowCount());
        $builder->get('orders');
        self::assertStringEndsWith('LIMIT 10, 1', $builder->getLastPrepareQuery());
        self::assertNull($builder->getLimitRowCount());
        self::assertSame(0, $builder->limit(0)->getLimitRowCount());
        self::assertSame(0, $builder->limit(10, 0)->getLimitRowCount());
        self::assertNull($builder->reset()->getLimitRowCount());
    }

    public function testDuplicateColumnsReadPendingConfiguration(): void
    {
        $builder = new QueryBuilder();
        self::assertNull($builder->getDuplicateColumns());
        self::assertSame([], $builder->onDuplicate([])->getDuplicateColumns());
        self::assertNull($builder->onDuplicate(null)->getDuplicateColumns());

        $configuration = ['name', 'status' => null, 'score' => QueryBuilder::inc()];
        self::assertSame($configuration, $builder->onDuplicate($configuration)->getDuplicateColumns());
        $builder->insert('orders', ['id' => 1, 'name' => 'new order']);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $builder->getLastPrepareQuery());
        self::assertNull($builder->getDuplicateColumns());
        self::assertNull($builder->onDuplicate($configuration)->reset()->getDuplicateColumns());
    }

    public function testResolveTableTargetUsesTheCurrentPrefixAndAlias(): void
    {
        $builder = (new QueryBuilder())->setPrefix('shop.app_');
        self::assertSame('`shop`.`app_orders`', $builder->resolveTableTarget('orders'));
        self::assertSame('`archive`.`orders`', $builder->resolveTableTarget('archive.orders'));
        self::assertSame('o', $builder->resolveTableTarget('orders o'));
        self::assertSame('`order list`', $builder->resolveTableTarget('orders AS `order list`'));
        self::assertNull($builder->resolveTableTarget('(SELECT 1 AS id) AS o'));
        self::assertNull($builder->getLastPrepareQuery());
        $builder->get('orders');
        self::assertSame('`shop`.`app_orders`', $builder->resolveTableTarget('orders'));
        self::assertSame('`shop`.`app_orders`', $builder->reset()->resolveTableTarget('orders'));
    }

    public function testHasWhereOnlyReadsPendingWhereConditions(): void
    {
        $builder = new QueryBuilder();
        self::assertFalse($builder->hasWhere());
        $builder->join('users u', 'u.id=o.userId')->joinWhere('users u', 'u.enabled', true);
        self::assertFalse($builder->hasWhere());
        $builder->having('COUNT(*)', 1, '>');
        self::assertFalse($builder->hasWhere());

        $builder->where('o.id', 42);
        self::assertTrue($builder->hasWhere());
        self::assertNull($builder->getLastPrepareQuery());
        self::assertFalse($builder->reset()->hasWhere());
        self::assertTrue($builder->whereRaw('1 = 1')->hasWhere());
        self::assertFalse($builder->reset()->hasWhere());

        $builder->whereGroup(static fn(QueryBuilder $group) => $group->where('id', 42));
        self::assertTrue($builder->hasWhere());
        $builder->get('orders');
        $sql = $builder->getLastPrepareQuery();
        self::assertStringContainsString('WHERE', $sql);
        self::assertFalse($builder->hasWhere());
        self::assertSame($sql, $builder->reset()->getLastPrepareQuery());
        self::assertFalse($builder->hasWhere());
    }

    public function testUpdateAndDeleteCanStillBeBuiltWithoutWhere(): void
    {
        $builder = new QueryBuilder();
        $builder->update('orders', ['status' => 'archived']);
        self::assertSame('UPDATE `orders` SET `status` = ?', $builder->getLastPrepareQuery());
        self::assertSame(['archived'], $builder->getLastBindParams());
        self::assertSame('DELETE FROM `orders`', $builder->delete('orders')->getLastPrepareQuery());
    }

    public function testClonesStayIndependentAfterWhereHelpersAndWhenHelpersRunOnTheClone(): void
    {
        $helpers = [
            fn(QueryBuilder $q) => $q->whereRaw('score > ?', [2]),
            fn(QueryBuilder $q) => $q->whereColumn('r.score', 'r.baseline'),
            fn(QueryBuilder $q) => $q->whereGroup(static fn(QueryBuilder $nested) => $nested->whereRaw('score > ?', [2])->orWhereColumn('r.score', 'r.baseline')),
        ];
        foreach ($helpers as $helper) {
            $original = (new QueryBuilder())->where('tenantId', 7);
            $helper($original);
            $fork = clone $original;
            $fork->where('fork_only', 31);
            $original->where('original_only', 41);
            $expectedFork = (new QueryBuilder())->where('tenantId', 7);
            $helper($expectedFork);
            $expectedFork->where('fork_only', 31)->get('records r');
            $expectedOriginal = (new QueryBuilder())->where('tenantId', 7);
            $helper($expectedOriginal);
            $expectedOriginal->where('original_only', 41)->get('records r');
            self::assertSame($this->buildResult($expectedFork), $this->buildResult($fork->get('records r')));
            self::assertSame($this->buildResult($expectedOriginal), $this->buildResult($original->get('records r')));

            $original = (new QueryBuilder())->where('tenantId', 7);
            $fork = clone $original;
            $helper($fork);
            $fork->get('records r');
            self::assertSame($this->buildResult((new QueryBuilder())->where('tenantId', 7)->get('records r')), $this->buildResult($original->get('records r')));
        }
    }

    public function testClonesStayIndependentAfterEveryHavingHelper(): void
    {
        $helpers = [
            fn(QueryBuilder $q) => $q->having('SUM(score)', 2, '>'),
            fn(QueryBuilder $q) => $q->havingRaw('SUM(score) > ?', [2]),
            fn(QueryBuilder $q) => $q->havingColumn('paid', 'total'),
            fn(QueryBuilder $q) => $q->havingGroup(static fn(QueryBuilder $nested) => $nested->havingRaw('SUM(score) > ?', [2])->orHavingColumn('paid', 'total')),
        ];
        foreach ($helpers as $helper) {
            $original = (new QueryBuilder())->groupBy('tenantId')->having('COUNT(*)', 1, '>');
            $helper($original);
            $fork = clone $original;
            $fork->orHaving('SUM(refund)', 31, '>');
            $original->having('SUM(refund)', 41, '>');
            $expectedFork = (new QueryBuilder())->groupBy('tenantId')->having('COUNT(*)', 1, '>');
            $helper($expectedFork);
            $expectedFork->orHaving('SUM(refund)', 31, '>')->get('records', null, 'tenantId');
            $expectedOriginal = (new QueryBuilder())->groupBy('tenantId')->having('COUNT(*)', 1, '>');
            $helper($expectedOriginal);
            $expectedOriginal->having('SUM(refund)', 41, '>')->get('records', null, 'tenantId');
            self::assertSame($this->buildResult($expectedFork), $this->buildResult($fork->get('records', null, 'tenantId')));
            self::assertSame($this->buildResult($expectedOriginal), $this->buildResult($original->get('records', null, 'tenantId')));
        }
    }

    public function testClonesStayIndependentAfterJoinOnAndGroupedJoinHelpers(): void
    {
        $base = static fn(): QueryBuilder => (new QueryBuilder())->join('users u', 'u.id=r.userId', 'LEFT')->where('r.tenantId', 7);
        $helpers = [
            fn(QueryBuilder $q) => $q->joinWhere('users u', 'u.active', 2),
            fn(QueryBuilder $q) => $q->joinOn('users u', 'u.tenantId', 'r.tenantId'),
            fn(QueryBuilder $q) => $q->joinWhereGroup('users u', static fn(QueryBuilder $nested) => $nested->whereRaw('u.active = ?', [2])->whereColumn('u.tenantId', 'r.tenantId')),
            fn(QueryBuilder $q) => $q->joinOrWhereGroup('users u', static fn(QueryBuilder $nested) => $nested->where('u.active', 2)),
            fn(QueryBuilder $q) => $q->joinOn('users u', 'u.tenantId', 'r.tenantId')
                ->joinWhereGroup('users u', static fn(QueryBuilder $nested) => $nested->where('u.active', 2)->orWhere('u.role', 'staff'))
                ->joinOrOn('users u', 'u.ownerId', 'r.ownerId')
                ->joinOrWhereGroup('users u', static fn(QueryBuilder $nested) => $nested->where('u.public', true)),
        ];
        foreach ($helpers as $helper) {
            $original = $base();
            $helper($original);
            $fork = clone $original;
            $fork->joinWhere('users u', 'u.branch', 31);
            $original->joinWhere('users u', 'u.branch', 41);
            $expectedFork = $base();
            $helper($expectedFork);
            $expectedFork->joinWhere('users u', 'u.branch', 31)->get('records r');
            $expectedOriginal = $base();
            $helper($expectedOriginal);
            $expectedOriginal->joinWhere('users u', 'u.branch', 41)->get('records r');
            self::assertSame($this->buildResult($expectedFork), $this->buildResult($fork->get('records r')));
            self::assertSame($this->buildResult($expectedOriginal), $this->buildResult($original->get('records r')));
        }
    }

    public function testGroupCallbacksCaptureConditionsInsteadOfRetainingTheTemporaryBuilder(): void
    {
        $where = null;
        $having = null;
        $on = null;
        $builder = (new QueryBuilder())->join('users u', 'u.id=r.userId')
            ->whereGroup(static function (QueryBuilder $q) use (&$where): void { $where = $q; $q->whereRaw('r.active = ?', [1]); })
            ->havingGroup(static function (QueryBuilder $q) use (&$having): void { $having = $q; $q->havingRaw('COUNT(*) > ?', [2]); })
            ->joinWhereGroup('users u', static function (QueryBuilder $q) use (&$on): void { $on = $q; $q->where('u.active', 3); });
        $where->where('later_where', 11);
        $having->having('later_having', 12);
        $on->where('later_on', 13);
        $fork = clone $builder;
        $builder->get('records r');
        $fork->get('records r');
        self::assertSame([3, 1, 2], $builder->getLastBindParams());
        self::assertSame($this->buildResult($builder), $this->buildResult($fork));
        self::assertStringNotContainsString('later_', $builder->getLastPrepareQuery());
    }

    public function testCompletedOutputsAndReturnedParameterArraysStayIndependentAcrossClones(): void
    {
        $original = (new QueryBuilder())->distinct()->where('id', 1)->get('records');
        $completed = $this->buildResult($original);
        $parameters = $original->getLastBindParams();
        $parameters[0] = 'changed';
        $options = $original->getLastQueryOptions();
        $options[] = 'ALL';
        $fork = clone $original;
        $fork->whereRaw('id > ?', [2])->get('archive');
        self::assertSame($completed, $this->buildResult($original));
        $forkCompleted = $this->buildResult($fork);
        $original->whereColumn('a.id', 'b.id')->get('records a');
        self::assertSame($forkCompleted, $this->buildResult($fork));
    }

    public function testResetDiscardsOnlyPendingStateWhileKeepingCompletedOutputAndPersistentSettings(): void
    {
        $builder = (new QueryBuilder())->setPrefix('app_')->setLockTableMode('WRITE')->where('id', 1)->get('records');
        $completed = $this->buildResult($builder);
        $builder->selectRaw('? AS pending', [2])->whereRaw('id = ?', [3])->distinct()->forceIndex('idx_id')->skipLocked()->limit(5);
        self::assertSame($completed, $this->buildResult($builder));
        self::assertSame(['DISTINCT'], $builder->getQueryOptions());
        $builder->reset();
        self::assertSame($completed, $this->buildResult($builder));
        self::assertSame([], $builder->getQueryOptions());
        $builder->get('records');
        self::assertSame('SELECT  * FROM `app_records`', $builder->getLastPrepareQuery());
        self::assertSame([], $builder->getLastBindParams());
        $builder->lockTable('records');
        self::assertSame('LOCK TABLES `app_records` WRITE', $builder->getLastPrepareQuery());
    }

    public function testPublishedCompiledQueryRetainsSqlParametersAndQuoteMode(): void
    {
        $builder = new QueryBuilder();
        self::assertNull($builder->getLastCompiledQuery());
        $sql = 'SELECT ? AS "name?", ? AS "suffix' . chr(92) . '"';
        $parameters = ["O'Reilly", 'a' . chr(92) . 'b'];
        $builder->noBackslashEscapes()->ansiQuotes()->raw($sql, $parameters);
        $first = $builder->getLastCompiledQuery();
        $debug = 'SELECT \'O\'\'Reilly\' AS "name?", \'a' . chr(92) . 'b\' AS "suffix' . chr(92) . '"';
        self::assertSame($builder->getLastPrepareQuery(), $first->sql);
        self::assertSame($builder->getLastBindParams(), $first->parameters);
        self::assertSame($debug, $first->toDebugSql());
        self::assertSame($builder->getLastQuery(), $first->toDebugSql());

        $builder->noBackslashEscapes(false)->ansiQuotes(false)->raw('SELECT 2 AS value');
        $second = $builder->getLastCompiledQuery();
        self::assertNotSame($first, $second);
        self::assertSame('SELECT 2 AS value', $second->toDebugSql());
        self::assertSame($sql, $first->sql);
        self::assertSame($parameters, $first->parameters);
        self::assertSame($debug, $first->toDebugSql());
    }

    public function testFromSubUnionInAndExistsCaptureBuiltQueriesWhenAttached(): void
    {
        $sub = QueryBuilder::subQuery()->where('state', 'initial')->get('items', null, 'id');
        $branch = (new QueryBuilder())->where('state', 'branch_initial')->get('archive', null, 'id');
        // 抽离后的 SELECT 规划器不得拒绝原先可用的 null 空前缀。
        $from = (new QueryBuilder())->setPrefix(null)->fromSub($sub, 's');
        $union = (new QueryBuilder())->union($branch);
        $in = (new QueryBuilder())->whereIn('id', $sub)->whereNotIn('otherId', $sub);
        $exists = (new QueryBuilder())->whereExists($sub)->whereNotExists($sub);
        $sub->where('state', 'later')->get('items', null, 'id');
        $branch->where('state', 'branch_later')->get('archive', null, 'id');
        $from->get(null);
        $union->get('items', null, 'id');
        $in->get('items');
        $exists->get('items');
        self::assertSame(['initial'], $from->getLastBindParams());
        self::assertSame(['branch_initial'], $union->getLastBindParams());
        self::assertSame(['initial', 'initial'], $in->getLastBindParams());
        self::assertSame(['initial', 'initial'], $exists->getLastBindParams());
        $completed = [$this->buildResult($from), $this->buildResult($union), $this->buildResult($in), $this->buildResult($exists)];
        $sub->raw('SELECT ? AS id', ['future']);
        $branch->raw('SELECT ? AS id', ['branch_future']);
        self::assertSame($completed, [$this->buildResult($from), $this->buildResult($union), $this->buildResult($in), $this->buildResult($exists)]);
    }

    public function testCloningKeepsAttachedConditionSubquerySnapshots(): void
    {
        $sub = QueryBuilder::subQuery()->where('state', 'first')->get('items', null, 'id');
        $original = (new QueryBuilder())->whereIn('id', $sub)->whereExists($sub);
        $fork = clone $original;
        $sub->where('state', 'second')->get('items', null, 'id');
        self::assertSame(['first', 'first'], $fork->get('items')->getLastBindParams());
        $sub->where('state', 'third')->get('items', null, 'id');
        self::assertSame(['first', 'first'], $original->get('items')->getLastBindParams());
        self::assertSame(['first', 'first'], $fork->getLastBindParams());
    }

    public function testJoinSubquerySnapshotsAreSharedAcrossOuterClones(): void
    {
        $sub = QueryBuilder::subQuery('u')->where('state', 'first')->get('users', null, 'id');
        $original = (new QueryBuilder())->join($sub, 'u.id=r.userId')->joinWhereGroup('u', static fn(QueryBuilder $q) => $q->where('u.enabled', true));
        $fork = clone $original;
        $sub->where('state', 'second')->get('users', null, 'id');
        self::assertSame(['first', true], $fork->get('records r')->getLastBindParams());
        $sub->where('state', 'third')->get('users', null, 'id');
        self::assertSame(['first', true], $original->get('records r')->getLastBindParams());
    }
}
