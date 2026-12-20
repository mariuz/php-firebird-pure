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
    /** bytes processed so far */
    private int $offset = 0;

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
        $block = intdiv($this->offset, 64);
        $skip = $this->offset % 64;
        $this->offset += \strlen($data);
        $iv = $this->wide
            ? pack('P', $block) . $this->nonce
            : pack('V', ($this->start + $block) & 0xFFFFFFFF) . $this->nonce;
        if ($skip === 0) {
            return openssl_encrypt($data, 'chacha20', $this->key, OPENSSL_RAW_DATA, $iv);
        }
        return substr(
            openssl_encrypt(str_repeat("\0", $skip) . $data, 'chacha20', $this->key, OPENSSL_RAW_DATA, $iv),
            $skip
        );
    }
}
