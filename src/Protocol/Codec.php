<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Protocol;

use EasySwoole\Mysqli\Exception\ProtocolException;

/** @internal 读写 MySQL 协议的基础数据类型。 */
final class Codec
{
    /** 在按下标读取或解包报文字节之前，校验读取范围。 */
    public static function requireBytes(string $data, int $offset, int $length): void
    {
        if ($offset < 0 || $length < 0 || $offset > strlen($data) || $length > strlen($data) - $offset) {
            throw new ProtocolException('Malformed MySQL packet: truncated value');
        }
    }

    /**
     * 读取单字节整数并推进偏移量。
     */
    public static function int1(string $data, int &$offset): int
    {
        self::requireBytes($data, $offset, 1);
        return ord($data[$offset++]);
    }

    /**
     * 读取小端双字节整数并推进偏移量。
     */
    public static function int2(string $data, int &$offset): int
    {
        self::requireBytes($data, $offset, 2);
        $value = unpack('v', substr($data, $offset, 2))[1];
        $offset += 2;
        return $value;
    }

    /**
     * 读取小端三字节整数并推进偏移量。
     */
    public static function int3(string $data, int &$offset): int
    {
        self::requireBytes($data, $offset, 3);
        $value = ord($data[$offset]) | (ord($data[$offset + 1]) << 8) | (ord($data[$offset + 2]) << 16);
        $offset += 3;
        return $value;
    }

    /**
     * 读取小端四字节整数并推进偏移量。
     */
    public static function int4(string $data, int &$offset): int
    {
        self::requireBytes($data, $offset, 4);
        $value = unpack('V', substr($data, $offset, 4))[1];
        $offset += 4;
        return $value;
    }

    /**
     * 读取以零字节结尾的字符串并推进偏移量。
     */
    public static function nullTerminated(string $data, int &$offset): string
    {
        self::requireBytes($data, $offset, 1);
        $end = strpos($data, "\0", $offset);
        if ($end === false) {
            throw new ProtocolException('Malformed MySQL null-terminated string');
        }
        $value = substr($data, $offset, $end - $offset);
        $offset = min($end + 1, strlen($data));
        return $value;
    }

    /**
     * 读取 MySQL 长度编码整数；NULL 标记返回 null。
     * 其中无符号 64 位数值超过 PHP_INT_MAX 时返回十进制字符串，保留完整数值。
     */
    public static function lenencInt(string $data, int &$offset): int|string|null
    {
        $first = self::int1($data, $offset);
        return match ($first) {
            0xfb => null,
            0xfc => self::int2($data, $offset),
            0xfd => self::int3($data, $offset),
            0xfe => self::int8($data, $offset),
            0xff => throw new ProtocolException('Malformed MySQL length-encoded integer'),
            default => $first,
        };
    }

    /**
     * 读取小端无符号 64 位整数，并推进偏移量。
     * 不超过 PHP_INT_MAX 时返回 int，超过时返回精确的十进制字符串，避免溢出和浮点精度丢失。
     * 使用整数与十进制运算，不依赖 BCMath 或 GMP；按当前 PHP 的整数范围判断返回类型。
     */
    public static function int8(string $data, int &$offset): int|string
    {
        if ($offset < 0 || strlen($data) - $offset < 8) {
            throw new ProtocolException('Malformed MySQL unsigned 64-bit integer');
        }
        if (PHP_INT_SIZE === 8) {
            $value = unpack('P', $data, $offset)[1];
            $offset += 8;
            return $value >= 0 ? $value : sprintf('%u', $value);
        }
        $bytes = substr($data, $offset, 8);
        $offset += 8;
        $value = 0;
        for ($i = 7; $i >= 0; $i--) {
            $byte = ord($bytes[$i]);
            if (is_int($value) && $value <= intdiv(PHP_INT_MAX - $byte, 256)) {
                $value = $value * 256 + $byte;
                continue;
            }
            // 使用十进制逐位运算保留完整数值，不经过浮点转换，也无需额外扩展。
            $digits = (string) $value;
            $carry = $byte;
            for ($j = strlen($digits) - 1; $j >= 0; $j--) {
                $product = ((int) $digits[$j]) * 256 + $carry;
                $digits[$j] = (string) ($product % 10);
                $carry = intdiv($product, 10);
            }
            $value = ($carry === 0 ? '' : (string) $carry) . $digits;
        }
        return $value;
    }

    /**
     * 读取长度编码字符串，NULL 标记返回 null。
     */
    public static function lenencString(string $data, int &$offset): ?string
    {
        $length = self::lenencInt($data, $offset);
        if ($length === null) {
            return null;
        }
        if (!is_int($length) || $length < 0 || $length > strlen($data) - $offset) {
            throw new ProtocolException('Malformed MySQL length-encoded string');
        }
        $value = substr($data, $offset, $length);
        $offset += $length;
        return $value;
    }

    /** 校验并跳过长度编码字符串，不复制字符串内容。 */
    public static function skipLenencString(string $data, int &$offset): void
    {
        $length = self::lenencInt($data, $offset);
        if ($length === null) {
            return;
        }
        if (!is_int($length)) {
            throw new ProtocolException('Malformed MySQL length-encoded string');
        }
        self::requireBytes($data, $offset, $length);
        $offset += $length;
    }

    /**
     * 将整数编码为 MySQL 长度编码格式。
     */
    public static function encodeLenencInt(int $value): string
    {
        if ($value < 0xfb) {
            return chr($value);
        }
        if ($value <= 0xffff) {
            return "\xfc" . pack('v', $value);
        }
        if ($value <= 0xffffff) {
            return "\xfd" . substr(pack('V', $value), 0, 3);
        }
        return "\xfe" . pack('V2', $value & 0xffffffff, intdiv($value, 4294967296));
    }

    /**
     * 为字符串添加长度编码前缀。
     */
    public static function encodeLenencString(string $value): string
    {
        return self::encodeLenencInt(strlen($value)) . $value;
    }

    /**
     * 将字节串与循环使用的掩码逐字节异或。
     */
    public static function xorBytes(string $left, string $right): string
    {
        $result = '';
        $length = strlen($left);
        for ($i = 0; $i < $length; $i++) {
            $result .= $left[$i] ^ $right[$i % strlen($right)];
        }
        return $result;
    }
}
