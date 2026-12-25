<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\BlobId;
use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\PDO;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

/** ARRAY columns, read and written as PHP arrays. */
final class ArrayTest extends TestCase
{
    private static string $db;
    private Connection $c;
    private int $tr;

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('array');
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        $c->executeImmediate($tr, 'create table a (id integer, v integer[3], m integer[-1:1, 0:1, 2], t varchar(5)[2], x integer)');
        $c->executeImmediate($tr, 'create table big (v double precision[100, 200])');
        $c->executeImmediate($tr, 'create view av as select id, v as w from a');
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
        $this->c->executeImmediate($this->tr, 'delete from a');
        $this->c->commitRetaining($this->tr);
    }

    protected function tearDown(): void
    {
        $this->c->close();   // rolls back
    }

    /** @return list<array<int,mixed>> */
    private function run_(string $sql, array $params = []): array
    {
        $st = $this->c->prepare($this->tr, $sql);
        $st->fractionDigits = 4;
        $st->execute($this->tr, $params);
        return $st->columns ? $st->fetchAll() : [];
    }

    private function fails(string $message, string $sql, array $params): void
    {
        try {
            $this->run_($sql, $params);
        } catch (FirebirdException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            // the connection must still be in step with the server
            self::assertSame([[1]], $this->run_('select 1 from rdb$database'));
            return;
        }
        self::fail("no error with: $message");
    }

    /** Every element type: the array must hold what plain columns of the same type give for the same values. */
    public function testTypes(): void
    {
        $types = [
            'smallint' => [-32768, 0, 32767],
            'integer' => [1, '-2', 3],
            'bigint' => [PHP_INT_MAX, PHP_INT_MIN, 0],
            'numeric(4,2)' => ['0.05', '-0.05', 12.3],
            'numeric(9,3)' => ['1.5', -2, 3.25],
            'numeric(18,4)' => ['92233720368547.5807', '0', '-1.5'],
            'float' => [1.5, -2.25, 0],
            'double precision' => [0.1, -1e300, 3],
            'date' => ['2026-12-21', '0001-01-01', new \DateTimeImmutable('9999-12-31')],
            'time' => ['10:11:12.1234', '00:00', new \DateTimeImmutable('23:59:59.9999')],
            'timestamp' => ['2026-12-21 10:11:12.5', new \DateTimeImmutable('2000-02-29 01:02:03.4567'), '1700-01-01'],
            'char(5)' => ['a', '', 'žluťo'],
            'varchar(5)' => ['a', '', 'žluťo'],
            'varchar(5) character set win1252' => ['é', 'ab  ', ''],
            'char(5) character set win1252' => ['é', 'ab', ''],
            'char(4) character set octets' => ["\0\1", "\xff\xfe\0\3", ''],
            'varchar(4) character set octets' => ["\xff\xfe", '', 'abcd'],
            'varchar(3) character set octets' => ["\0\1\2", "\xff\0\3", 'abc'],
        ];
        if (Server::major() >= 3) {
            $types['boolean'] = [true, false, true];
        }
        if (Server::major() >= 4) {
            $types += [
                'numeric(38,5)' => ['123456789012345678901234567890123.45678', '-0.00001', '0'],
                'int128' => ['170141183460469231731687303715884105727', '-170141183460469231731687303715884105728', 7],
                'decfloat(16)' => ['1.5', '-1E+300', '0'],
                'decfloat(34)' => ['1.5', '-1E+6000', '1234567890123456789012345678901234'],
                'time with time zone' => ['10:11:12.5 +02:00', '10:00 Europe/Paris', '00:00 UTC'],
                'timestamp with time zone' => ['2026-07-21 10:11:12.5 +02:00', '2026-07-21 10:00 Europe/Paris', '2026-01-01 00:00 America/New_York'],
            ];
        }
        $i = 0;
        foreach ($types as $type => $values) {
            $table = 'types' . ++$i;
            [$base, $charset] = explode(' character', $type, 2) + [1 => null];
            $this->c->executeImmediate($this->tr, "create table $table (id integer, v {$base}[3]" . ($charset ? " character$charset" : '') . ", s $type)");
        }
        $this->c->commitRetaining($this->tr);
        $i = 0;
        foreach ($types as $type => $values) {
            $table = 'types' . ++$i;
            foreach ($values as $k => $v) {
                $this->run_("insert into $table values (?, ?, ?)", [$k, $k === 0 ? $values : null, $v]);
            }
            $rows = $this->run_("select v, s from $table order by id");
            self::assertSame([1 => $rows[0][1], $rows[1][1], $rows[2][1]], $rows[0][0], $type);
            self::assertNull($rows[1][0]);
        }
    }

    public function testDimensionsAndBounds(): void
    {
        $m = [[[1, 2], [3, 4]], [[5, 6], [7, 8]], [[9, 10], [11, 12]]];
        $this->run_('insert into a (id, m) values (1, ?)', [$m]);
        $read = $this->run_('select m from a')[0][0];
        self::assertSame([-1 => [[1 => 1, 2], [1 => 3, 4]], 0 => [[1 => 5, 6], [1 => 7, 8]], 1 => [[1 => 9, 10], [1 => 11, 12]]], $read);
        // what was read can be written again, in any order of its keys
        $this->run_('update a set m = ? where id = 1', [array_reverse($read, true)]);
        self::assertSame($read, $this->run_('select m from a')[0][0]);
        // and the server agrees about which element is where
        self::assertSame([[7]], $this->run_('select m[0, 1, 1] from a'));
    }

    public function testLargeArray(): void
    {
        $v = [];
        for ($i = 0; $i < 100; $i++) {
            for ($j = 0; $j < 200; $j++) {
                $v[$i][$j] = (float) ($i + $j / 7);
            }
        }
        $this->run_('insert into big values (?)', [$v]);
        try {
            $read = $this->run_('select v from big')[0][0];
        } catch (FirebirdException $e) {
            // The snapshots 6.0.0.2611 and 5.0.5.2064 answer this to every client, fbclient included; fixed in
            // 6.0.0.2619 and 5.0.5.2079 (FirebirdSQL/firebird#9490): see upstream/large-arrays/ISSUE.md
            if (str_contains($e->getMessage(), 'null or invalid array')) {
                self::markTestSkipped('This server cannot read arrays with more than 360 bytes of data (a server bug)');
            }
            throw $e;
        }
        self::assertSame($v, array_map('array_values', array_values($read)));
    }

    public function testSeveralRowsAndReturning(): void
    {
        $st = $this->c->prepare($this->tr, 'insert into a (id, v, t) values (?, ?, ?) returning v');
        for ($i = 0; $i < 5; $i++) {
            $st->execute($this->tr, [$i, [$i, $i + 1, $i + 2], ["r$i", '']]);
            self::assertSame([1 => $i, $i + 1, $i + 2], $st->fetch()[0]);
        }
        $rows = $this->run_('select id, v, t from a order by id');
        self::assertCount(5, $rows);
        self::assertSame([4, [1 => 4, 5, 6], [1 => 'r4', '']], $rows[4]);
        self::assertSame([[[1 => 1, 2, 3]]], $this->run_('select w from av where id = 1'), 'through a view');
    }

    public function testIds(): void
    {
        $this->run_('insert into a (id, v) values (1, ?)', [[1, 2, 3]]);
        $st = $this->c->prepare($this->tr, 'select v from a');
        $st->fetchArrays = false;
        $st->execute($this->tr);
        $id = $st->fetch()[0];
        self::assertInstanceOf(BlobId::class, $id);
        self::assertSame([1 => 1, 2, 3], $st->readArray(0, $id));
        // the id works as a parameter, and the server copies the array
        $this->run_('insert into a (id, v) values (2, ?)', [$id]);
        self::assertSame([[[1 => 1, 2, 3]]], $this->run_('select v from a where id = 2'));
    }

    public function testErrors(): void
    {
        $sql = 'insert into a (id, v) values (1, ?)';
        $this->fails('A.V needs 3 elements, 2 given', $sql, [[1, 2]]);
        $this->fails('there is no 1', $sql, [[5 => 1, 6 => 2, 7 => 3]]);
        $this->fails('A.V[2] needs a value', $sql, [[1, null, 3]]);
        $this->fails('A.V[3] needs a single value, array given', $sql, [[1, 2, [3]]]);
        $this->fails('A.M[0] needs an array, int given', 'insert into a (m) values (?)', [[[[1, 2], [3, 4]], 5, 6]]);
        $this->fails('conversion error', $sql, [[1, 'abc', 3]]);
        $this->fails('takes 5 characters, 6 given', 'insert into a (t) values (?)', [['a', 'žluťou']]);
        $this->fails('not valid UTF-8', 'insert into a (t) values (?)', [['a', "\xff"]]);
        $this->fails('zero bytes', 'insert into a (t) values (?)', [['a', "b\0c"]]);
        $this->fails('takes no array', 'insert into a (x) values (?)', [[1, 2, 3]]);
        self::assertSame([], $this->run_('select id from a'));
    }

    public function testViewsAndDerivedTables(): void
    {
        $this->run_('insert into av values (1, ?)', [[1, 2, 3]]);
        self::assertSame([[[1 => 1, 2, 3]]], $this->run_('select w from av'));
        self::assertSame([[[1 => 1, 2, 3]]], $this->run_('select x.y from (select v as y from a) x'));
    }

    public function testOtherConnectionCharacterSet(): void
    {
        $this->run_('insert into a (id, t) values (77, ?)', [['é', 'ab']]);
        $this->c->commitRetaining($this->tr);
        $c = new Connection(Server::options(self::$db, ['charset' => 'WIN1252']));
        try {
            $tr = $c->startTransaction();
            $st = $c->prepare($tr, 'select t from a where id = 77');
            $st->execute($tr);
            // the database is UTF8, so the server converts
            self::assertSame([[[1 => "\xe9", 'ab']]], $st->fetchAll());
            $c->prepare($tr, 'insert into a (id, t) values (78, ?)')->execute($tr, [["\xe8\xe8\xe8\xe8\xe8", '']]);
            $c->commit($tr);
        } finally {
            $c->close();
        }
        // a new transaction: a retained one keeps its snapshot
        $this->c->commit($this->tr);
        $this->tr = $this->c->startTransaction();
        self::assertSame([[[1 => 'èèèèè', '']]], $this->run_('select t from a where id = 78'));
    }

    public function testSchemas(): void
    {
        if (Server::major() < 6) {
            self::markTestSkipped('Firebird 6 has schemas');
        }
        $this->c->executeImmediate($this->tr, 'create schema other');
        $this->c->executeImmediate($this->tr, 'create table other.a (v varchar(3)[2:3])');
        $this->c->commitRetaining($this->tr);
        $this->run_('insert into other.a values (?)', [['x', 'yz']]);
        self::assertSame([[[2 => 'x', 3 => 'yz']]], $this->run_('select v from other.a'));
    }

    public function testScrollableCursor(): void
    {
        if (Server::major() < 5) {
            self::markTestSkipped('Needs Firebird 5');
        }
        foreach ([1, 2, 3] as $i) {
            $this->run_('insert into a (id, v) values (?, ?)', [$i, [$i, $i, $i]]);
        }
        $st = $this->c->prepare($this->tr, 'select v from a order by id');
        $st->scrollable = true;
        $st->execute($this->tr);
        self::assertSame([[1 => 3, 3, 3]], $st->fetchLast());
        self::assertSame([[1 => 2, 2, 2]], $st->fetchPrior());
    }

    public function testBatchRefusesArrays(): void
    {
        if (Server::major() < 4) {
            self::markTestSkipped('Needs Firebird 4');
        }
        $this->expectExceptionMessage('A batch cannot store arrays');
        $this->c->batch($this->tr, 'insert into a (id, v) values (?, ?)');
    }

    public function testPdo(): void
    {
        $pdo = new PDO('firebird:dbname=' . Server::name(self::$db) . ';charset=UTF8', Server::user(), Server::password(), Server::auth());
        $pdo->beginTransaction();
        $st = $pdo->prepare('insert into a (id, v) values (:id, :v)');
        $st->execute(['id' => 1, 'v' => [1, 2, 3]]);
        $st->bindValue('id', 2);
        $st->bindValue('v', [4, 5, 6]);
        $st->execute();
        self::assertSame([['V' => [1 => 1, 2, 3]], ['V' => [1 => 4, 5, 6]]], $pdo->query('select v from a order by id')->fetchAll(\PDO::FETCH_ASSOC));
        $pdo->rollBack();
    }
}
