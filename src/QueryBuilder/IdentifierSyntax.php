<?php

namespace EasySwoole\Mysqli\QueryBuilder;

/** @internal 按连接使用的字符边界解析和引用 SQL 标识符。 */
enum IdentifierSyntax
{
    case Standard;
    case Big5;

    public static function forMode(array $mode): self
    {
        return ($mode['big5'] ?? false) ? self::Big5 : self::Standard;
    }

    /** 折叠独立的 ASCII 字母，双字节字符的尾字节保留原值。 */
    public function columnKey(string $name): string
    {
        return $this === self::Big5
            ? preg_replace_callback('~' . SqlScanner::BIG5_PAIR . '(*SKIP)(*F)|[A-Z]+~',
                static fn(array $m): string => strtolower($m[0]), $name)
            : strtolower($name);
    }

    /** 仅将独立的反引号转义或还原。 */
    private function backticks(string $text, bool $unquote = false): string
    {
        [$from, $to] = $unquote ? ['``', '`'] : ['`', '``'];
        return $this === self::Big5
            ? preg_replace('~' . SqlScanner::BIG5_PAIR . '(*SKIP)(*F)|' . $from . '~', $to, $text)
            : str_replace($from, $to, $text);
    }

    /**
     * @return array{sql: string, name: string, target: ?string, baseName: ?string}
     */
    public function resolve(string $tableName, mixed $prefix, bool $quoteBare = true): array
    {
        $source = trim($tableName);
        $scan = $this === self::Big5 ? SqlScanner::maskBig5($source) : $source;
        // 派生表和表值表达式包含 SQL，不作为普通表名添加前缀。
        if (str_starts_with($source, '(') || preg_match('/\A[^\s`(]+\s*\(/', $scan) === 1) {
            return ['sql' => $tableName, 'name' => $tableName, 'target' => null, 'baseName' => null];
        }

        $identifier = '(?:`(?:``|[^`])*`|[^\s.`()]+)';
        $reference = '~\A(?<table>' . $identifier . '(?:\s*\.\s*' . $identifier . ')*)'
            . '(?<suffix>\s+[\s\S]*)?\z~';
        if (preg_match($reference, $scan, $match, PREG_OFFSET_CAPTURE) === 1) {
            preg_match_all('~' . $identifier . '~', $match['table'][0], $tokens, PREG_OFFSET_CAPTURE);
            $parts = array_map(function (array $token) use ($source): string {
                $part = substr($source, $token[1], strlen($token[0]));
                return $part[0] === '`' ? $this->backticks(substr($part, 1, -1), true) : $part;
            }, $tokens[0]);
            $unqualified = count($parts) === 1;
            $baseName = $parts[array_key_last($parts)];
            if ($unqualified) {
                $prefix ??= '';
                $separator = strrpos($prefix, '.');
                $baseName = ($separator === false ? $prefix : substr($prefix, $separator + 1)) . $baseName;
                $quoted = $separator === false ? $this->identifier($baseName)
                    : $this->column(substr($prefix, 0, $separator)) . '.' . $this->identifier($baseName);
            } else {
                $quoted = implode('.', array_map($this->identifier(...), $parts));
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
    public function indexHints(array $hints): string
    {
        $sql = '';
        foreach ($hints as $type => $names) {
            if ($names === []) { continue; }
            $indexes = array_map($this->quoteName(...), $names);
            $sql .= ' ' . $type . ' INDEX (' . implode(', ', $indexes) . ')';
        }
        return $sql;
    }

    /** 引用单个字面标识符，不将其中的点解释为分隔符。 */
    public function identifier(mixed $name): string
    {
        if (!is_string($name) || trim($name) === '' || str_contains($name, "\0")) {
            throw new \InvalidArgumentException('Identifiers must be non-empty strings without NUL bytes');
        }
        return $this->quoteName($name);
    }

    private function quoteName(string $name): string
    {
        return '`' . $this->backticks($name) . '`';
    }

    /** 逐段引用字段名，接受已正确使用反引号引用的各段。 */
    public function column(string $name): string
    {
        $scan = $this === self::Big5 ? SqlScanner::maskBig5($name) : $name;
        $parts = [];
        $length = strlen($name);
        $position = 0;
        while ($position < $length) {
            $part = '';
            if ($scan[$position] === '`') {
                $position++;
                $closed = false;
                while ($position < $length) {
                    if ($scan[$position] !== '`') { $part .= $name[$position++]; continue; }
                    if ($position + 1 < $length && $scan[$position + 1] === '`') {
                        $part .= '`'; $position += 2; continue;
                    }
                    $position++; $closed = true; break;
                }
                if (!$closed || ($position < $length && $scan[$position] !== '.')) {
                    throw new \InvalidArgumentException('Malformed quoted column reference');
                }
            } else {
                while ($position < $length && $scan[$position] !== '.') { $part .= $name[$position++]; }
            }
            $parts[] = $this->identifier($part);
            if ($position < $length) {
                $position++;
                if ($position === $length) { throw new \InvalidArgumentException('Column references must not contain empty components'); }
            }
        }
        if ($parts === []) { throw new \InvalidArgumentException('Column reference must not be empty'); }
        return implode('.', $parts);
    }
}
