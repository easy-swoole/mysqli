<?php

namespace EasySwoole\Mysqli\QueryBuilder;

use EasySwoole\Mysqli\Expression;

/** @internal 保存单次编译的 SQL 及按顺序排列的参数。 */
final class SqlBuffer
{
    public IdentifierSyntax $identifiers = IdentifierSyntax::Standard;
    public ?string $baseTableName = null;
    public bool $unionOperandNeedsParentheses = true;

    /** @param array<array-key, mixed> $parameters */
    public function __construct(public string $sql, public array $parameters = [], public mixed $tableName = '') {}

    public function bind(mixed $value): void { $this->parameters[] = $value; }

    /** 在表达式出现的位置绑定其参数，返回供子句拼接的 SQL。 */
    public function bindExpression(Expression $expression): string
    {
        $this->bindAll($expression->getParameters());
        return $expression->getSql();
    }

    /** @param iterable<mixed> $values */
    public function bindAll(iterable $values): void
    {
        foreach ($values as $value) { $this->bind($value); }
    }
}
