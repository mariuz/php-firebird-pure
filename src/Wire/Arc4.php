<?php

declare(strict_types=1);

namespace FirebirdPure\Wire;

/**
 * RC4 in plain PHP, for Firebird's Arc4 wire encryption plugin (the only one a
 * Firebird 3 server offers). It is slow; ChaCha is used whenever the server has it.
 *
 * @internal
 */
final class Arc4 implements Cipher
{
    /** @var int[] */
    private array $s;
    private int $i = 0;
    private int $j = 0;

    public function __construct(string $key)
    {
        $s = range(0, 255);
        $j = 0;
        $n = \strlen($key);
        for ($i = 0; $i < 256; $i++) {
            $j = ($j + $s[$i] + \ord($key[$i % $n])) & 255;
            $t = $s[$i];
            $s[$i] = $s[$j];
            $s[$j] = $t;
        }
        $this->s = $s;
    }

    public function process(string $data): string
    {
        $s = $this->s;
        $i = $this->i;
        $j = $this->j;
        $ks = '';
        for ($n = \strlen($data); $n > 0; $n--) {
            $i = ($i + 1) & 255;
            $si = $s[$i];
            $j = ($j + $si) & 255;
            $sj = $s[$j];
            $s[$i] = $sj;
            $s[$j] = $si;
            $ks .= \chr($s[($si + $sj) & 255]);
        }
        $this->s = $s;
        $this->i = $i;
        $this->j = $j;
        return $data ^ $ks;
    }
}
