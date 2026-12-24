<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\BlobId;
use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\Statement;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

final class StatementTest extends TestCase
{
    private static string $db;
    private Connection $c;
    private int $tr;

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('stmt');
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        // Firebird 2.5 has no BOOLEAN
        $c->executeImmediate($tr, 'create table t (id integer not null primary key, s varchar(50), c char(5), n numeric(18,4),
            d double precision, ts timestamp, dt date, tm time, b ' . (Server::major() >= 3 ? 'boolean' : 'smallint') . ', bl blob sub_type text, bb blob, sm smallint,
            bi bigint, f float, o varchar(8) character set octets)');
        $c->executeImmediate($tr, 'create table n (i integer, v varchar(30))');
        $c->commit($tr);
        $c->close();
    }

    public static function tearDownAfterClass(): void
    {
        Server::dropDatabase(self::$db);
    }

    protected function setUp(): void
    {
        $this->c = new Connection(Server::options(self::$db));
        $this->tr = $this->c->startTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->c->isOpen()) {
            $this->c->rollback($this->tr);
            $this->c->close();
        }
    }

    private function one(string $sql, array $params = []): ?array
    {
        $st = $this->c->prepare($this->tr, $sql);
        $st->execute($this->tr, $params);
        $row = $st->fetch();
        $st->free();
        return $row;
    }

    public function testTypesRoundTrip(): void
    {
        $bin = random_bytes(100000);
        // 32-bit PHP: a BIGINT comes back as a string, and is bound as one to keep all its digits
        $big = PHP_INT_SIZE === 8 ? 9007199254740993 : '9007199254740993';
        $ins = $this->c->prepare($this->tr, 'insert into t values (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        self::assertSame(Statement::TYPE_INSERT, $ins->type);
        self::assertCount(15, $ins->params);
        self::assertSame('NUMERIC', $ins->params[3]->typeName());
        $ins->execute($this->tr, [1, 'héllo wörld ☃', 'ab', '1234.5678', 3.25, '2026-12-20 18:45:01.1234', '2026-12-20', '18:45:01',
            true, 'text blob ☃', $bin, -5, $big, 1.5, "\x00\xff\x80\x01"], true);
        self::assertSame(1, $ins->affectedRows());
        $ins->execute($this->tr, array_merge([2], array_fill(0, 14, null)));
        $ins->execute($this->tr, [3, '', 'x', '-0.0001', -1e300, new \DateTimeImmutable('1999-12-31 23:59:59'),
            new \DateTimeImmutable('1600-01-01'), '00:00:00', false, '', '', 32767, PHP_INT_MIN, 2.5, '']);

        $sel = $this->c->prepare($this->tr, 'select * from t order by id');
        self::assertSame(Statement::TYPE_SELECT, $sel->type);
        [$yes, $no] = Server::major() >= 3 ? [true, false] : [1, 0];
        self::assertSame(['ID', 'S', 'C', 'N'], array_map(static fn ($c) => $c->name, \array_slice($sel->columns, 0, 4)));
        $sel->execute($this->tr);
        $row = $sel->fetch();
        self::assertSame(md5($bin), md5($row[10]));
        $row[10] = null;
        self::assertSame([1, 'héllo wörld ☃', 'ab   ', '1234.5678', 3.25, '2026-12-20 18:45:01', '2026-12-20', '18:45:01',
            $yes, 'text blob ☃', null, -5, $big, 1.5, "\x00\xff\x80\x01"], $row);
        self::assertSame(array_merge([2], array_fill(0, 14, null)), $sel->fetch());
        self::assertSame([3, '', 'x    ', '-0.0001', -1e300, '1999-12-31 23:59:59', '1600-01-01', '00:00:00',
            $no, '', '', 32767, Server::int64(PHP_INT_MIN), 2.5, ''], $sel->fetch());
        self::assertNull($sel->fetch());
        self::assertNull($sel->fetch());
    }

    public function testBlobIdsAndStreams(): void
    {
        $data = str_repeat('0123456789abcdef', 70000); // 1.12 MB, many segments
        $id = $this->c->writeBlob($this->tr, $data);
        self::assertSame(8, \strlen($id));
        self::assertSame(md5($data), md5($this->c->readBlob($this->tr, $id)));

        $h = $this->c->openBlob($this->tr, $id);
        $info = $this->c->blobInfo($h);
        self::assertSame(\strlen($data), $info['length']);
        $got = '';
        $eof = false;
        while (!$eof) {
            $got .= $this->c->getBlob($h, 30000, $eof);
        }
        $this->c->closeBlob($h);
        self::assertSame(md5($data), md5($got));

        // a BlobId as a parameter is used as it is; with fetchBlobs off the id comes back
        $st = $this->c->prepare($this->tr, 'update or insert into t (id, bb) values (50, ?) matching (id)');
        $st->execute($this->tr, [new BlobId($id)]);
        $sel = $this->c->prepare($this->tr, 'select bb from t where id = 50');
        $sel->fetchBlobs = false;
        $sel->execute($this->tr);
        $row = $sel->fetch();
        self::assertInstanceOf(BlobId::class, $row[0]);
        self::assertSame(md5($data), md5($this->c->readBlob($this->tr, $row[0]->id)));
    }

    public function testParametersAndExpressions(): void
    {
        self::assertSame([Server::int64(1), 'x'], $this->one('select count(*), cast(? as varchar(10)) from rdb$database where 1 = ?', ['x', 1]));
        self::assertSame([7], $this->one('select cast(? as integer) from rdb$database', ['7']));
        self::assertSame(['2.50'], $this->one('select cast(? as numeric(9,2)) from rdb$database', [2.5]));
        self::assertSame([null], $this->one('select cast(? as integer) from rdb$database', [null]));
        self::assertSame(['ab☃'], $this->one("select 'ab' || cast(? as varchar(5) character set utf8) from rdb\$database", ['☃']));
    }

    public function testReturningAndExecuteBlock(): void
    {
        $st = $this->c->prepare($this->tr, 'insert into t (id, s) values (?, ?) returning id, s');
        $st->execute($this->tr, [10, 'ret']);
        self::assertSame([10, 'ret'], $st->fetch());
        self::assertNull($st->fetch());
        $st = $this->c->prepare($this->tr, 'execute block returns (a integer) as begin a = 1; suspend; a = 2; suspend; end');
        $st->execute($this->tr);
        self::assertSame([[1], [2]], $st->fetchAll());
    }

    public function testErrors(): void
    {
        try {
            $this->c->prepare($this->tr, 'select * from nosuchtable');
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame(['42S02', -204], [$e->sqlState, $e->sqlCode]);
            self::assertStringContainsString('NOSUCHTABLE', $e->getMessage());
        }
        $ins = $this->c->prepare($this->tr, 'insert into t (id) values (?)');
        $ins->execute($this->tr, [77]);
        try {
            $ins->execute($this->tr, [77]);
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame(['23000', -803], [$e->sqlState, $e->sqlCode]);
        }
        try {
            $ins->execute($this->tr, []);
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame('07002', $e->sqlState);
        }
        // the connection is still usable
        self::assertSame([1], $this->one('select 1 from rdb$database'));
    }

    public function testManyRowsAndPreparedReuse(): void
    {
        $ins = $this->c->prepare($this->tr, 'insert into n values (?, ?)');
        for ($i = 0; $i < 5000; $i++) {
            $ins->execute($this->tr, [$i, "row $i é"]);
        }
        $sel = $this->c->prepare($this->tr, 'select i, v from n order by i');
        $sel->execute($this->tr);
        $rows = $sel->fetchAll();
        self::assertCount(5000, $rows);
        self::assertSame([4999, 'row 4999 é'], $rows[4999]);
        // run again, leaving the first cursor half read
        $sel->execute($this->tr);
        self::assertSame([0, 'row 0 é'], $sel->fetch());
        $sel->execute($this->tr);
        self::assertCount(5000, $sel->fetchAll());
        $one = $this->c->prepare($this->tr, 'select v from n where i = ?');
        foreach ([3, 4000, 17] as $i) {
            $one->execute($this->tr, [$i]);
            self::assertSame([["row $i é"]], $one->fetchAll());
        }
    }

    public function testTransactions(): void
    {
        $c2 = new Connection(Server::options(self::$db));
        $tr = $this->c->startTransaction();
        $this->c->executeImmediate($tr, "insert into n values (-1, 'tx')");
        $read = static function () use ($c2): int {
            $t = $c2->startTransaction();
            $st = $c2->prepare($t, 'select count(*) from n where i = -1');
            $st->execute($t);
            $n = $st->fetch()[0];
            $st->free();
            $c2->commit($t);
            return (int) $n;
        };
        self::assertSame(0, $read());
        $this->c->commitRetaining($tr);
        self::assertSame(1, $read());
        $this->c->executeImmediate($tr, 'delete from n where i = -1');
        $this->c->rollbackRetaining($tr);
        self::assertSame(1, $read());
        $this->c->executeImmediate($tr, 'delete from n where i = -1');
        $this->c->commit($tr);
        self::assertSame(0, $read());
        $c2->close();
    }

    public function testFirebird4Types(): void
    {
        if (Server::major() < 4) {
            self::markTestSkipped('Needs Firebird 4 or later');
        }
        $row = $this->one("select cast('170141183460469231731687303715884105727' as int128), cast('-1.5' as numeric(38,4)),
            cast('1.5E100' as decfloat(34)), cast('2026-12-20 18:45:01 Europe/Bucharest' as timestamp with time zone),
            cast('18:45:01 +02:00' as time with time zone) from rdb\$database");
        self::assertSame(['170141183460469231731687303715884105727', '-1.5000', '1.5E+100',
            '2026-12-20 18:45:01 Europe/Bucharest', '18:45:01 +02:00'], $row);
        self::assertSame(
            ['-170141183460469231731687303715884105728', '0.0001'],
            $this->one('select cast(? as int128), cast(? as numeric(38,4)) from rdb$database', ['-170141183460469231731687303715884105728', '0.0001'])
        );
    }

    /** Firebird 6 converts a text BLOB only when its character set is in the message description. */
    public function testTextBlobCharacterSets(): void
    {
        $this->c->executeImmediate($this->tr, 'create table cs (u blob sub_type text character set utf8,
            w blob sub_type text character set win1252, b blob)');
        $this->c->commit($this->tr);
        $this->tr = $this->c->startTransaction();
        $utf8 = 'é€';
        foreach (['UTF8' => $utf8, 'WIN1252' => "\xe9\x80"] as $charset => $text) {
            $c = new Connection(Server::options(self::$db, ['charset' => $charset]));
            $tr = $c->startTransaction();
            $st = $c->prepare($tr, 'insert into cs values (?, ?, ?)');
            $st->execute($tr, [$text, $text, $text]);
            $st->execute($tr, [new BlobId($c->writeBlob($tr, $text)), null, new BlobId($c->writeBlob($tr, $text))]);
            $st = $c->prepare($tr, 'select u, w, b from cs');
            $st->execute($tr);
            $this->assertSame([[$text, $text, $text], [$text, null, $text]], $st->fetchAll(), $charset);
            $st = $c->prepare($tr, 'select cast(u as varchar(10) character set octets), cast(w as varchar(10) character set octets)
                from cs where w is not null');
            $st->execute($tr);
            $this->assertSame([[$utf8, "\xe9\x80"]], $st->fetchAll(), $charset);     // as stored
            $st->free();
            $c->rollback($tr);
            $c->close();
        }
    }
}
