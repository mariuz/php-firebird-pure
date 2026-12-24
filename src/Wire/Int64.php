<?php

declare(strict_types=1);

namespace FirebirdPure\Wire;

use FirebirdPure\Statement;

/**
 * Big-endian 64-bit integers on 64-bit and 32-bit PHP. 32-bit PHP has no 64-bit pack() codes, and its int has
 * 32 bits: there a BIGINT is read as a decimal string, as pdo_firebird and php-firebird do.
 *
 * @internal
 */
final class Int64
{
    /** The 8 bytes at $pos, as an int, or a decimal string where PHP's int is too small. */
    public static function read(string $buf, int $pos = 0): int|string
    {
        if (PHP_INT_SIZE === 8) {
            return unpack('J', $buf, $pos)[1];
        }
        $p = unpack('Nhi/Nlo', $buf, $pos);
        $hi = self::signed($p['hi']);
        $lo = self::signed($p['lo']);
        if (($hi === 0 && $lo >= 0) || ($hi === -1 && $lo < 0)) {
            return $lo;
        }
        return Statement::int128(str_repeat($hi < 0 ? "\xFF" : "\0", 8) . substr($buf, $pos, 8), 0);
    }

    /** The 8 bytes at $pos as a decimal string. */
    public static function text(string $buf, int $pos = 0): string
    {
        return PHP_INT_SIZE === 8
            ? (string) unpack('J', $buf, $pos)[1]
            : Statement::int128(str_repeat((\ord($buf[$pos]) & 0x80) !== 0 ? "\xFF" : "\0", 8) . substr($buf, $pos, 8), 0);
    }

    /** The 8 bytes at $pos with $places decimal places, as a decimal string. */
    public static function scaled(string $buf, int $pos, int $places): string
    {
        $v = self::read($buf, $pos);
        if (\is_int($v)) {
            return Statement::scaledInt($v, $places);
        }
        if ($places <= 0) {
            return $v . str_repeat('0', -$places);
        }
        return Statement::int128(str_repeat($v[0] === '-' ? "\xFF" : "\0", 8) . substr($buf, $pos, 8), $places);
    }

    /** A PHP int as 8 big-endian bytes. */
    public static function write(int $v): string
    {
        return PHP_INT_SIZE === 8 ? pack('J', $v) : pack('N2', $v < 0 ? -1 : 0, $v);
    }

    /** An unsigned 32-bit value from unpack() as a signed int, on 32-bit and 64-bit PHP alike. */
    private static function signed(int|float $v): int
    {
        if (\is_float($v) || $v > 0x7FFFFFFF) {
            return (int) ($v - 4294967296);
        }
        return $v;
    }
}
