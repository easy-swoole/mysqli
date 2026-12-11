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

    public function scan(string $text): string
    {
        return $this === self::Big5 ? SqlScanner::maskBig5($text) : $text;
    }

    /** 还原表引用中已经分段的单个名称。 */
    public function unquotePart(string $part): string
    {
        return $part[0] === '`' ? $this->backticks(substr($part, 1, -1), true) : $part;
    }

    /** 引用单个字面标识符，不将其中的点解释为分隔符。 */
    public function identifier(mixed $name): string
    {
        if (!is_string($name) || trim($name) === '' || str_contains($name, "\0")) {
            throw new \InvalidArgumentException('Identifiers must be non-empty strings without NUL bytes');
        }
        return $this->quoteName($name);
    }

    public function quoteName(string $name): string
    {
        return '`' . $this->backticks($name) . '`';
    }

    /** 逐段引用字段名，接受已正确使用反引号引用的各段。 */
    public function column(string $name): string
    {
        $scan = $this->scan($name);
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
