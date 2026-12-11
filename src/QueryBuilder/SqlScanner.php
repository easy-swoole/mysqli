<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\QueryBuilder;

/** @internal 按原始字符串偏移查找引号之外的指定字符。 */
final class SqlScanner
{
    // MySQL big5 字符集的双字节范围，尾字节可能是 ASCII 反斜杠或反引号。
    public const BIG5_PAIR = '[\xA1-\xF9][\x40-\x7E\xA1-\xFE]';

    /** @param array{0: bool, 1: bool, big5?: true} $mode */
    public static function tokens(string $sql, string $tokens, array $mode): \Generator
    {
        if ($mode['big5'] ?? false) {
            // 扫描副本保留字节偏移，调用方始终从原 SQL 截取文本。
            $sql = preg_replace('~' . self::BIG5_PAIR . '~', 'xx', $sql);
        }
        return self::tokensForMode($sql, $tokens, $mode[0], $mode[1]);
    }

    /** @return \Generator<int, string> */
    public static function tokensForMode(
        string $sql,
        string $tokens,
        bool $noBackslashEscapes,
        bool $ansiQuotes,
    ): \Generator {
        $special = $tokens . "'\"`";
        $length = strlen($sql);
        for ($offset = 0; $offset < $length; $offset++) {
            $offset += strcspn($sql, $special, $offset);
            if ($offset === $length) { break; }
            $character = $sql[$offset];
            if ($character === "'" || $character === '"' || $character === '`') {
                $stringQuote = $character === "'" || ($character === '"' && !$ansiQuotes);
                $offset = self::quoteEnd($sql, $offset, $character, $stringQuote && !$noBackslashEscapes);
            } elseif (str_contains($tokens, $character)) {
                yield $offset => $character;
            }
        }
    }

    private static function quoteEnd(string $sql, int $offset, string $quote, bool $backslashEscapes): int
    {
        $special = $backslashEscapes ? $quote . '\\' : $quote;
        $length = strlen($sql);
        for ($offset++; $offset < $length; $offset += 2) {
            $offset += strcspn($sql, $special, $offset);
            if ($offset === $length || ($sql[$offset] === $quote && ($sql[$offset + 1] ?? null) !== $quote)) {
                return $offset;
            }
        }
        return $length;
    }
}
