<?php

namespace EasySwoole\Mysqli\QueryBuilder;

/** @internal 默认字符集的表引用入口及索引提示参数校验。 */
final class TableReference
{
    public static function resolve(string $tableName, mixed $prefix, bool $quoteBare = true): array
    {
        return IdentifierSyntax::Standard->resolve($tableName, $prefix, $quoteBare);
    }

    /** @return list<string> */
    public static function normalizeIndexes(string|array $indexes): array
    {
        $indexes = is_array($indexes) ? array_values($indexes) : [$indexes];
        foreach ($indexes as $index) {
            if (!is_string($index) || trim($index) === '' || str_contains($index, "\0")) {
                throw new \InvalidArgumentException('Index names must be non-empty strings without NUL bytes');
            }
        }
        return $indexes;
    }

    public static function indexHints(array $hints): string
    {
        return IdentifierSyntax::Standard->indexHints($hints);
    }

    public static function identifier(mixed $name): string
    {
        return IdentifierSyntax::Standard->identifier($name);
    }

    public static function column(string $name): string
    {
        return IdentifierSyntax::Standard->column($name);
    }
}
