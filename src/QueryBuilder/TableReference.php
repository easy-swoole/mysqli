<?php

namespace EasySwoole\Mysqli\QueryBuilder;

/** @internal 解析表来源、前缀与别名，并校验和渲染索引提示。 */
final class TableReference
{
    public static function resolve(string $tableName, mixed $prefix, bool $quoteBare = true): array
    {
        return self::parse($tableName, $prefix, IdentifierSyntax::Standard, $quoteBare);
    }

    /**
     * @return array{sql: string, name: string, target: ?string, baseName: ?string}
     */
    public static function parse(string $tableName, mixed $prefix, IdentifierSyntax $syntax, bool $quoteBare = true): array
    {
        $source = trim($tableName);
        $scan = $syntax->scan($source);
        // 派生表和表值表达式包含 SQL，不作为普通表名添加前缀。
        if (str_starts_with($source, '(') || preg_match('/\A[^\s`(]+\s*\(/', $scan) === 1) {
            return ['sql' => $tableName, 'name' => $tableName, 'target' => null, 'baseName' => null];
        }

        $identifier = '(?:`(?:``|[^`])*`|[^\s.`()]+)';
        $reference = '~\A(?<table>' . $identifier . '(?:\s*\.\s*' . $identifier . ')*)'
            . '(?<suffix>\s+[\s\S]*)?\z~';
        if (preg_match($reference, $scan, $match, PREG_OFFSET_CAPTURE) === 1) {
            preg_match_all('~' . $identifier . '~', $match['table'][0], $tokens, PREG_OFFSET_CAPTURE);
            $parts = array_map(static function (array $token) use ($source, $syntax): string {
                $part = substr($source, $token[1], strlen($token[0]));
                return $syntax->unquotePart($part);
            }, $tokens[0]);
            $unqualified = count($parts) === 1;
            $baseName = $parts[array_key_last($parts)];
            if ($unqualified) {
                $prefix ??= '';
                $separator = strrpos($prefix, '.');
                $baseName = ($separator === false ? $prefix : substr($prefix, $separator + 1)) . $baseName;
                $quoted = $separator === false ? $syntax->identifier($baseName)
                    : $syntax->column(substr($prefix, 0, $separator)) . '.' . $syntax->identifier($baseName);
            } else {
                $quoted = implode('.', array_map($syntax->identifier(...), $parts));
            }
            $suffix = isset($match['suffix']) ? substr($source, $match['suffix'][1]) : '';
            $useQuotedName = ($unqualified && $prefix !== '') || str_contains($match['table'][0], '`');
            $name = ($useQuotedName ? $quoted : substr($source, 0, strlen($match['table'][0]))) . $suffix;
            $sql = $suffix !== '' || !$quoteBare ? $name : $quoted;
            return ['sql' => $sql, 'name' => $name, 'target' => self::alias($suffix, $match['suffix'][0] ?? '', $identifier) ?? $quoted,
                'baseName' => $baseName];
        }

        return ['sql' => $tableName, 'name' => $tableName, 'target' => null, 'baseName' => null];
    }

    private static function alias(string $suffix, string $scan, string $identifier): ?string
    {
        if ($suffix === '') {
            return null;
        }
        // 分区列表可出现在别名之前，索引提示不属于别名。
        $pattern = '~\A\s*(?:PARTITION\s*\((?:`(?:``|[^`])*`|[^`)])*\)\s*)?(?:(AS)\s+)?(' . $identifier . ')(?=\s|\z)~i';
        if (preg_match($pattern, $scan, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $alias = substr($suffix, $match[2][1], strlen($match[2][0]));
        return $match[1][0] === '' && in_array(strtoupper($alias), ['PARTITION', 'USE', 'FORCE', 'IGNORE'], true)
            ? null : $alias;
    }

    /** @param array<string, list<string>> $hints */
    public static function renderIndexHints(array $hints, IdentifierSyntax $syntax): string
    {
        $sql = '';
        foreach ($hints as $type => $names) {
            if ($names === []) { continue; }
            $indexes = array_map($syntax->quoteName(...), $names);
            $sql .= ' ' . $type . ' INDEX (' . implode(', ', $indexes) . ')';
        }
        return $sql;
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
        return self::renderIndexHints($hints, IdentifierSyntax::Standard);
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
