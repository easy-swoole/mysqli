<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\QueryBuilder;

/** @internal 生成调试展示 SQL，不修改可执行 SQL 或参数。 */
final class SqlFormatter
{
    public static function renderForMode(string $str, array $vals, bool $noBackslashEscapes, bool $ansiQuotes): string
    {
        return self::render($str, $vals, [$noBackslashEscapes, $ansiQuotes]);
    }

    /** @param array{0: bool, 1: bool, big5?: true} $mode */
    public static function render(string $str, array $vals, array $mode): string
    {
        $index = 0;
        $start = 0;
        $result = '';
        foreach (SqlScanner::tokens($str, '?', $mode) as $offset => $_) {
            if (!array_key_exists($index, $vals)) { break; }
            $result .= substr($str, $start, $offset - $start) . self::literal($vals[$index++], $mode);
            $start = $offset + 1;
        }
        return $result . substr($str, $start);
    }

    private static function literal(mixed $value, array $mode): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return (string)(int)$value;
        }
        if (is_int($value)) {
            return (string)$value;
        }
        if (is_float($value)) {
            // 17 位有效数字可往返还原双精度值，指数写法让 MySQL 按浮点字面量解析。
            $literal = sprintf('%.17H', $value);
            return str_contains($literal, 'E') ? $literal : $literal . 'E0';
        }
        if ($mode[0]) {
            return "'" . str_replace("'", "''", $value) . "'";
        }
        if ($mode['big5'] ?? false) {
            // 跳过完整双字节字符，只对独立的 SQL 特殊字节进行转义。
            $escaped = preg_replace_callback('~' . SqlScanner::BIG5_PAIR . '(*SKIP)(*F)|[\x00\x22\x27\x5C]~',
                static fn(array $match): string => addslashes($match[0]), $value);
            return "'" . $escaped . "'";
        }
        return "'" . addslashes($value) . "'";
    }
}
