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

    public function __construct(public Connection $conn, public string $key)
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

    public function close(): void
    {
        try {
            $this->endAll();
        } finally {
            $this->conn->close();
        }
    }
}
