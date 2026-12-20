<?php

declare(strict_types=1);

namespace FirebirdPure\Ibase;

/** What ibase_blob_create() and ibase_blob_open() return. */
final class Blob
{
    public string $buffer = '';
    public bool $eof = false;

    /** @param int $handle -1 once closed */
    public function __construct(public Trans $trans, public int $handle, public string $id, public bool $writing)
    {
    }
}
