<?php

declare(strict_types=1);

namespace FirebirdPure\Ibase;

use FirebirdPure\Statement;

/** What ibase_query() and ibase_execute() return for statements that produce rows. */
final class Result
{
    /** @var array<int,string>|null per-column conversions, worked out at the first fetch */
    public ?array $convert = null;
    /** @var string[]|null keys for ibase_fetch_assoc() */
    public ?array $names = null;

    /** @param bool $owned the statement belongs to this result (ibase_query) and is freed with it */
    public function __construct(public ?Statement $st, public Trans $trans, public bool $owned)
    {
    }

    public function free(): void
    {
        if ($this->st !== null) {
            if ($this->owned) {
                $this->st->free();
            } else {
                $this->st->closeCursor();
            }
            $this->st = null;
        }
    }

    public function __destruct()
    {
        if ($this->owned && $this->st !== null) {
            $this->st->free();
        }
    }
}
