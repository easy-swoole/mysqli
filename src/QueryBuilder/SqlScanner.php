<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\QueryBuilder;

/** @internal 按原始字符串偏移查找引号之外的指定字符。 */
final class SqlScanner
{
    // MySQL big5 字符集的双字节范围，尾字节可能是 ASCII 反斜杠或反引号。
    public const BIG5_PAIR = '[\xA1-\xF9][\x40-\x7E\xA1-\xFE]';

    /** 保留字节偏移，屏蔽双字节字符中与 SQL 标点相同的尾字节。 */
    public static function maskBig5(string $sql): string
    {
        return preg_replace('~' . self::BIG5_PAIR . '~', 'xx', $sql);
    }

    /** @return \Generator<int, string> */
    public static function tokensForMode(
        string $sql,
        string $tokens,
        bool $noBackslashEscapes,
        bool $ansiQuotes,
    ): \Generator {
        return self::tokens($sql, $tokens, [$noBackslashEscapes, $ansiQuotes]);
    }

    /** @param array{0: bool, 1: bool, big5?: true} $mode */
    public static function tokens(string $sql, string $tokens, array $mode): \Generator
    {
        [$noBackslashEscapes, $ansiQuotes] = $mode;
        if ($mode['big5'] ?? false) {
            $sql = self::maskBig5($sql);
        }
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
