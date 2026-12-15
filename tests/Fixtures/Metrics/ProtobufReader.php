<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\Metrics;

use RuntimeException;

use function ord;
use function strlen;
use function substr;
use function unpack;

/**
 * Minimal protobuf wire reader for the tests (independent of the encoder): a message becomes a list of
 * `[field, wireType, value]` where value is an int (varint), a raw 8-byte string (fixed64) or the payload bytes.
 */
final class ProtobufReader
{
    /**
     * @return list<array{0: int, 1: int, 2: int|string}>
     */
    public static function fields(string $bytes): array
    {
        $fields = [];
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $tag   = self::varint($bytes, $offset);
            $field = $tag >> 3;
            $wire  = $tag & 7;
            if ($wire === 0) {
                $fields[] = [$field, $wire, self::varint($bytes, $offset)];
            } elseif ($wire === 1) {
                $fields[] = [$field, $wire, substr($bytes, $offset, 8)];
                $offset += 8;
            } elseif ($wire === 2) {
                $size     = self::varint($bytes, $offset);
                $fields[] = [$field, $wire, substr($bytes, $offset, $size)];
                $offset += $size;
            } else {
                throw new RuntimeException('Unsupported wire type ' . $wire);
            }
        }

        return $fields;
    }

    /**
     * Payloads of every occurrence of `$field`.
     *
     * @return list<int|string>
     */
    public static function all(string $bytes, int $field): array
    {
        $out = [];
        foreach (self::fields($bytes) as [$number, , $value]) {
            if ($number === $field) {
                $out[] = $value;
            }
        }

        return $out;
    }

    public static function first(string $bytes, int $field): int|string|null
    {
        return self::all($bytes, $field)[0] ?? null;
    }

    public static function double(string $raw): float
    {
        $unpacked = (array) unpack('e', $raw);

        return (float) ($unpacked[1] ?? 0.0);
    }

    public static function fixed64(string $raw): int
    {
        $unpacked = (array) unpack('P', $raw);

        return (int) ($unpacked[1] ?? 0);
    }

    private static function varint(string $bytes, int &$offset): int
    {
        $result = 0;
        $shift  = 0;
        do {
            $byte = ord($bytes[$offset++]);
            $result |= ($byte & 0x7F) << $shift;
            $shift += 7;
        } while ($byte >= 0x80);

        return $result;
    }
}
