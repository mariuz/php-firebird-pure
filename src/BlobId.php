<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * The 8-byte identifier of a BLOB. It is valid in the transaction that produced it.
 */
final class BlobId
{
    /** @var string 8 raw bytes */
    public string $id;

    public function __construct(string $id)
    {
        if (\strlen($id) !== 8) {
            throw new \InvalidArgumentException('A BLOB id has 8 bytes');
        }
        $this->id = $id;
    }

    /** The form php-firebird uses: "0x" and 16 hex digits. */
    public function __toString(): string
    {
        $p = unpack('Nhigh/Nlow', $this->id);
        return sprintf('0x%08x%08x', $p['high'], $p['low']);
    }

    public static function fromString(string $s): self
    {
        if (!preg_match('/^0x([0-9a-fA-F]{16})$/', $s, $m)) {
            throw new \InvalidArgumentException('String is not a BLOB ID');
        }
        return new self(hex2bin($m[1]));
    }
}
