<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\BlobId;
use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\PDO;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Protocol versions 13 to 20, wire compression, inline BLOBs, scrollable cursors, prepare flags. */
final class ProtocolTest extends TestCase
{
    private static string $db;
    private static int $best;

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('proto');
        $c = new Connection(Server::options(self::$db));
        self::$best = $c->protocol;
        $tr = $c->startTransaction();
        $c->executeImmediate($tr, 'create table b (id integer, t blob sub_type text, d blob sub_type binary, s varchar(40))');
        $c->executeImmediate($tr, 'create table n (i integer)');
        $c->executeImmediate($tr, 'create procedure p returns (t blob sub_type text) as begin t = \'from a procedure\'; end');
        $c->commit($tr);
        $tr = $c->startTransaction();
        $ins = $c->prepare($tr, 'insert into b values (?, ?, ?, ?)');
        foreach (self::rows() as $row) {
            $ins->execute($tr, $row);
        }
        $c->executeImmediate($tr, 'execute block as declare i integer = 1; begin while (i <= 700) do begin insert into n values (:i); i = i + 1; end end');
        $c->commit($tr);
        $c->close();
    }

    public static function tearDownAfterClass(): void
    {
        Server::dropDatabase(self::$db);
    }

    /** Small, empty, NULL, just around the 64 KB limit of inline BLOBs, and larger ones. */
    private static function rows(): array
    {
        $bytes = static fn (int $n): string => substr(str_repeat(hash('sha256', (string) $n, true), intdiv($n, 32) + 1), 0, $n);
        return [
            [1, 'text ☃', "\0\1\2\xff", 'first'],
            [2, '', '', ''],
            [3, null, null, null],
            [4, str_repeat('é', 1000), $bytes(65533), 'fits'],
            [5, null, $bytes(65534), 'too large by one'],
            [6, 'small next to large', $bytes(200000), 'large'],
            [7, str_repeat('x', 70000), $bytes(10), 'large next to small'],
        ];
    }

    private static function fetchB(Connection $c, int $tr): array
    {
        $st = $c->prepare($tr, 'select id, t, d, s from b order by id');
        $st->execute($tr);
        $rows = $st->fetchAll();
        $st->free();
        return $rows;
    }

    private static function assertRows(array $want, array $got, string $what): void
    {
        $short = static fn (array $rows) => array_map(static fn ($r) => array_map(static fn ($v) => \is_string($v) ? \strlen($v) . ':' . md5($v) : $v, $r), $rows);
        self::assertSame($short($want), $short($got), $what);
    }

    public static function versions(): array
    {
        $out = [];
        foreach (range(13, 20) as $v) {
            $out["protocol $v"] = [$v, false];
            $out["protocol $v, compressed"] = [$v, true];
        }
        return $out;
    }

    #[DataProvider('versions')]
    public function testEveryVersion(int $version, bool $compress): void
    {
        if ($version > self::$best) {
            self::markTestSkipped('This server speaks protocol ' . self::$best . ' at most');
        }
        if ($compress && !\extension_loaded('zlib')) {
            self::markTestSkipped('ext-zlib is not loaded');
        }
        $c = new Connection(Server::options(self::$db, ['maxProtocol' => $version, 'wireCompression' => $compress]));
        self::assertSame($version, $c->protocol);
        self::assertSame($compress, $c->compressed);
        $tr = $c->startTransaction();
        self::assertRows(self::rows(), self::fetchB($c, $tr), 'select');
        $blob = random_bytes(300000) . str_repeat('compressible ', 30000);
        self::assertSame(md5($blob), md5($c->readBlob($tr, $c->writeBlob($tr, $blob))));
        $st = $c->prepare($tr, 'insert into b values (?, ?, ?, ?) returning t, d, id');
        $st->execute($tr, [100, 'returned', $blob, 'x']);
        [$t, $d, $id] = $st->fetch();
        self::assertSame(['returned', md5($blob), 100], [$t, md5($d), $id]);
        $st = $c->prepare($tr, 'execute procedure p');
        $st->execute($tr);
        self::assertSame(['from a procedure'], $st->fetch());
        $st = $c->prepare($tr, 'update b set s = ? where id < ?');
        $st->execute($tr, ['upd', 4], true);
        self::assertSame(3, $st->affectedRows());
        try {
            $c->prepare($tr, 'select * from nosuchtable');
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame(-204, $e->sqlCode);
        }
        $c->rollback($tr);
        self::assertTrue($c->ping());
        $c->close();
    }

    /** Protocol 20: PREPARE_REQUIRE_SEMICOLON, as the server sees it. */
    public function testRequireSemicolon(): void
    {
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        if (self::$best < 20) {
            foreach ([fn () => $c->prepare($tr, 'select 1 from rdb$database;', \FirebirdPure\Statement::PREPARE_REQUIRE_SEMICOLON),
                      fn () => $c->executeScript($tr, 'select 1 from rdb$database;')] as $f) {
                try {
                    $f();
                    self::fail('no exception');
                } catch (FirebirdException $e) {
                    self::assertSame('0A000', $e->sqlState);
                }
            }
            self::assertTrue($c->ping());
            $c->close();
            self::markTestSkipped('Needs protocol 20 (Firebird 6); checked that it is refused');
        }
        $flag = \FirebirdPure\Statement::PREPARE_REQUIRE_SEMICOLON;
        $st = $c->prepare($tr, "select 1 from rdb\$database;\n", $flag);
        $st->execute($tr);
        self::assertSame([1], $st->fetch());
        $st->free();
        // without the flag a trailing semicolon is dropped before parsing
        $c->prepare($tr, 'select 1 from rdb$database;')->free();
        // text cut short at a semicolon inside a statement: "Unexpected end of command"
        $cut = [
            'execute block returns (i integer) as begin i = 1;' => true,
            "select 'a;" => true, // an open string goes on too
            'select * from nosuchtable;' => false,
        ];
        foreach ($cut as $sql => $endOfCommand) {
            try {
                $c->prepare($tr, $sql, $flag);
                self::fail("no exception for $sql");
            } catch (FirebirdException $e) {
                self::assertSame($endOfCommand, \in_array(335544851, $e->gdsCodes, true), $sql . ': ' . $e->getMessage());
            }
        }
        try {
            $c->prepare($tr, 'select 1 from rdb$database;', 0x40);
            self::fail('no exception');
        } catch (\InvalidArgumentException $e) {
        }
        self::assertTrue($c->ping());
        $c->rollback($tr);

        // the same through every protocol 20 connection option
        foreach ([['wireCompression' => true], ['authPlugin' => 'Srp'], ['inlineBlobSize' => 0]] as $o) {
            $c2 = new Connection(Server::options(self::$db, $o));
            self::assertSame(20, $c2->protocol);
            $tr = $c2->startTransaction();
            $st = $c2->prepare($tr, 'select t from b where id = 1;', $flag);
            $st->execute($tr);
            self::assertSame(['text ☃'], $st->fetch());
            $c2->rollback($tr);
            $c2->close();
        }
        $c->close();
    }

    /** Connection::executeScript() splits like isql's SET AUTOTERM: PSQL bodies need no SET TERM. */
    public function testScript(): void
    {
        if (self::$best < 20) {
            self::markTestSkipped('Needs protocol 20 (Firebird 6)');
        }
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        $script = <<<'SQL'
            -- a comment; with a semicolon
            create table s (i integer, t varchar(60));
            /* block comment; with
               a semicolon */
            create procedure sp (a integer) returns (b integer)
            as
            begin
              b = a * 2;  -- inside the body;
              suspend;
            end;
            insert into s values (1, 'semi;colon');
            insert into s values (2, q'{q;string}');
            insert into s values (3, 'it''s; quoted');
            insert into s select b, 'from sp' from sp(21);
            execute block as
              declare x integer = 10;
            begin
              while (x < 12) do
              begin
                insert into s values (:x, 'block;');
                x = x + 1;
              end
            end
            ;
            ;
            create trigger st for s before insert as begin new.t = upper(new.t); end;
            insert into s values (5, 'trigger; ran')
            SQL;
        $done = $c->executeScript($tr, $script);
        self::assertCount(9, $done);
        self::assertStringStartsWith('create procedure sp', ltrim(preg_replace('~^(\s*(--[^\n]*|/\*.*?\*/))*~s', '', $done[1])));
        self::assertStringEndsWith('end;', $done[1]);
        $c->commit($tr);
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select i, t from s order by i');
        $st->execute($tr);
        self::assertSame([
            [1, 'semi;colon'], [2, 'q;string'], [3, "it's; quoted"], [5, 'TRIGGER; RAN'],
            [10, 'block;'], [11, 'block;'], [42, 'from sp'],
        ], $st->fetchAll());
        $st->free();
        // an error stops the script after the statements before it ran
        try {
            $c->executeScript($tr, "insert into s values (100, 'x'); insert into nosuchtable values (1); insert into s values (101, 'y');");
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame(-204, $e->sqlCode);
        }
        $st = $c->prepare($tr, 'select count(*) from s where i >= 100');
        $st->execute($tr);
        self::assertSame([Server::int64(1)], $st->fetch());
        $st->free();
        self::assertSame([], $c->executeScript($tr, " -- nothing\n /* at all */ ; "));
        $c->rollback($tr);
        $tr = $c->startTransaction();
        $c->executeScript($tr, 'drop trigger st; drop procedure sp; drop table s;');
        $c->commit($tr);
        $c->close();
    }

    /** The server's own word that the connection is compressed, and the login paths without encryption. */
    public function testCompressionSeenByServer(): void
    {
        if (!\extension_loaded('zlib')) {
            self::markTestSkipped('ext-zlib is not loaded');
        }
        if (Server::major() < 3) {
            self::markTestSkipped('Firebird 2.5 has no wire compression');
        }
        foreach ([[], ['authPlugin' => 'Srp'], ['wireCrypt' => false], ['wireCrypt' => false, 'authPlugin' => 'Srp'], ['cryptPlugin' => 'Arc4']] as $options) {
            try {
                $c = new Connection(Server::options(self::$db, $options + ['wireCompression' => true]));
            } catch (FirebirdException $e) {
                self::assertStringContainsStringIgnoringCase('encrypt', $e->getMessage(), json_encode($options));
                continue;
            }
            self::assertTrue($c->compressed);
            if (Server::major() >= 4) {
                $tr = $c->startTransaction();
                $st = $c->prepare($tr, 'select mon$wire_compressed, mon$wire_encrypted from mon$attachments where mon$attachment_id = current_connection');
                $st->execute($tr);
                self::assertSame([true, $c->cryptPlugin !== null], $st->fetch());
                $c->rollback($tr);
            }
            $c->close();
        }
    }

    public function testInlineBlobs(): void
    {
        if (self::$best < 19) {
            self::markTestSkipped('Needs protocol 19');
        }
        $inline = function (array $options): array {
            $c = new Connection(Server::options(self::$db, $options));
            $tr = $c->startTransaction();
            $st = $c->prepare($tr, 'select t, d from b order by id');
            $st->fetchBlobs = false;
            $st->execute($tr);
            $out = [];
            foreach ($st->fetchAll() as $i => $row) {
                foreach ($row as $j => $v) {
                    if ($v === null) {
                        $out[] = null;
                        continue;
                    }
                    self::assertInstanceOf(BlobId::class, $v);
                    // the id stays valid, whether the content came along or not
                    self::assertSame(md5(self::rows()[$i][$j + 1]), md5($c->readBlob($tr, $v->id)));
                    if ($v->data !== null) {
                        self::assertSame(md5(self::rows()[$i][$j + 1]), md5($v->data));
                    }
                    $out[] = $v->data !== null;
                }
            }
            $c->rollback($tr);
            $c->close();
            return $out;
        };
        $large = $inline([]);
        self::assertSame([true, true, true, true, null, null, true], \array_slice($large, 0, 7));
        self::assertSame([null, false, true, false, false, true], \array_slice($large, 8));
        self::assertNotContains(true, $inline(['inlineBlobSize' => 0]));
        self::assertSame([true, true], \array_slice($inline(['inlineBlobSize' => 100]), 0, 2));
        self::assertNotContains(true, $inline(['maxProtocol' => 18]));
    }

    private static function scrollable(Connection $c, int $tr, string $sql, int $batch): \FirebirdPure\Statement
    {
        $st = $c->prepare($tr, $sql);
        $st->scrollable = true;
        $st->fetchSize = $batch;
        $st->execute($tr);
        return $st;
    }

    /** Random movements, compared with the same movements in a PHP array, for several batch sizes. */
    public function testScrollableCursorAgainstArray(): void
    {
        if (self::$best < 18) {
            self::markTestSkipped('Needs protocol 18');
        }
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        mt_srand(20261220);
        foreach ([[0, 5], [1, 3], [2, 5], [7, 3], [7, 50], [40, 6], [700, 100]] as [$n, $batch]) {
            $st = self::scrollable($c, $tr, "select first $n i from n order by i", $batch);
            $pos = 0; // 0: before the first row, $n + 1: after the last
            $log = [];
            for ($step = 0; $step < 400; $step++) {
                $op = mt_rand(0, 9);
                $k = mt_rand(-$n - 2, $n + 2);
                $small = mt_rand(-4, 4);
                if ($op <= 3) {
                    $log[] = 'next';
                    $pos = min($pos + 1, $n + 1);
                    $row = $st->fetch();
                } elseif ($op <= 5) {
                    $log[] = 'prior';
                    $pos = max($pos - 1, 0);
                    $row = $st->fetchPrior();
                } elseif ($op === 6) {
                    $log[] = 'first';
                    $pos = 1;
                    $row = $st->fetchFirst();
                } elseif ($op === 7) {
                    $log[] = 'last';
                    $pos = $n === 0 ? 1 : $n;
                    $row = $st->fetchLast();
                } elseif ($op === 8) {
                    $log[] = "absolute $k";
                    $pos = $k >= 0 ? min($k, $n + 1) : max($n + 1 + $k, 0);
                    $row = $st->fetchAbsolute($k);
                } else {
                    $log[] = "relative $small";
                    $pos = max(0, min($pos + $small, $n + 1));
                    $row = $st->fetchRelative($small);
                }
                $want = $pos >= 1 && $pos <= $n ? [$pos] : null;
                self::assertSame($want, $row, "$n rows, batch $batch, step $step: " . implode(', ', \array_slice($log, -8)));
            }
            // positions that do not fit in the 32 bits of the protocol are still far outside, not somewhere inside
            // (only 64-bit PHP has such positions)
            if (PHP_INT_SIZE === 8) {
                self::assertNull($st->fetchAbsolute((1 << 32) + 1));
                self::assertNull($st->fetchAbsolute(-(1 << 32) - 1));
                self::assertSame($n > 0 ? [1] : null, $st->fetch());
                self::assertNull($st->fetchRelative(1 << 32));
            }
            self::assertSame($n, $st->recordCount());
            $st->free();
        }
        $c->rollback($tr);
        $c->close();
    }

    public function testScrollWithBlobsAndErrors(): void
    {
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        if (self::$best < 18) {
            try {
                self::scrollable($c, $tr, 'select id from b', 10);
                self::fail('no exception');
            } catch (FirebirdException $e) {
                self::assertSame('0A000', $e->sqlState);
            }
        } else {
            $st = self::scrollable($c, $tr, 'select id, t, d, s from b order by id', 3);
            $rows = [$st->fetchLast()];
            while (($row = $st->fetchPrior()) !== null) {
                $rows[] = $row;
            }
            self::assertRows(array_reverse(self::rows()), $rows, 'backwards');
            self::assertRows(self::rows(), $st->fetchAll(), 'and forwards again');
        }
        // a forward-only cursor cannot scroll, and says so
        $st = $c->prepare($tr, 'select id from b order by id');
        $st->execute($tr);
        self::assertSame([1], $st->fetch());
        try {
            $st->fetchPrior();
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame('24000', $e->sqlState);
        }
        self::assertSame([2], $st->fetch());
        $c->rollback($tr);
        $c->close();
    }

    public function testPdo(): void
    {
        $db = new PDO('firebird:dbname=' . Server::name(self::$db) . ';charset=UTF8', Server::user(), Server::password(), ['wireCompression' => \extension_loaded('zlib')] + Server::auth());
        self::assertSame(\extension_loaded('zlib') && self::$best >= 13, $db->getConnection()->compressed);
        self::assertSame(self::rows()[0], $db->query('select id, t, d, s from b where id = 1')->fetch(\PDO::FETCH_NUM));
        if (self::$best < 18) {
            $this->expectException(\PDOException::class);
        }
        $st = $db->prepare('select i from n order by i', [\PDO::ATTR_CURSOR => \PDO::CURSOR_SCROLL]);
        $st->execute();
        $at = static fn (int $how, int $k = 0) => $st->fetch(\PDO::FETCH_NUM, $how, $k)[0] ?? null;
        self::assertSame([1, 700, 699, 10, 15, 14, 1, null, 1], [$at(\PDO::FETCH_ORI_NEXT), $at(\PDO::FETCH_ORI_LAST), $at(\PDO::FETCH_ORI_PRIOR),
            $at(\PDO::FETCH_ORI_ABS, 10), $at(\PDO::FETCH_ORI_REL, 5), $at(\PDO::FETCH_ORI_REL, -1), $at(\PDO::FETCH_ORI_FIRST),
            $at(\PDO::FETCH_ORI_PRIOR), $at(\PDO::FETCH_ORI_NEXT)]);
        $st = null;
        $db = null;
    }
}
