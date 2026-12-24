<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\BatchException;
use FirebirdPure\BatchResult;
use FirebirdPure\BlobId;
use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

final class BatchTest extends TestCase
{
    private static string $db;
    private Connection $c;
    private int $tr;

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('batch');
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        $c->executeImmediate($tr, 'create table t (id integer not null primary key, v varchar(20))');
        if (Server::major() >= 4) {
            foreach (['a', 'b'] as $x) {
                $c->executeImmediate($tr, "create table types_$x (id integer, sm smallint, bi bigint, n numeric(9,2), n18 numeric(18,4),
                    i128 int128, n38 numeric(38,5), f float, d double precision, df decfloat(34), df16 decfloat(16), b boolean,
                    dt date, tm time, ts timestamp, tz timestamp with time zone, ttz time with time zone,
                    c char(5), v varchar(30), w varchar(10) character set win1252, o varchar(8) character set octets,
                    co char(4) character set octets, bt blob sub_type text, bb blob, bw blob sub_type text character set win1252)");
            }
        }
        $c->executeImmediate($tr, 'create table bl (id integer, x blob, s blob sub_type text)');
        $c->executeImmediate($tr, 'create procedure add_t (i integer, v varchar(20)) as begin insert into t values (:i, :v); end');
        $c->executeImmediate($tr, 'create procedure ret_t (i integer) returns (o integer) as begin o = i * 2; end');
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
        if (Server::major() < 4 && $this->name() !== 'testNeedsFirebird4') {
            $this->markTestSkipped('Batches need Firebird 4');
        }
    }

    protected function tearDown(): void
    {
        if ($this->c->isOpen()) {
            $this->c->rollback($this->tr);
            $this->c->close();
        }
    }

    private function all(string $sql, ?Connection $c = null, ?int $tr = null): array
    {
        $c ??= $this->c;
        $tr ??= $this->tr;
        $st = $c->prepare($tr, $sql);
        $st->execute($tr);
        $rows = $st->fetchAll();
        $st->free();
        return $rows;
    }

    private function fails(callable $f, int $code): FirebirdException
    {
        try {
            $f();
        } catch (FirebirdException $e) {
            $this->assertContains($code, $e->gdsCodes, $e->getMessage());
            return $e;
        }
        $this->fail("No error; expected $code");
    }

    public function testNeedsFirebird4(): void
    {
        $c = new Connection(Server::options(self::$db, ['maxProtocol' => 15]));
        $tr = $c->startTransaction();
        $e = $this->fails(static fn () => $c->batch($tr, 'insert into t values (?, ?)'), 335544378);
        $this->assertSame('0A000', $e->sqlState);
        $c->rollback($tr);
        $c->close();
    }

    public function testInsertAndReuse(): void
    {
        $b = $this->c->batch($this->tr, 'insert into t values (?, ?)');
        $this->assertEquals(new BatchResult(0, [], []), $b->execute($this->tr));
        $b->add([1, 'one']);
        $b->add([2, null]);
        $b->add([3, 'żółć ☃']);
        $this->assertSame(3, $b->count());
        $this->assertSame([[Server::int64(0)]], $this->all('select count(*) from t'));     // nothing has run yet
        $r = $b->execute($this->tr);
        $this->assertSame([3, [1, 1, 1], [], 3], [$r->rows, $r->counts, $r->errors, $r->affectedRows()]);
        $this->assertSame(0, $b->count());
        $b->add([4, 'four']);
        $this->assertSame([1], $b->execute($this->tr)->counts);
        $b->add([5, 'forgotten']);
        $b->cancel();
        $b->add([6, 'six']);
        $this->assertSame([1], $b->execute($this->tr)->counts);
        $b->add([7, 'lost']);
        $b->close();
        $b->close();
        $this->assertSame([[1, 'one'], [2, null], [3, 'żółć ☃'], [4, 'four'], [6, 'six']], $this->all('select * from t order by id'));
        $this->fails(static fn () => $b->add([8, 'x']), 335545159);
        $this->fails(fn () => $b->execute($this->tr), 335545159);
    }

    public function testSameAsSingleExecutes(): void
    {
        $dt = new \DateTimeImmutable('2024-02-29 13:14:15.678900');
        $rows = [
            [1, -32768, PHP_INT_MIN, '1234567.89', '-12345678901234.5678', '170141183460469231731687303715884105727', '0.00001',
                1.5, 1 / 3, '1234567890.123456789012345678901234', '1.234567890123456E-300', true, '2024-02-29', '23:59:59.9999',
                '0001-01-01 00:00:00', '2024-07-01 12:00:00 Europe/Bucharest', '12:00:00 +02:00', 'ab', 'żółć ☃', 'é€', "\0\xff\1",
                "\0\1", 'texte é', "\0\1\2\xff", 'naïve €'],
            [2, 0, PHP_INT_MAX, 1.1, 0.1 + 0.2, 42, -7, '2.25', '1e10', '1.5', -3, false, $dt, $dt, $dt, $dt, '01:02:03', '', '', '', '', '', '', '', ''],
            ['3', '17', '99', 5, true, true, 1e10, 3, false, 7, true, 'false', 'today', null, '2024-01-02', null, null, 'abcde', 123, '4.5',
                'x', null, '12', '3.25', null],
            array_merge([4], array_fill(0, 24, null)),
        ];
        $marks = implode(',', array_fill(0, 25, '?'));
        $st = $this->c->prepare($this->tr, "insert into types_a values ($marks)");
        $b = $this->c->batch($this->tr, "insert into types_b values ($marks)");
        foreach ($rows as $row) {
            $st->execute($this->tr, $row);
            $b->add($row);
        }
        $this->assertSame([1, 1, 1, 1], $b->execute($this->tr)->counts);
        $a = $this->all('select * from types_a order by id');
        $this->assertCount(4, $a);
        $this->assertSame($a, $this->all('select * from types_b order by id'));
    }

    public function testOtherConnectionCharsets(): void
    {
        foreach (['WIN1252' => "\xe9\x80", 'NONE' => 'abc'] as $charset => $text) {
            $c = new Connection(Server::options(self::$db, ['charset' => $charset]));
            $tr = $c->startTransaction();
            $b = $c->batch($tr, 'insert into types_b (id, v, w, bt) values (?, ?, ?, ?)');
            $b->add([1, $text, $text, $text]);
            $b->execute($tr);
            $st = $c->prepare($tr, 'insert into types_a (id, v, w, bt) values (?, ?, ?, ?)');
            $st->execute($tr, [1, $text, $text, $text]);
            $this->assertSame([[1, $text, $text, $text]], $this->all('select id, v, w, bt from types_b', $c, $tr));
            $this->assertSame($this->all('select * from types_a', $c, $tr), $this->all('select * from types_b', $c, $tr));
            $c->rollback($tr);
            $c->close();
        }
    }

    public function testStopsAtTheFirstError(): void
    {
        $b = $this->c->batch($this->tr, 'insert into t values (?, ?)');
        foreach ([1, 2, 1, 3] as $id) {
            $b->add([$id, "row $id"]);
        }
        try {
            $b->execute($this->tr);
            $this->fail('No error');
        } catch (BatchException $e) {
            $this->assertSame(2, $e->row);
            $this->assertSame('23000', $e->sqlState);
            $this->assertContains(335544665, $e->gdsCodes);
            $this->assertStringContainsString('Row 2 of the batch failed: violation of PRIMARY or UNIQUE KEY', $e->getMessage());
            $this->assertSame([3, [1, 1, BatchResult::FAILED]], [$e->result->rows, $e->result->counts]);
        }
        $this->assertSame([[1], [2]], $this->all('select id from t order by id'));
        $b->add([4, 'again']);
        $this->assertSame([1], $b->execute($this->tr)->counts);
    }

    public function testMultiError(): void
    {
        $b = $this->c->batch($this->tr, 'insert into t values (?, ?)', ['multiError' => true, 'detailedErrors' => 2]);
        foreach ([[1, 'x'], [1, 'x'], [2, 'x'], [null, 'x'], [2, 'x'], [3, 'x']] as $row) {
            $b->add($row);
        }
        $r = $b->execute($this->tr);
        $this->assertSame([1, -1, 1, -1, -1, 1], $r->counts);
        $this->assertSame([6, 3], [$r->rows, $r->affectedRows()]);
        $this->assertSame([1, 3, 4], array_keys($r->errors));
        $this->assertContains(335544665, $r->errors[1]->gdsCodes);
        $this->assertContains(335544347, $r->errors[3]->gdsCodes);          // NULL in the primary key
        $this->assertNull($r->errors[4]);                                   // beyond detailedErrors
        $this->assertSame([[1], [2], [3]], $this->all('select id from t order by id'));

        $b = $this->c->batch($this->tr, 'insert into t values (?, ?)', ['multiError' => true, 'recordCounts' => false]);
        $b->add([10, 'x']);
        $b->add([10, 'x']);
        $r = $b->execute($this->tr);
        $this->assertSame([2, [], [1]], [$r->rows, $r->counts, array_keys($r->errors)]);
    }

    /** Firebird 4 and 5 convert values outside of what they report per row, so the batch fails as a whole. */
    public function testValueThatCannotBeConverted(): void
    {
        $b = $this->c->batch($this->tr, 'insert into t values (?, ?)', ['multiError' => true]);
        foreach ([1, 'abc', 3] as $id) {
            $b->add([$id, 'x']);
        }
        if (Server::major() >= 6) {
            $r = $b->execute($this->tr);
            $this->assertSame([1, -1, 1], $r->counts);
            $this->assertContains(335544334, $r->errors[1]->gdsCodes);
        } else {
            $e = $this->fails(fn () => $b->execute($this->tr), 335544334);
            $this->assertNotInstanceOf(BatchException::class, $e);
            $this->assertSame([[1]], $this->all('select id from t'));
        }
        $b->add([4, 'x']);
        $this->assertSame([1], $b->execute($this->tr)->counts);
    }

    public function testOtherStatements(): void
    {
        $c = $this->c;
        $tr = $this->tr;
        $b = $c->batch($tr, 'execute procedure add_t(?, ?)');
        foreach (range(1, 6) as $i) {
            $b->add([$i, "v$i"]);
        }
        $this->assertSame(6, $b->execute($tr)->rows);
        $b = $c->batch($tr, 'update t set v = ? where id between ? and ?');
        $b->add(['a', 1, 3]);
        $b->add(['b', 9, 9]);
        $this->assertSame([3, 0], $b->execute($tr)->counts);
        $b = $c->batch($tr, 'delete from t where id = ?');
        $b->add([1]);
        $b->add([6]);
        $this->assertSame([1, 1], $b->execute($tr)->counts);
        $b = $c->batch($tr, 'update or insert into t values (?, ?) matching (id)');
        $b->add([2, 'u']);
        $b->add([7, 'i']);
        $b->execute($tr);
        $this->assertSame([[2, 'u'], [3, 'a'], [4, 'v4'], [5, 'v5'], [7, 'i']], $this->all('select * from t order by id'));

        $b = $c->batch($tr, 'merge into t using (select cast(? as integer) i from rdb$database) s on t.id = s.i
            when matched then update set v = \'m\' when not matched then insert values (s.i, \'n\')');
        $b->add([7]);
        $b->add([8]);
        $this->assertSame([1, 1], $b->execute($tr)->counts);
        $this->assertSame([[7, 'm'], [8, 'n']], $this->all('select * from t where id > 6 order by id'));
        if (Server::major() >= 5) {     // Firebird 4 fails at the second row: "request synchronization error"
            $b = $c->batch($tr, 'execute block (i integer = ?) as begin insert into t (id) values (:i); end');
            $b->add([20]);
            $b->add([21]);
            $b->execute($tr);
            $this->assertSame([[20], [21]], $this->all('select id from t where id >= 20 order by id'));
        }

        // servers accept the second and third, report success and do nothing
        foreach (['select * from t where id = ?', 'insert into t (id) values (?) returning id', 'execute procedure ret_t(?)',
            'update t set v = ? returning id', 'execute block (i integer = ?) returns (o integer) as begin suspend; end'] as $sql) {
            $this->fails(static fn () => $c->batch($tr, $sql), 335545185);
        }
        $this->fails(static fn () => $c->batch($tr, 'delete from t'), 335545186);
        $this->assertSame([[1]], $this->all('select 1 from rdb$database'));
    }

    public function testBlobs(): void
    {
        $big = random_bytes(700001);
        $id = new BlobId($this->c->writeBlob($this->tr, 'written before'));
        $f = fopen('php://memory', 'w+');
        fwrite($f, 'from a stream');
        rewind($f);
        $rows = [[1, 'a', 'żółć'], [2, '', null], [3, $big, 'x'], [4, $id, 'yy'], [5, null, ''], [6, $f, 'zzz']];
        $b = $this->c->batch($this->tr, 'insert into bl values (?, ?, ?)');
        foreach ($rows as $row) {
            $b->add($row);
        }
        $this->assertSame(array_fill(0, 6, 1), $b->execute($this->tr)->counts);
        $rows[3][1] = 'written before';
        $rows[5][1] = 'from a stream';
        $this->assertTrue($rows === $this->all('select * from bl order by id'));
        // the numbering of BLOBs starts anew
        for ($i = 10; $i < 3010; $i++) {
            $b->add([$i, str_repeat(\chr($i & 255), $i % 300), "text $i"]);
        }
        $this->assertSame(3000, $b->execute($this->tr)->affectedRows());
        $bad = 0;
        foreach ($this->all('select * from bl where id >= 10 order by id') as [$i, $x, $s]) {
            $bad += $x === str_repeat(\chr($i & 255), $i % 300) && $s === "text $i" ? 0 : 1;
        }
        $this->assertSame(0, $bad);
    }

    /** Several chunks, other requests between them, on each protocol with batches, plain and compressed. */
    public function testManyRows(): void
    {
        foreach ([[16, false], [17, false], [18, false], [20, false], [20, true]] as [$protocol, $compress]) {
            $c = new Connection(Server::options(self::$db, ['maxProtocol' => $protocol, 'wireCompression' => $compress]));
            $tr = $c->startTransaction();
            $b = $c->batch($tr, 'insert into t values (?, ?)');
            for ($i = 1; $i <= 40000; $i++) {
                $b->add([$i, "row number $i"]);
                if ($i % 9000 === 0) {
                    $this->assertSame([[Server::int64(0)]], $this->all('select count(*) from t', $c, $tr));
                }
            }
            $this->assertSame(40000, $b->count());
            $r = $b->execute($tr);
            $this->assertSame([40000, 40000], [$r->rows, $r->affectedRows()]);
            $this->assertSame([[Server::int64(40000), Server::int64(800020000)]], $this->all("select count(*), sum(id) from t where v = 'row number ' || id", $c, $tr));
            $b->close();
            $c->rollback($tr);
            $c->close();
        }
    }

    public function testRefusedValues(): void
    {
        $b = $this->c->batch($this->tr, 'insert into t values (?, ?)');
        $e = $this->fails(static fn () => $b->add([1, str_repeat('x', 81)]), 335544914);
        $this->assertSame('22001', $e->sqlState);
        $this->fails(static fn () => $b->add([1]), 335544583);
        $this->assertSame(0, $b->count());
        // 21 characters fit in the bytes of 20 UTF-8 characters, and Firebird 4 and 5 would store them
        $this->fails(static fn () => $b->add([1, str_repeat('x', 21)]), 335544914);
        $this->fails(static fn () => $b->add([1, str_repeat('ż', 21)]), 335544914);
        $this->fails(static fn () => $b->add([1, "a\xff"]), 335544849);
        $this->assertSame(0, $b->count());
        $b->add([1, str_repeat('☃', 20)]);
        $b->add([2, str_repeat('x', 20)]);
        $this->assertSame(2, $b->execute($this->tr)->affectedRows());
        $s = $this->c->batch($this->tr, 'insert into bl (s) values (?)');
        $this->fails(static fn () => $s->add(["a\xff"]), 335544849);
        $d = $this->c->batch($this->tr, 'insert into types_a (d) values (?)');
        $this->fails(static fn () => $d->add(['abc']), 335544334);
        $this->expectException(\InvalidArgumentException::class);
        $this->c->batch($this->tr, 'insert into t values (?, ?)', ['multierror' => true]);
    }

    public function testBufferTooSmall(): void
    {
        $b = $this->c->batch($this->tr, 'insert into types_a (v) values (?)', ['bufferSize' => 300000]);
        $this->fails(function () use ($b): void {
            for ($i = 0; $i < 50000; $i++) {
                $b->add(['0123456789']);
            }
            $b->execute($this->tr);
        }, 335545198);
        $b->cancel();
        $b->add(['ok']);
        $this->assertSame(1, $b->execute($this->tr)->affectedRows());
        $this->assertSame([['ok']], $this->all('select v from types_a'));
    }
}
