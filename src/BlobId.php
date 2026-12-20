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

    /** The content, when the server sent it along with the row (protocol 19, BLOBs up to 64 KB); otherwise null */
    public ?string $data;

    public function __construct(string $id, ?string $data = null)
    {
        if (\strlen($id) !== 8) {
            throw new \InvalidArgumentException('A BLOB id has 8 bytes');
        }
        $this->id = $id;
        $this->data = $data;
    }

    /**
     * The form php-firebird uses: "0x" and 16 hex digits. It prints the id as the 64-bit number an
     * x86 client holds in memory, so the low half of the id comes first.
     */
    public function __toString(): string
    {
        $p = unpack('Nhigh/Nlow', $this->id);
        return sprintf('0x%08x%08x', $p['low'], $p['high']);
    }

    public static function fromString(string $s): self
    {
        if (!preg_match('/^0x([0-9a-fA-F]{8})([0-9a-fA-F]{8})$/', $s, $m)) {
            throw new \InvalidArgumentException('String is not a BLOB ID');
        }
        return new self(hex2bin($m[2] . $m[1]));
    }
}
