<?php

namespace EasySwoole\Mysqli\QueryBuilder;

use EasySwoole\Mysqli\Exception\Exception;

/** @internal 构建既有写入表达式描述及时间间隔。 */
final class ExpressionFactory
{
    /** @return array{'[F]': array{0: mixed}} */
    public static function now(mixed $diff = null, mixed $func = "NOW()"): array
    {
        return array("[F]" => Array(self::interval($diff, $func)));
    }

    /** @return array{'[I]': string} */
    public static function inc(mixed $num = 1): array
    {
        return ['[I]' => ' + ' . self::stepValue($num, __FUNCTION__)];
    }

    /** @return array{'[I]': string} */
    public static function dec(mixed $num = 1): array
    {
        return ['[I]' => ' - ' . self::stepValue($num, __FUNCTION__)];
    }

    private static function stepValue(mixed $num, string $method): string
    {
        if (!is_numeric($num) || (is_float($num) && !is_finite($num)) || $num <= 0) {
            throw new Exception("Argument supplied to {$method} must be a positive number");
        }
        if (!is_float($num)) {
            return (string) $num;
        }
        $literal = sprintf('%.*H', -1, $num);
        $exponentAt = strpos($literal, 'E');
        if ($exponentAt === false) {
            return $literal;
        }

        // 科学计数法的尾数只有一位整数。移动小数点，避免 MySQL 将 DECIMAL 加减提升为 DOUBLE。
        $digits = rtrim(str_replace('.', '', substr($literal, 0, $exponentAt)), '0');
        $point = 1 + (int) substr($literal, $exponentAt + 1);
        $length = strlen($digits);
        // 超出 65 位时保留科学计数法，让 MySQL 直接按 DOUBLE 运算。
        if ($point > 65 || $length - $point > 65) {
            return $literal;
        }
        if ($point <= 0) {
            return '0.' . str_repeat('0', -$point) . $digits;
        }
        if ($point >= $length) {
            $integer = str_pad($digits, $point, '0');
            // 最多 20 位的整数字面量可能被解析成 BIGINT UNSIGNED；更长的整数本身就是 DECIMAL。
            return $point <= 20 ? $integer . '.0' : $integer;
        }
        return substr($digits, 0, $point) . '.' . substr($digits, $point);
    }

    /** @return array{'[N]': ?string} */
    public static function not(mixed $col = null): array
    {
        if ($col !== null && !is_string($col)) {
            throw new \TypeError('Negated column must be a string or null');
        }
        return ['[N]' => $col];
    }

    /** @return array{'[F]': array{0: mixed, 1: mixed}} */
    public static function func(mixed $expr, mixed $bindParams = null): array
    {
        return array("[F]" => array($expr, $bindParams));
    }

    private static function interval(mixed $diff, mixed $func = "NOW()"): mixed
    {
        if ($diff === null) {
            return $func;
        }
        if (preg_match('/\A\s*([+-]?)\s*([0-9]+)\s*([smhdMY]?)\s*\z/', $diff, $matches) !== 1) {
            throw new \InvalidArgumentException('Invalid time interval');
        }
        $types = ['s' => 'second', 'm' => 'minute', 'h' => 'hour', 'd' => 'day', 'M' => 'month', 'Y' => 'year'];
        $sign = $matches[1] === '' ? '+' : $matches[1];
        $type = $matches[3] === '' ? 'd' : $matches[3];
        return $func . ' ' . $sign . ' interval ' . $matches[2] . ' ' . $types[$type] . ' ';
    }
}
