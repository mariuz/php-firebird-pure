<?php

declare(strict_types=1);

namespace FirebirdPure\Wire;

/**
 * ChaCha20 key stream for Firebird's ChaCha and ChaCha64 wire encryption plugins,
 * computed by OpenSSL. PHP has no streaming cipher API, so every call restarts the
 * cipher at the right 64-byte block and throws away the bytes already used.
 *
 * @internal
 */
final class ChaCha implements Cipher
{
    private string $key;
    private string $nonce;
    private bool $wide;
    private int $start;
    /** 64-byte blocks used up so far, and bytes used of the next one */
    private int $block = 0;
    private int $skip = 0;

    /**
     * @param string $key   32 bytes
     * @param string $nonce 8 bytes (ChaCha64: 64-bit block counter), 12 bytes, or 16 bytes
     *                      (ChaCha: 12-byte nonce followed by a big-endian start counter)
     */
    public function __construct(string $key, string $nonce)
    {
        if (!\function_exists('openssl_encrypt')) {
            throw new \RuntimeException('Wire encryption needs the openssl extension');
        }
        $this->key = $key;
        $this->start = 0;
        if (\strlen($nonce) === 8) {
            $this->wide = true;
            $this->nonce = $nonce;
        } elseif (\strlen($nonce) === 12 || \strlen($nonce) === 16) {
            $this->wide = false;
            $this->nonce = substr($nonce, 0, 12);
            if (\strlen($nonce) === 16) {
                $this->start = unpack('N', $nonce, 12)[1];
            }
        } else {
            throw new \RuntimeException('Unexpected ChaCha nonce length ' . \strlen($nonce));
        }
    }

    public function process(string $data): string
    {
        if ($data === '') {
            return '';
        }
        $block = $this->block;
        $skip = $this->skip;
        // counted in blocks, not bytes, so that 32-bit PHP gets as far as 2^31 blocks (128 GiB)
        $this->block += intdiv($skip + \strlen($data), 64);
        $this->skip = ($skip + \strlen($data)) % 64;
        $iv = ($this->wide ? pack('V2', $block, $block >> 31 >> 1) : self::addU32($this->start, $block)) . $this->nonce;
        if ($skip === 0) {
            return openssl_encrypt($data, 'chacha20', $this->key, OPENSSL_RAW_DATA, $iv);
        }
        return substr(
            openssl_encrypt(str_repeat("\0", $skip) . $data, 'chacha20', $this->key, OPENSSL_RAW_DATA, $iv),
            $skip
        );
    }

    /** $a + $b modulo 2^32, as 4 little-endian bytes, without going past 32 bits (32-bit PHP) */
    private static function addU32(int $a, int $b): string
    {
        $lo = ($a & 0xFFFF) + ($b & 0xFFFF);
        $hi = (($a >> 16) & 0xFFFF) + (($b >> 16) & 0xFFFF) + ($lo >> 16);
        return pack('v2', $lo & 0xFFFF, $hi & 0xFFFF);
    }
}
