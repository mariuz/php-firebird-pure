<?php

declare(strict_types=1);

namespace FirebirdPure\Wire;

/**
 * The few big-integer operations SRP needs, on top of ext-gmp or ext-bcmath.
 * Values are opaque: GMP objects with gmp, decimal strings with bcmath.
 *
 * @internal
 */
final class BigInt
{
    private static ?bool $gmp = null;

    public static function backend(): string
    {
        if (self::$gmp === null) {
            $forced = getenv('FBPURE_BIGINT');
            if ($forced === 'bcmath' && extension_loaded('bcmath')) {
                self::$gmp = false;
            } elseif (extension_loaded('gmp')) {
                self::$gmp = true;
            } elseif (extension_loaded('bcmath')) {
                self::$gmp = false;
            } else {
                throw new \RuntimeException('firebird-pure needs the gmp or the bcmath extension for SRP authentication');
            }
        }
        return self::$gmp ? 'gmp' : 'bcmath';
    }

    /** @return \GMP|string */
    public static function fromBytes(string $bytes)
    {
        if (self::backend() === 'gmp') {
            return $bytes === '' ? gmp_init(0) : gmp_import($bytes, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);
        }
        $n = '0';
        // 3 bytes at a time
        foreach (str_split($bytes === '' ? "\0" : $bytes, 3) as $chunk) {
            $v = 0;
            $len = strlen($chunk);
            for ($i = 0; $i < $len; $i++) {
                $v = ($v << 8) | ord($chunk[$i]);
            }
            $n = bcadd(bcmul($n, (string) (1 << (8 * $len)), 0), (string) $v, 0);
        }
        return $n;
    }

    /** Big-endian bytes without leading zero bytes (zero gives ''). */
    public static function toBytes($n): string
    {
        if (self::backend() === 'gmp') {
            return gmp_sign($n) === 0 ? '' : gmp_export($n, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);
        }
        $out = '';
        while (bccomp($n, '0', 0) > 0) {
            $rem = (int) bcmod($n, '16777216', 0);
            $n = bcdiv($n, '16777216', 0);
            $out = chr(($rem >> 16) & 255) . chr(($rem >> 8) & 255) . chr($rem & 255) . $out;
        }
        return ltrim($out, "\0");
    }

    public static function fromHex(string $hex)
    {
        if (strlen($hex) % 2) {
            $hex = '0' . $hex;
        }
        return self::fromBytes((string) hex2bin($hex));
    }

    public static function powm($base, $exp, $mod)
    {
        return self::backend() === 'gmp' ? gmp_powm($base, $exp, $mod) : bcpowmod($base, $exp, $mod, 0);
    }

    public static function mulmod($a, $b, $mod)
    {
        return self::backend() === 'gmp' ? gmp_mod(gmp_mul($a, $b), $mod) : bcmod(bcmul($a, $b, 0), $mod, 0);
    }

    public static function addmod($a, $b, $mod)
    {
        return self::backend() === 'gmp' ? gmp_mod(gmp_add($a, $b), $mod) : bcmod(bcadd($a, $b, 0), $mod, 0);
    }

    /** (a - b) mod m, always non-negative. */
    public static function submod($a, $b, $mod)
    {
        if (self::backend() === 'gmp') {
            return gmp_mod(gmp_sub($a, $b), $mod);
        }
        $r = bcmod(bcsub($a, $b, 0), $mod, 0);
        return bccomp($r, '0', 0) < 0 ? bcadd($r, $mod, 0) : $r;
    }
}
