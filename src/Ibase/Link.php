<?php

declare(strict_types=1);

namespace FirebirdPure\Ibase;

use FirebirdPure\Connection;

/** What ibase_connect() returns. */
final class Link
{
    /** The default transaction, started when first needed */
    public ?Trans $default = null;
    /** @var array<int,Trans> transactions started with ibase_trans() */
    public array $trans = [];
    /** Set by close(): a persistent connection stays open, but the link is gone */
    public bool $closed = false;

    /** @param bool $persistent whether the connection is kept in FirebirdPure\Pool when the link is closed */
    public function __construct(public Connection $conn, public string $key, public bool $persistent = false)
    {
    }

    /** Commit the default transaction and roll back the others, like the extension does when a link is closed. */
    public function endAll(): void
    {
        if (!$this->conn->isOpen()) {
            return;
        }
        if ($this->default !== null) {
            $h = $this->default->handle;
            $this->default->finish();
            $this->conn->commit($h);
        }
        foreach ($this->trans as $tr) {
            $h = $tr->handle;
            $tr->finish();
            $this->conn->rollback($h);
        }
    }

    /** Whether the link can still be used. */
    public function isOpen(): bool
    {
        return !$this->closed && $this->conn->isOpen();
    }

    /** End the transactions and close the connection; a persistent one is kept open for the next link. */
    public function close(): void
    {
        $this->closed = true;
        try {
            $this->endAll();
        } finally {
            if (!$this->persistent) {
                $this->conn->close();
            }
        }
    }
}
