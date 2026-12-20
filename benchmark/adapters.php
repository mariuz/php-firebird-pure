<?php

/**
 * One adapter per API. Each does the same operations with the calls a program written for
 * that API would use. Every operation returns something the benchmark checks, so that all
 * drivers are known to have done the same work.
 */

declare(strict_types=1);

namespace FirebirdPure\Benchmark;

use FirebirdPure\Connection;
use FirebirdPure\Statement;

interface Adapter
{
    public function connect(): void;

    public function close(): void;

    /** Text describing the driver: name and version, client library if any */
    public function version(): string;

    public function begin(): void;

    public function commit(): void;

    /** Prepare, execute and fetch one row, $times times, a new statement every time. Returns the sum of the first column. */
    public function selectUnprepared(string $sql, int $times): int;

    /** Prepare once, then execute with one parameter and fetch one row, $times times. Returns the sum of the first column. */
    public function selectPrepared(string $sql, int $times): int;

    /** Fetch all rows one by one. Returns [row count, sum of the first column]. */
    public function fetchRows(string $sql): array;

    /** Fetch rows of (id, BLOB) and read every BLOB; returns the number of rows and the total length. */
    public function fetchNotes(string $sql): array;

    /** Insert the rows through one prepared statement. Returns the number of rows the driver reported. */
    public function insertRows(string $sql, array $rows): int;

    public function blobWrite(int $id, string $data): void;

    public function blobRead(int $id): string;
}

/** PDO: pdo_firebird (\PDO) or FirebirdPure\PDO */
final class PdoAdapter implements Adapter
{
    private ?\PDO $db = null;

    /** @param class-string<\PDO> $class */
    public function __construct(private string $class, private array $o)
    {
    }

    public function connect(): void
    {
        $this->db = new ($this->class)(
            "firebird:dbname={$this->o['host']}/{$this->o['port']}:{$this->o['database']};charset=UTF8",
            $this->o['user'],
            $this->o['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + ($this->o['options'] ?? [])
        );
    }

    public function close(): void
    {
        $this->db = null;
    }

    public function version(): string
    {
        if ($this->class === \PDO::class) {
            return 'pdo_firebird ' . phpversion('pdo_firebird') . ', client library ' . $this->db->getAttribute(\PDO::ATTR_CLIENT_VERSION);
        }
        return 'firebird-pure ' . \FirebirdPure\PDO::VERSION . ' (FirebirdPure\PDO)';
    }

    public function begin(): void
    {
        $this->db->beginTransaction();
    }

    public function commit(): void
    {
        $this->db->commit();
    }

    public function selectUnprepared(string $sql, int $times): int
    {
        $sum = 0;
        for ($i = 0; $i < $times; $i++) {
            $st = $this->db->query($sql);
            $sum += (int) $st->fetch(\PDO::FETCH_NUM)[0];
            $st->closeCursor();
        }
        return $sum;
    }

    public function selectPrepared(string $sql, int $times): int
    {
        $st = $this->db->prepare($sql);
        $sum = 0;
        for ($i = 0; $i < $times; $i++) {
            $st->execute([$i]);
            $sum += (int) $st->fetch(\PDO::FETCH_NUM)[0];
            $st->closeCursor();
        }
        return $sum;
    }

    public function fetchRows(string $sql): array
    {
        $st = $this->db->query($sql);
        $n = 0;
        $sum = 0;
        while ($row = $st->fetch(\PDO::FETCH_NUM)) {
            $n++;
            $sum += $row[0];
        }
        return [$n, $sum];
    }

    public function fetchNotes(string $sql): array
    {
        $st = $this->db->query($sql);
        $n = $len = 0;
        while ($row = $st->fetch(\PDO::FETCH_NUM)) {
            $n++;
            $len += \strlen(\is_resource($row[1]) ? stream_get_contents($row[1]) : $row[1]);
        }
        return [$n, $len];
    }

    public function insertRows(string $sql, array $rows): int
    {
        $st = $this->db->prepare($sql);
        $n = 0;
        foreach ($rows as $row) {
            $st->execute($row);
            $n += $st->rowCount();
        }
        return $n;
    }

    public function blobWrite(int $id, string $data): void
    {
        $st = $this->db->prepare('insert into bench_blob (id, data) values (?, ?)');
        $st->bindValue(1, $id, \PDO::PARAM_INT);
        $st->bindValue(2, $data, \PDO::PARAM_LOB);
        $st->execute();
    }

    public function blobRead(int $id): string
    {
        $st = $this->db->prepare('select data from bench_blob where id = ?');
        $st->execute([$id]);
        $data = $st->fetch(\PDO::FETCH_NUM)[0];
        $st->closeCursor();
        return \is_resource($data) ? stream_get_contents($data) : $data;
    }
}

/** ibase_* functions: php-firebird (the interbase extension) or the functions of firebird-pure */
final class IbaseAdapter implements Adapter
{
    /** @var mixed link */
    private $db = null;

    public function __construct(private array $o)
    {
    }

    public function connect(): void
    {
        if (isset($this->o['options'])) {
            \FirebirdPure\Ibase\Runtime::$connectionOptions = $this->o['options'];
        }
        $this->db = ibase_connect("{$this->o['host']}/{$this->o['port']}:{$this->o['database']}", $this->o['user'], $this->o['password'], 'UTF8');
        if ($this->db === false) {
            throw new \RuntimeException('ibase_connect: ' . ibase_errmsg());
        }
    }

    public function close(): void
    {
        ibase_close($this->db);
        $this->db = null;
    }

    public function version(): string
    {
        if (\extension_loaded('interbase')) {
            return 'php-firebird (interbase extension) ' . phpversion('interbase');
        }
        return 'firebird-pure ' . \FirebirdPure\Ibase\Runtime::VERSION . ' (ibase_* functions)';
    }

    public function begin(): void
    {
        // the default transaction of the link starts by itself
    }

    public function commit(): void
    {
        ibase_commit($this->db);
    }

    public function selectUnprepared(string $sql, int $times): int
    {
        $sum = 0;
        for ($i = 0; $i < $times; $i++) {
            $res = ibase_query($this->db, $sql);
            $sum += ibase_fetch_row($res)[0];
            ibase_free_result($res);
        }
        return $sum;
    }

    public function selectPrepared(string $sql, int $times): int
    {
        $q = ibase_prepare($this->db, $sql);
        $sum = 0;
        for ($i = 0; $i < $times; $i++) {
            $res = ibase_execute($q, $i);
            $sum += ibase_fetch_row($res)[0];
            ibase_free_result($res);
        }
        ibase_free_query($q);
        return $sum;
    }

    public function fetchRows(string $sql): array
    {
        $res = ibase_query($this->db, $sql);
        $n = 0;
        $sum = 0;
        while ($row = ibase_fetch_row($res)) {
            $n++;
            $sum += $row[0];
        }
        ibase_free_result($res);
        return [$n, $sum];
    }

    public function fetchNotes(string $sql): array
    {
        $res = ibase_query($this->db, $sql);
        $n = $len = 0;
        while ($row = ibase_fetch_row($res, IBASE_TEXT)) {
            $n++;
            $len += \strlen($row[1]);
        }
        ibase_free_result($res);
        return [$n, $len];
    }

    public function insertRows(string $sql, array $rows): int
    {
        $q = ibase_prepare($this->db, $sql);
        $n = 0;
        foreach ($rows as $row) {
            $r = ibase_execute($q, ...$row);
            if ($r === false) {
                throw new \RuntimeException('ibase_execute: ' . ibase_errmsg());
            }
            $n += \is_int($r) ? $r : 0;
        }
        ibase_free_query($q);
        return $n;
    }

    public function blobWrite(int $id, string $data): void
    {
        if (ibase_query($this->db, 'insert into bench_blob (id, data) values (?, ?)', $id, $data) === false) {
            throw new \RuntimeException('ibase_query: ' . ibase_errmsg());
        }
    }

    public function blobRead(int $id): string
    {
        $res = ibase_query($this->db, 'select data from bench_blob where id = ?', $id);
        $data = ibase_fetch_row($res, IBASE_TEXT)[0];
        ibase_free_result($res);
        return $data;
    }
}

/** FirebirdPure\Connection and Statement, without either wrapper */
final class CoreAdapter implements Adapter
{
    private ?Connection $c = null;
    private int $tr = 0;

    public function __construct(private array $o)
    {
    }

    public function connect(): void
    {
        $this->c = new Connection(($this->o['options'] ?? []) + $this->o + ['charset' => 'UTF8']);
    }

    public function close(): void
    {
        $this->c->close();
        $this->c = null;
    }

    public function version(): string
    {
        return 'firebird-pure ' . \FirebirdPure\PDO::VERSION . ' (FirebirdPure\Connection)';
    }

    public function begin(): void
    {
        $this->tr = $this->c->startTransaction();
    }

    public function commit(): void
    {
        $this->c->commit($this->tr);
    }

    public function selectUnprepared(string $sql, int $times): int
    {
        $sum = 0;
        for ($i = 0; $i < $times; $i++) {
            $st = $this->c->prepare($this->tr, $sql);
            $st->execute($this->tr);
            $sum += $st->fetch()[0];
            $st->free();
        }
        return $sum;
    }

    public function selectPrepared(string $sql, int $times): int
    {
        $st = $this->c->prepare($this->tr, $sql);
        $sum = 0;
        for ($i = 0; $i < $times; $i++) {
            $st->execute($this->tr, [$i]);
            $sum += $st->fetch()[0];
            $st->closeCursor();
        }
        $st->free();
        return $sum;
    }

    public function fetchRows(string $sql): array
    {
        $st = $this->c->prepare($this->tr, $sql);
        $st->execute($this->tr);
        $n = 0;
        $sum = 0;
        while (($row = $st->fetch()) !== null) {
            $n++;
            $sum += $row[0];
        }
        $st->free();
        return [$n, $sum];
    }

    public function fetchNotes(string $sql): array
    {
        $st = $this->c->prepare($this->tr, $sql);
        $st->execute($this->tr);
        $n = $len = 0;
        while (($row = $st->fetch()) !== null) {
            $n++;
            $len += \strlen($row[1]);
        }
        $st->free();
        return [$n, $len];
    }

    public function insertRows(string $sql, array $rows): int
    {
        $st = $this->c->prepare($this->tr, $sql);
        $n = 0;
        foreach ($rows as $row) {
            $st->execute($this->tr, $row, true);
            $n += $st->affectedRows();
        }
        $st->free();
        return $n;
    }

    public function blobWrite(int $id, string $data): void
    {
        $st = $this->c->prepare($this->tr, 'insert into bench_blob (id, data) values (?, ?)');
        $st->execute($this->tr, [$id, $data]);
        $st->free();
    }

    public function blobRead(int $id): string
    {
        $st = $this->c->prepare($this->tr, 'select data from bench_blob where id = ?');
        $st->execute($this->tr, [$id]);
        $data = $st->fetch()[0];
        $st->free();
        return $data;
    }
}
