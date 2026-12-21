<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * One transaction over several connections, committed in two phases, like isc_start_multiple() of fbclient:
 *
 *     $t = new DistributedTransaction([$c1, $c2]);
 *     $c1->prepare($t->handle($c1), 'insert into a ...')->execute($t->handle($c1));
 *     $c2->prepare($t->handle($c2), 'insert into b ...')->execute($t->handle($c2));
 *     $t->commit();
 *
 * commit() first prepares every part (the first phase), then commits them one after the other. Once all
 * parts are prepared, each server has promised to commit its part. If the client is lost between the two
 * phases, the parts not yet committed stay "in limbo": see Connection::limboTransactions(),
 * Connection::reconnectTransaction() and Service::recoverLimbo(). With the prepare, each part stores a
 * description of the whole transaction (the client's host name, and each part's database and transaction
 * id), in the format of fbclient, which gfix and Service::recoverLimbo() read to finish the other parts.
 */
final class DistributedTransaction
{
    // transaction description record (TDR) of gfix
    private const TDR_VERSION = 1;
    private const TDR_HOST_SITE = 1;
    private const TDR_DATABASE_PATH = 2;
    private const TDR_TRANSACTION_ID = 3;

    /** @var array<int,array{0:Connection,1:int}> the parts not ended yet, by position */
    private array $parts = [];
    private bool $prepared = false;

    /**
     * Start a transaction on each connection.
     *
     * @param list<Connection|array{0:Connection,1:string}> $connections a connection, or a connection and the
     *        transaction parameter buffer for its part
     * @param string|null $tpb the parameter buffer of the parts given without one; null: as Connection::startTransaction()
     */
    public function __construct(array $connections, ?string $tpb = null)
    {
        if (!$connections) {
            throw new \InvalidArgumentException('No connection given');
        }
        $seen = [];
        foreach ($connections as $item) {
            [$c, $partTpb] = \is_array($item) ? [$item[0], $item[1]] : [$item, $tpb];
            if (!$c instanceof Connection) {
                throw new \InvalidArgumentException('Expected a Connection, or a Connection and a parameter buffer');
            }
            if (isset($seen[spl_object_id($c)])) {
                throw new \InvalidArgumentException('A connection is given twice');
            }
            $seen[spl_object_id($c)] = true;
        }
        try {
            foreach ($connections as $item) {
                [$c, $partTpb] = \is_array($item) ? [$item[0], $item[1]] : [$item, $tpb];
                $this->parts[] = [$c, $c->startTransaction($partTpb)];
            }
        } catch (\Throwable $e) {
            foreach ($this->parts as [$c, $h]) {
                try {
                    $c->rollback($h);
                } catch (\Throwable) {
                }
            }
            $this->parts = [];
            throw $e;
        }
    }

    /** The handle of the part on $c, to pass to prepare(), execute() and the like of that connection. */
    public function handle(Connection $c): int
    {
        foreach ($this->parts as [$pc, $h]) {
            if ($pc === $c) {
                return $h;
            }
        }
        throw new \InvalidArgumentException('The connection takes no part in this transaction, or its part has ended');
    }

    /** @return list<Connection> the connections whose part has not ended */
    public function connections(): array
    {
        return array_values(array_map(static fn (array $p): Connection => $p[0], $this->parts));
    }

    /** False once committed or rolled back. */
    public function isActive(): bool
    {
        return $this->parts !== [];
    }

    /** True after prepare(), and after a commit() that failed in its second phase. */
    public function isPrepared(): bool
    {
        return $this->prepared;
    }

    /**
     * The first phase: prepare every part. Afterwards the transaction can only be committed or rolled back.
     *
     * @param string|null $message stored with each part in RDB$TRANSACTIONS; null: the description that
     *        gfix understands (see the class comment)
     */
    public function prepare(?string $message = null): void
    {
        if ($this->prepared) {
            return;
        }
        $message ??= $this->description();
        foreach ($this->parts as [$c, $h]) {
            $c->prepareTransaction($h, $message);
        }
        $this->prepared = true;
    }

    /**
     * Commit: prepare all parts, unless there is only one, then commit them in order. If a commit fails, the
     * parts committed before it are gone from this object, and rollback() or another commit() deal with the rest.
     */
    public function commit(): void
    {
        if (\count($this->parts) > 1) {
            $this->prepare();
        }
        foreach ($this->parts as $i => [$c, $h]) {
            $c->commit($h);
            unset($this->parts[$i]);
        }
        $this->prepared = false;
    }

    /** Roll back every part, prepared or not. */
    public function rollback(): void
    {
        foreach ($this->parts as $i => [$c, $h]) {
            $c->rollback($h);
            unset($this->parts[$i]);
        }
        $this->prepared = false;
    }

    /** Commit each part and keep it open, as fbclient does: in one phase. */
    public function commitRetaining(): void
    {
        foreach ($this->parts as [$c, $h]) {
            $c->commitRetaining($h);
        }
    }

    /** Roll back each part and keep it open. */
    public function rollbackRetaining(): void
    {
        foreach ($this->parts as [$c, $h]) {
            $c->rollbackRetaining($h);
        }
    }

    /**
     * The transaction description record that fbclient stores with each part: the client's host name, and for
     * each part the database as the client named it (Connection::$name) and the transaction id.
     */
    public function description(): string
    {
        $host = substr((string) gethostname(), 0, 63);
        $tdr = \chr(self::TDR_VERSION) . \chr(self::TDR_HOST_SITE) . \chr(\strlen($host)) . $host;
        foreach ($this->parts as [$c, $h]) {
            $path = substr($c->name, 0, 255);
            $id = self::intBytes($c->transactionId($h));
            $tdr .= \chr(self::TDR_DATABASE_PATH) . \chr(\strlen($path)) . $path
                . \chr(self::TDR_TRANSACTION_ID) . \chr(\strlen($id)) . $id;
        }
        return $tdr;
    }

    /** A transaction id as isc_info_tra_id gives it: 4 bytes, or 8 for a larger one, little-endian. */
    private static function intBytes(int $id): string
    {
        return $id > 0x7FFFFFFF ? pack('P', $id) : pack('V', $id);
    }
}
