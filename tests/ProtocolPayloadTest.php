<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests;

use EasySwoole\Mysqli\Exception\ProtocolException;
use EasySwoole\Mysqli\Protocol\Codec;
use EasySwoole\Mysqli\Protocol\Column;
use EasySwoole\Mysqli\Protocol\PacketPayload;
use EasySwoole\Mysqli\Protocol\ParameterEncoder;
use EasySwoole\Mysqli\Protocol\ResultDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProtocolPayloadTest extends TestCase
{
    #[DataProvider('packetParts')]
    public function testPayloadPartsPreserveBytesAcrossChunkBoundaries(array $parts, int $limit, array $expected): void
    {
        $chunks = iterator_to_array(PacketPayload::packetChunks($parts, $limit), false);
        self::assertSame($expected, $chunks);
        self::assertSame(implode('', $parts), implode('', $chunks));
    }

    public static function packetParts(): array
    {
        return [
            'empty' => [[], 4, ['']],
            'empty strings' => [['', ''], 4, ['']],
            'exact boundary' => [['ab', 'cd'], 4, ['abcd', '']],
            'multiple boundaries' => [['a', 'bcdef', 'ghi'], 4, ['abcd', 'efgh', 'i']],
            'binary and empty parts' => [["\0\xff", '', "\x01\x02\x03"], 2, ["\0\xff", "\x01\x02", "\x03"]],
        ];
    }

    #[DataProvider('packetChunks')]
    public function testPacketChunksIncludeTerminatorOnlyAtExactBoundaries(array $parts, array $expected): void
    {
        self::assertSame($expected, iterator_to_array(PacketPayload::packetChunks($parts, 4), false));
    }

    public static function packetChunks(): array
    {
        return [
            'empty payload' => [[], ['']],
            'empty parts' => [['', ''], ['']],
            'partial packet' => [['ab', 'c'], ['abc']],
            'one full packet' => [['ab', 'cd', ''], ['abcd', '']],
            'two full packets' => [['abc', 'defgh'], ['abcd', 'efgh', '']],
            'full and partial packets' => [['abcde', 'fg'], ['abcd', 'efg']],
        ];
    }

    public function testInvalidChunkSizeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array(PacketPayload::packetChunks(['x'], 0));
    }

    public function testParameterEncodingPreservesNullBitmapTypesAndBinaryValues(): void
    {
        [$bitmap, $types, $parts] = ParameterEncoder::encode([null, true, false, -1, 1.25, "\0\xff", '']);
        self::assertSame("\x01", $bitmap);
        self::assertSame("\x06\0\x01\0\x01\0\x08\0\x05\0\xfd\0\xfd\0", $types);
        self::assertSame("\x01\0" . str_repeat("\xff", 8) . pack('e', 1.25) . "\x02\0\xff\0", implode('', $parts));
        self::assertSame(['', '', []], ParameterEncoder::encode([]));
        [$bitmap] = ParameterEncoder::encode([null, 1, 2, 3, 4, 5, 6, 7, null]);
        self::assertSame("\x01\x01", $bitmap);
    }

    public function testUnsupportedParameterFailsBeforeSending(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ParameterEncoder::encode([new \stdClass()]);
    }

    #[DataProvider('truncatedValues')]
    public function testTruncatedIntegersFailWithoutAdvancingOffset(string $method, string $packet): void
    {
        $offset = 1;
        try {
            Codec::{$method}($packet, $offset);
            self::fail('Expected protocol error');
        } catch (ProtocolException) {
            self::assertSame(1, $offset);
        }
    }

    public static function truncatedValues(): array
    {
        return [['int1', 'x'], ['int2', 'xy'], ['int3', 'xyz'], ['int4', 'xyzw']];
    }

    #[DataProvider('truncatedRows')]
    public function testTruncatedBinaryRowsFailAsProtocolErrors(string $packet, int $type): void
    {
        $this->expectException(ProtocolException::class);
        ResultDecoder::parseBinaryRow($packet, [new Column('v', $type, 0)]);
    }

    public static function truncatedRows(): array
    {
        return [['', Column::TYPE_LONG], ["\0", Column::TYPE_LONG], ["\0\0\x01", Column::TYPE_LONG], ["\0\0\x01", Column::TYPE_DOUBLE]];
    }

    public function testBinaryNullBitmapAndOffsetsAcrossBytes(): void
    {
        $columns = [
            new Column('a', Column::TYPE_TINY, 0), new Column('b', Column::TYPE_SHORT, 0),
            new Column('c', Column::TYPE_FLOAT, 0), new Column('d', Column::TYPE_LONG, 0),
            new Column('e', Column::TYPE_DOUBLE, 0), new Column('f', Column::TYPE_YEAR, 0),
            new Column('g', Column::TYPE_DOUBLE, 0), new Column('h', Column::TYPE_VAR_STRING, 0),
        ];
        // 空值位图保留前两位，a 和 g 分处两个字节。
        $packet = "\0\x04\x01" . pack('vgVev', 257, 1.25, 70000, -2.5, 2026) . "\x02ok";
        self::assertSame(['a' => null, 'b' => 257, 'c' => 1.25, 'd' => 70000,
            'e' => -2.5, 'f' => 2026, 'g' => null, 'h' => 'ok'], ResultDecoder::parseBinaryRow($packet, $columns));
    }

    public function testUnsignedTextIntegersPreserveRangeAndPadding(): void
    {
        $values = ['4294967295', (string) PHP_INT_MAX, '00000000000000000009', '09223372036854775808', '18446744073709551615'];
        $packet = '';
        $columns = [];
        foreach ($values as $i => $value) {
            $columns[] = new Column('c' . $i, $i === 0 ? Column::TYPE_LONG : Column::TYPE_LONGLONG, 0x20);
            $packet .= chr(strlen($value)) . $value;
        }
        self::assertSame(['c0' => PHP_INT_SIZE === 8 ? 4294967295 : '4294967295', 'c1' => PHP_INT_MAX,
            'c2' => 9, 'c3' => $values[3], 'c4' => $values[4]], ResultDecoder::parseTextRow($packet, $columns));
    }

    public function testInvalidLengthMarkerIsRejected(): void
    {
        $offset = 0;
        $this->expectException(ProtocolException::class);
        Codec::lenencInt("\xff", $offset);
    }
}
