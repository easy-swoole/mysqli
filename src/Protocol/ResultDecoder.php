<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Protocol;

use EasySwoole\Mysqli\Exception\ProtocolException;

/** @internal 解码完整的结果报文，不持有 Socket 或连接状态。 */
final class ResultDecoder
{
    /** @return array{int|string, int|string, int} 影响行数、插入 ID、服务端状态 */
    public static function parseOk(string $packet): array
    {
        $offset = 1;
        $affectedRows = Codec::lenencInt($packet, $offset);
        $insertId = Codec::lenencInt($packet, $offset);
        if ($affectedRows === null || $insertId === null) {
            throw new ProtocolException('Malformed MySQL OK packet metadata');
        }
        return [$affectedRows, $insertId, Codec::int2($packet, $offset)];
    }

    /** @return array{int, int, int, int} 语句 ID、列数、参数数、警告数 */
    public static function parsePrepareOk(string $packet): array
    {
        if (($packet[0] ?? '') !== "\0") {
            throw new ProtocolException('Malformed COM_STMT_PREPARE response');
        }
        $offset = 1;
        $statementId = Codec::int4($packet, $offset);
        $columnCount = Codec::int2($packet, $offset);
        $parameterCount = Codec::int2($packet, $offset);
        $offset++; // 跳过保留字节。
        $warningCount = Codec::int2($packet, $offset);
        return [$statementId, $columnCount, $parameterCount, $warningCount];
    }

    /** 从结果集结束包解码服务端状态。 */
    public static function parseEofStatus(string $packet): int
    {
        // 协议 4.1 的 EOF 固定为标记、两字节警告数和两字节状态。
        if (strlen($packet) !== 5 || $packet[0] !== "\xfe") {
            throw new ProtocolException('Malformed MySQL EOF packet');
        }
        $offset = 3;
        return Codec::int2($packet, $offset);
    }

    /** @return array{int, string}|null 错误码和错误消息 */
    public static function parseError(string $packet): ?array
    {
        if (($packet[0] ?? '') !== "\xff") {
            return null;
        }
        $offset = 1;
        $code = Codec::int2($packet, $offset);
        if (($packet[$offset] ?? '') === '#') {
            Codec::requireBytes($packet, $offset, 6);
            $offset += 6;
        }
        return [$code, substr($packet, $offset)];
    }

    /**
     * 解析结果字段的名称、类型及标志。
     */
    public static function parseColumn(string $packet): Column
    {
        $offset = 0;
        for ($i = 0; $i < 4; $i++) {
            Codec::skipLenencString($packet, $offset);
        }
        $name = Codec::lenencString($packet, $offset) ?? '';
        Codec::skipLenencString($packet, $offset);
        Codec::lenencInt($packet, $offset);
        Codec::int2($packet, $offset);
        Codec::int4($packet, $offset);
        $type = Codec::int1($packet, $offset);
        $flags = Codec::int2($packet, $offset);
        return new Column($name, $type, $flags, Codec::int1($packet, $offset));
    }

    /**
     * 将文本协议结果行解析为关联数组。
     */
    public static function parseTextRow(string $packet, array $columns): array
    {
        $offset = 0;
        $row = [];
        foreach ($columns as $column) {
            $value = Codec::lenencString($packet, $offset);
            $row[$column->name] = self::castTextValue($value, $column);
        }
        return $row;
    }

    /**
     * 按字段类型转换文本值，并保留超大无符号整数。
     */
    private static function castTextValue(?string $value, Column $column): mixed
    {
        if ($value === null) {
            return null;
        }
        return match ($column->type) {
            Column::TYPE_TINY,
            Column::TYPE_SHORT,
            Column::TYPE_INT24,
            Column::TYPE_YEAR => (int) $value,
            Column::TYPE_LONG => PHP_INT_SIZE === 8 ? (int) $value : self::integerValue($value, $column),
            Column::TYPE_LONGLONG => self::integerValue($value, $column),
            Column::TYPE_FLOAT, Column::TYPE_DOUBLE => (float) $value,
            default => $value,
        };
    }

    /**
     * 将二进制协议结果行解析为关联数组。
     */
    public static function parseBinaryRow(string $packet, array $columns): array
    {
        if (($packet[0] ?? '') !== "\0") {
            throw new ProtocolException('Malformed binary result row');
        }
        $offset = 1;
        $bitmapLength = intdiv(count($columns) + 9, 8);
        Codec::requireBytes($packet, $offset, $bitmapLength);
        $offset += $bitmapLength;
        $row = [];
        foreach ($columns as $index => $column) {
            $bit = $index + 2;
            if ((ord($packet[1 + intdiv($bit, 8)]) & (1 << ($bit % 8))) !== 0) {
                $row[$column->name] = null;
                continue;
            }
            $row[$column->name] = self::decodeBinaryValue($packet, $offset, $column);
        }
        return $row;
    }

    /**
     * 按字段类型解码单个二进制值。
     */
    private static function decodeBinaryValue(string $packet, int &$offset, Column $column): mixed
    {
        return match ($column->type) {
            Column::TYPE_TINY => self::unpackInteger($packet, $offset, 1, $column->isUnsigned()),
            Column::TYPE_SHORT, Column::TYPE_YEAR => self::unpackInteger($packet, $offset, 2, $column->isUnsigned()),
            Column::TYPE_LONG, Column::TYPE_INT24 => self::unpackInteger($packet, $offset, 4, $column->isUnsigned()),
            Column::TYPE_LONGLONG => self::unpackInteger($packet, $offset, 8, $column->isUnsigned()),
            Column::TYPE_FLOAT => self::unpackFloat($packet, $offset, 4),
            Column::TYPE_DOUBLE => self::unpackFloat($packet, $offset, 8),
            Column::TYPE_TIMESTAMP,
            Column::TYPE_DATE,
            Column::TYPE_TIME,
            Column::TYPE_DATETIME => self::unpackTemporal($packet, $offset, $column),
            default => Codec::lenencString($packet, $offset),
        };
    }

    /**
     * 解码二进制整数，超大无符号值返回字符串。
     */
    private static function unpackInteger(string $packet, int &$offset, int $bytes, bool $unsigned): int|string
    {
        if ($bytes < 8) {
            $value = match ($bytes) {
                1 => Codec::int1($packet, $offset),
                2 => Codec::int2($packet, $offset),
                4 => Codec::int4($packet, $offset),
            };
            $sign = 1 << ($bytes * 8 - 1);
            return !$unsigned && $value >= $sign ? $value - ($sign << 1) : $value;
        }
        if ($unsigned) {
            return Codec::int8($packet, $offset);
        }
        Codec::requireBytes($packet, $offset, 8);
        $value = unpack('P', $packet, $offset)[1];
        $offset += 8;
        return $value;
    }

    /**
     * 解码小端单精度或双精度浮点数。
     */
    private static function unpackFloat(string $packet, int &$offset, int $bytes): float
    {
        Codec::requireBytes($packet, $offset, $bytes);
        $value = unpack($bytes === 4 ? 'g' : 'e', $packet, $offset)[1];
        $offset += $bytes;
        return $value;
    }

    /**
     * 将二进制日期时间按字段精度转换为与文本协议一致的字符串。
     */
    private static function unpackTemporal(string $packet, int &$offset, Column $column): string
    {
        $length = Codec::int1($packet, $offset);
        $type = $column->type;
        $validLengths = $type === Column::TYPE_TIME ? [0, 8, 12] : [0, 4, 7, 11];
        if (!in_array($length, $validLengths, true) || strlen($packet) - $offset < $length) {
            throw new ProtocolException('Malformed binary temporal value');
        }
        $start = $offset;
        $microseconds = 0;
        if ($type === Column::TYPE_TIME) {
            $negative = false;
            $hours = $minutes = $seconds = 0;
            if ($length !== 0) {
                $negative = Codec::int1($packet, $offset) === 1;
                $days = Codec::int4($packet, $offset);
                $hours = Codec::int1($packet, $offset) + ($days * 24);
                $minutes = Codec::int1($packet, $offset);
                $seconds = Codec::int1($packet, $offset);
                $microseconds = $length === 12 ? Codec::int4($packet, $offset) : 0;
            }
            $value = sprintf('%s%02d:%02d:%02d', $negative ? '-' : '', $hours, $minutes, $seconds);
        } else {
            $year = $month = $day = $hour = $minute = $second = 0;
            if ($length !== 0) {
                $year = Codec::int2($packet, $offset);
                $month = Codec::int1($packet, $offset);
                $day = Codec::int1($packet, $offset);
                if ($length >= 7) {
                    $hour = Codec::int1($packet, $offset);
                    $minute = Codec::int1($packet, $offset);
                    $second = Codec::int1($packet, $offset);
                }
                $microseconds = $length === 11 ? Codec::int4($packet, $offset) : 0;
            }
            $value = sprintf('%04d-%02d-%02d', $year, $month, $day);
            if ($type !== Column::TYPE_DATE) {
                $value .= sprintf(' %02d:%02d:%02d', $hour, $minute, $second);
            }
        }
        $offset = $start + $length;
        // 精度来自字段元数据，零小数也保留对应位数，避免随二进制包长度变化。
        if ($type !== Column::TYPE_DATE && $column->decimals > 0 && $column->decimals <= 6) {
            $value .= '.' . substr(sprintf('%06d', $microseconds), 0, $column->decimals);
        }
        return $value;
    }

    /**
     * 转换文本整数，超大无符号值保留为字符串。
     */
    private static function integerValue(string $value, Column $column): int|string
    {
        $max = (string) PHP_INT_MAX;
        if (strlen($value) >= strlen($max) && $column->isUnsigned()) {
            // ZEROFILL 的前导零只在比较时忽略，溢出时仍返回原始字符串。
            $digits = ltrim($value, '0');
            if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
                return $value;
            }
        }
        return (int) $value;
    }
}
