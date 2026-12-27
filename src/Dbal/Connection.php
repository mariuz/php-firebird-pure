<?php

declare(strict_types=1);

namespace FirebirdPure\Dbal;

use Doctrine\DBAL\Driver\Connection as ConnectionInterface;
use Doctrine\DBAL\Driver\Exception\IdentityColumnsNotSupported;
use Doctrine\DBAL\SQL\Parser;
use FirebirdPure\Connection as Low;
use FirebirdPure\FirebirdException;
use FirebirdPure\Statement as LowStatement;

/**
 * A connection of the DBAL driver. Outside beginTransaction() each statement is committed when it has run, with
 * COMMIT RETAINING, so that open results can still be read, as pdo_firebird does in auto-commit mode.
 */
final class Connection implements ConnectionInterface
{
    private int $tr = 0;
    private bool $manual = false;
    private ?Parser $parser = null;

    public function __construct(private readonly Low $conn)
    {
    }

    /** @internal the transaction statements run in, started when needed: READ COMMITTED, RECORD_VERSION, WAIT */
    public function tr(): int
    {
        if ($this->tr === 0) {
            $this->tr = $this->conn->startTransaction(\chr(Low::TPB_VERSION3) . \chr(Low::TPB_WRITE)
                . \chr(Low::TPB_READ_COMMITTED) . \chr(Low::TPB_REC_VERSION) . \chr(Low::TPB_WAIT));
        }
        return $this->tr;
    }

    /** @internal called after each statement has run */
    public function afterExecute(): void
    {
        if (!$this->manual && $this->tr !== 0) {
            $this->conn->commitRetaining($this->tr);
        }
    }

    public function prepare(string $sql): Statement
    {
        // named parameters become question marks; Firebird knows only those
        $visitor = new ParameterVisitor();
        ($this->parser ??= new Parser(false))->parse($sql, $visitor);
        try {
            return new Statement($this, $this->conn->prepare($this->tr(), $visitor->sql()), $visitor->names);
        } catch (FirebirdException $e) {
            throw Exception::from($e);
        }
    }

    public function query(string $sql): Result
    {
        return $this->prepare($sql)->execute();
    }

    public function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public function exec(string $sql): int|string
    {
        try {
            $tr = $this->tr();
            $st = $this->conn->prepare($tr, $sql);
            try {
                $dml = \in_array($st->type, [LowStatement::TYPE_INSERT, LowStatement::TYPE_UPDATE, LowStatement::TYPE_DELETE], true);
                $st->execute($tr, [], $dml);
                $count = $dml ? $st->affectedRows() : 0;
            } finally {
                $st->free();
            }
            $this->afterExecute();
            return $count;
        } catch (FirebirdException $e) {
            throw Exception::from($e);
        }
    }

    /** Firebird has no such function; use INSERT ... RETURNING. */
    public function lastInsertId(): int|string
    {
        throw IdentityColumnsNotSupported::new();
    }

    public function beginTransaction(): void
    {
        try {
            if ($this->tr !== 0) {
                $tr = $this->tr;
                $this->tr = 0;
                $this->conn->commit($tr);
            }
            $this->manual = true;
            $this->tr();
        } catch (FirebirdException $e) {
            $this->manual = false;
            throw Exception::from($e);
        }
    }

    public function commit(): void
    {
        $this->end(true);
    }

    public function rollBack(): void
    {
        $this->end(false);
    }

    private function end(bool $commit): void
    {
        $tr = $this->tr;
        $this->tr = 0;
        $this->manual = false;
        try {
            if ($tr !== 0) {
                $commit ? $this->conn->commit($tr) : $this->conn->rollback($tr);
            }
        } catch (FirebirdException $e) {
            throw Exception::from($e);
        }
    }

    public function getServerVersion(): string
    {
        try {
            return $this->conn->serverVersion();
        } catch (FirebirdException $e) {
            throw Exception::from($e);
        }
    }

    public function getNativeConnection(): Low
    {
        return $this->conn;
    }
}
