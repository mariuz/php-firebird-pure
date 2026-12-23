<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batches and ARRAY columns over connection character sets other than UTF8. Text is stored through a UTF8 connection,
 * read through a connection in the set (that path is compared with pdo_firebird in tests/scenarios/charsets.php),
 * written back through it with a batch or as array elements, and read again through UTF8: it must be the same text.
 */
final class CharsetsTest extends TestCase
{
    private static string $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('charsets');
    }

    public static function tearDownAfterClass(): void
    {
        Server::dropDatabase(self::$db);
    }

    /** @return array<string,array{string,string}> */
    public static function sets(): array
    {
        $sets = [
            'UNICODE_FSS' => 'é☃ü', 'SJIS_0208' => '日本語テキ', 'EUCJ_0208' => '日本語テキ', 'CP943C' => '日本語①',
            'KSC_5601' => '한국어', 'BIG_5' => '中文字', 'GB_2312' => '中文字', 'GBK' => '中文字', 'GB18030' => '中文😀',
            'WIN1250' => 'żółć', 'WIN1251' => 'Мир', 'WIN1252' => 'café', 'WIN1253' => 'Ελλά', 'WIN1254' => 'şğı',
            'WIN1255' => 'שלום', 'WIN1256' => 'سلام', 'WIN1257' => 'ąčę', 'WIN1258' => 'đăơ', 'ISO8859_1' => 'café',
            'ISO8859_2' => 'żółć', 'ISO8859_7' => 'Ελλά', 'KOI8R' => 'Мир', 'DOS850' => 'café', 'DOS866' => 'Мир',
            'TIS620' => 'ไทย', 'NONE' => 'abc',
        ];
        $out = [];
        foreach ($sets as $set => $text) {
            $out[$set] = [$set, $text];
        }
        return $out;
    }

    /** Create the table of a set; null if the server does not know the set. */
    private static function table(Connection $u, string $set, string $columns): ?string
    {
        $t = 'cs_' . strtolower($set) . '_' . bin2hex(random_bytes(3));
        $cs = $set === 'NONE' ? 'none' : $set;
        $tr = $u->startTransaction();
        try {
            $u->executeImmediate($tr, "create table $t (" . str_replace('$set', $cs, $columns) . ')');
            $u->commit($tr);
        } catch (FirebirdException $e) {
            $u->rollback($tr);
            return null;
        }
        return $t;
    }

    /** @return list<list<mixed>> */
    private static function all(Connection $c, string $sql): array
    {
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, $sql);
        $st->execute($tr);
        $rows = $st->fetchAll();
        $st->free();
        $c->commit($tr);
        return $rows;
    }

    private static function exec(Connection $c, string $sql, array $params): void
    {
        $tr = $c->startTransaction();
        $c->prepare($tr, $sql)->execute($tr, $params);
        $c->commit($tr);
    }

    #[DataProvider('sets')]
    public function testBatch(string $set, string $text): void
    {
        if (Server::major() < 4) {
            self::markTestSkipped('Batches need Firebird 4');
        }
        $u = new Connection(Server::options(self::$db, ['charset' => 'UTF8']));
        $c = new Connection(Server::options(self::$db, ['charset' => $set]));
        try {
            $t = self::table($u, $set, 'id integer, v varchar(12) character set utf8, n char(6) character set $set,
                nv varchar(6) character set $set, b blob sub_type text character set utf8, bn blob sub_type text character set $set');
            if ($t === null) {
                self::markTestSkipped("This server has no character set $set");
            }
            self::exec($u, "insert into $t values (1, ?, ?, ?, ?, ?)", [$text, $text, $text, $text, $text]);

            // the text in the connection's set
            [$row] = self::all($c, "select v, n, nv, b, bn from $t where id = 1");
            $local = array_map(static fn ($v) => rtrim((string) $v), $row);

            $tr = $c->startTransaction();
            $b = $c->batch($tr, "insert into $t values (?, ?, ?, ?, ?, ?)");
            $b->add([2, ...$local]);
            $b->add([3, ...$local]);
            self::assertSame([1, 1], $b->execute($tr)->counts);
            $c->commit($tr);

            $rows = self::all($u, "select id, v, n, nv, b, bn, char_length(n), octet_length(nv) from $t order by id");
            self::assertCount(3, $rows);
            foreach ([1, 2] as $i) {
                self::assertSame(\array_slice($rows[0], 1), \array_slice($rows[$i], 1), "$set row " . ($i + 1));
            }
            self::assertSame($text, $rows[0][1]);
        } finally {
            $c->close();
            $u->close();
        }
    }

    #[DataProvider('sets')]
    public function testArray(string $set, string $text): void
    {
        $u = new Connection(Server::options(self::$db, ['charset' => 'UTF8']));
        $c = new Connection(Server::options(self::$db, ['charset' => $set]));
        try {
            $t = self::table($u, $set, 'id integer, a varchar(6)[2] character set $set, c char(6)[0:1] character set $set,
                s char(6) character set $set');
            if ($t === null) {
                self::markTestSkipped("This server has no character set $set");
            }
            self::exec($u, "insert into $t values (1, ?, ?, ?)", [[1 => $text, 'x'], [0 => 'y', $text], $text]);

            [[$a, $ch, $s]] = self::all($c, "select a, c, s from $t where id = 1");
            // CHAR elements are padded as a CHAR column of the same set is
            self::assertSame($s, $ch[1], "$set CHAR element");
            self::assertSame(rtrim($s), rtrim($a[1]), "$set VARCHAR element");

            self::exec($c, "insert into $t values (2, ?, ?, ?)", [$a, $ch, $s]);
            self::exec($c, "insert into $t values (3, ?, ?, ?)", [[1 => rtrim($a[1]), 'x'], [0 => 'y', rtrim($ch[1])], rtrim($s)]);

            $rows = self::all($u, "select id, a, c, s from $t order by id");
            self::assertCount(3, $rows);
            self::assertSame([1 => $text, 'x'], $rows[0][1]);
            foreach ([1, 2] as $i) {
                self::assertSame(\array_slice($rows[0], 1), \array_slice($rows[$i], 1), "$set row " . ($i + 1));
            }
        } finally {
            $c->close();
            $u->close();
        }
    }
}
