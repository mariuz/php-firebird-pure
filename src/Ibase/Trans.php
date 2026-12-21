<?php

declare(strict_types=1);

namespace FirebirdPure\Ibase;

use FirebirdPure\DistributedTransaction;
use FirebirdPure\Statement;

/** What ibase_trans() returns; also the default transaction of a link. */
final class Trans
{
    /** Rows changed by the last statement run in this transaction */
    public int $affected = 0;
    /** @var \WeakMap<Statement,bool> statements with a cursor open in this transaction */
    public \WeakMap $cursors;

    /** @var array<int,Trans> for a transaction over several links: its part on each link, by spl_object_id() of the link */
    public array $members = [];
    /** For a transaction over several links: what commits it in two phases */
    public ?DistributedTransaction $dtc = null;

    /** @param int $handle 0 once the transaction has ended */
    public function __construct(public Link $link, public int $handle, public bool $isDefault)
    {
        $this->cursors = new \WeakMap();
    }

    /** Forget the transaction; the caller commits or rolls back the handle. */
    public function finish(): void
    {
        foreach ($this->cursors as $st => $_) {
            $st->cursorGone();
        }
        $this->cursors = new \WeakMap();
        $this->handle = 0;
        if ($this->isDefault) {
            $this->link->default = null;
        } else {
            unset($this->link->trans[spl_object_id($this)]);
        }
    }
}
