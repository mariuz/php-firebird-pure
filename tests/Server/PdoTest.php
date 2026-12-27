<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\PDO;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

final class PdoTest extends TestCase
{
    /** @var string[] */
    private array $dbs = [];

    protected function tearDown(): void
    {
        gc_collect_cycles();
        foreach ($this->dbs as $db) {
            Server::dropDatabase($db);
        }
    }

    private function dsn(): string
    {
        $this->dbs[] = $db = Server::createDatabase('pdo');
        return 'firebird:dbname=' . Server::name($db) . ';charset=UTF8';
    }

    /** @return array<string,mixed> */
    private function scenario(string $class): array
    {
        $dsn = $this->dsn();
        $scenario = require \dirname(__DIR__) . '/scenarios/pdo.php';
        $out = [];
        $extra = $class === PDO::class ? Server::auth() : []; // pdo_firebird takes AuthClient from firebird.conf
        $scenario(static fn (array $o) => new $class($dsn, Server::user(), Server::password(), $o + $extra), Server::major(), $out);
        return $out;
    }

    /** PHP 8.4's factory, which on \PDO would return pdo_firebird's Pdo\Firebird */
    public function testConnect(): void
    {
        $db = PDO::connect($this->dsn(), Server::user(), Server::password(), Server::auth());
        self::assertInstanceOf(PDO::class, $db);
        self::assertSame('1', (string) $db->query('select 1 from rdb$database')->fetchColumn());
    }

    /**
     * PARAM_BOOL into a column that is not BOOLEAN, as Doctrine DBAL does for its boolean type on Firebird 2.5:
     * stored as 1 or 0. pdo_firebird refuses it with "Binding arrays/objects is not supported".
     */
    public function testBoolIntoSmallint(): void
    {
        $dsn = $this->dsn();
        $db = new PDO($dsn, Server::user(), Server::password(), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + Server::auth());
        $db->exec('create table b (s smallint)');
        $st = $db->prepare('insert into b values (?)');
        foreach ([true, false] as $v) {
            $st->bindValue(1, $v, \PDO::PARAM_BOOL);
            $st->execute();
        }
        self::assertSame([1, 0], array_map('intval', $db->query('select s from b')->fetchAll(\PDO::FETCH_COLUMN)));
        if (\extension_loaded('pdo_firebird') && PHP_VERSION_ID >= 80400) {
            $ext = new \PDO($dsn, Server::user(), Server::password(), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $st = $ext->prepare('insert into b values (?)');
            $st->bindValue(1, true, \PDO::PARAM_BOOL);
            // fixed in php-src (php/php-src#26449) for PHP 8.4.30, 8.5.15 and 8.6.2
            $fixed = PHP_VERSION_ID >= 80700 || (PHP_VERSION_ID >= 80602 && PHP_VERSION_ID < 80700)
                || (PHP_VERSION_ID >= 80515 && PHP_VERSION_ID < 80600) || (PHP_VERSION_ID >= 80430 && PHP_VERSION_ID < 80500);
            try {
                $st->execute();
                self::assertTrue($fixed, 'pdo_firebird takes it before the versions with the fix: update the test and the README');
                self::assertSame([1, 0, 1], array_map('intval', $db->query('select s from b')->fetchAll(\PDO::FETCH_COLUMN)));
            } catch (\PDOException $e) {
                self::assertFalse($fixed, 'pdo_firebird still refuses it: ' . $e->getMessage());
                self::assertStringContainsString('Binding arrays/objects is not supported', $e->getMessage());
            }
        }
    }

    /** LOCK_TIMEOUT, with the values and errors of php/php-src#26359 */
    /**
     * Firebird 6: the searchPath option (isc_dpb_search_path) and the schema of a column in getColumnMeta(), which
     * pdo_firebird does not report.
     */
    public function testSchemas(): void
    {
        if (Server::major() < 6) {
            self::markTestSkipped('Firebird 6 has schemas');
        }
        $dsn = $this->dsn();
        $opts = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + Server::auth();
        $db = new PDO($dsn, Server::user(), Server::password(), $opts);
        $db->exec('create schema other');
        $db->exec('create table other.t (id integer)');
        $db->exec('create table t (s varchar(5))'); // in PUBLIC
        $db->exec('insert into other.t values (7)');
        $db->exec("insert into t values ('pub')");
        $st = $db->query('select t.s, 1 as one from t');
        self::assertSame(['pub', 1], $st->fetch(\PDO::FETCH_NUM));
        self::assertSame(['T', 'PUBLIC'], [$st->getColumnMeta(0)['table'], $st->getColumnMeta(0)['schema']]);
        self::assertArrayNotHasKey('schema', $st->getColumnMeta(1)); // an expression has none
        $st = $db->query('select id from other.t');
        self::assertSame('OTHER', $st->getColumnMeta(0)['schema']);
        $db = null;

        // unqualified names are looked up in the search path, in order
        $db = new PDO($dsn, Server::user(), Server::password(), $opts + ['searchPath' => 'OTHER, PUBLIC']);
        $st = $db->query('select * from t');
        self::assertSame([7], $st->fetch(\PDO::FETCH_NUM));
        self::assertSame('OTHER', $st->getColumnMeta(0)['schema']);
        // the server adds SYSTEM at the end
        self::assertSame('"OTHER", "PUBLIC", "SYSTEM"', (string) $db->query("select rdb\$get_context('SYSTEM', 'SEARCH_PATH') from rdb\$database")->fetchColumn());
        $db = null;
        $db = new PDO($dsn, Server::user(), Server::password(), $opts + ['searchPath' => 'PUBLIC']);
        self::assertSame(['pub'], $db->query('select * from t')->fetch(\PDO::FETCH_NUM));
    }

    public function testLockTimeout(): void
    {
        $dsn = $this->dsn();
        $opts = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + Server::auth();
        $a = new PDO($dsn, Server::user(), Server::password(), $opts);
        self::assertSame(-1, $a->getAttribute(PDO::LOCK_TIMEOUT));
        $a->exec('create table l (id integer primary key, n integer)');
        $a->exec('insert into l values (1, 0)');
        $a->beginTransaction();
        $a->exec('update l set n = 1 where id = 1');

        // Firebird 2.5 reports the conflict as -901 and counts lock timeouts in whole seconds, sometimes giving up after 1
        $code = Server::major() >= 3 ? -913 : -901;
        $b = new PDO($dsn, Server::user(), Server::password(), $opts + [PDO::LOCK_TIMEOUT => 0]);
        self::assertSame(0, $b->getAttribute(PDO::LOCK_TIMEOUT));
        $conflict = static function () use ($b): array {
            $t = microtime(true);
            try {
                $b->exec('update l set n = 2 where id = 1');
                return ['no conflict'];
            } catch (\PDOException $e) {
                return [$e->errorInfo[1], (int) round(microtime(true) - $t)];
            }
        };
        self::assertSame([$code, 0], $conflict());
        self::assertTrue($b->setAttribute(PDO::LOCK_TIMEOUT, 2));
        [$err, $seconds] = $conflict();
        self::assertSame($code, $err);
        self::assertContains($seconds, Server::major() >= 3 ? [2] : [1, 2]);

        $a->rollBack();
        self::assertTrue($b->setAttribute(PDO::LOCK_TIMEOUT, -1));
        self::assertSame(1, $b->exec('update l set n = 2 where id = 1'));

        // integers as PDO's own integer attributes take them
        foreach ([['5', 5], [false, 0], [true, 1]] as [$v, $want]) {
            self::assertTrue($b->setAttribute(PDO::LOCK_TIMEOUT, $v));
            self::assertSame($want, $b->getAttribute(PDO::LOCK_TIMEOUT), var_export($v, true));
        }
        foreach ([null, 'abc', 1.5, []] as $v) {
            try {
                $b->setAttribute(PDO::LOCK_TIMEOUT, $v);
                self::fail('no TypeError for ' . get_debug_type($v));
            } catch (\TypeError $e) {
                self::assertSame('Attribute value must be of type int for selected attribute, ' . get_debug_type($v) . ' given', $e->getMessage());
            }
        }
        foreach ([-2, 32768] as $v) {
            try {
                $b->setAttribute(PDO::LOCK_TIMEOUT, $v);
                self::fail('no ValueError for ' . $v);
            } catch (\ValueError $e) {
                self::assertSame('Pdo\Firebird::LOCK_TIMEOUT must be -1 (wait), 0 (no wait) or between 1 and 32767 seconds', $e->getMessage());
            }
        }
        try {
            new PDO($dsn, Server::user(), Server::password(), $opts + [PDO::LOCK_TIMEOUT => 99999]);
            self::fail('no ValueError from the constructor');
        } catch (\ValueError $e) {
            self::assertStringContainsString('LOCK_TIMEOUT', $e->getMessage());
        }
        $b->beginTransaction();
        try {
            $b->setAttribute(PDO::LOCK_TIMEOUT, 3);
            self::fail('changed in a transaction');
        } catch (\PDOException $e) {
            self::assertSame('Cannot change lock timeout while a transaction is already open', $e->getMessage());
        }
        $b->rollBack();
        $a = $b = null;
    }

    public function testBasics(): void
    {
        $db = new PDO($this->dsn(), Server::user(), Server::password(), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + Server::auth());
        self::assertInstanceOf(\PDO::class, $db);
        self::assertSame('firebird', $db->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $db->exec('create table t (id integer primary key, s varchar(20), n numeric(9,2), b blob sub_type text)');
        $ins = $db->prepare('insert into t values (:id, :s, :n, :b)');
        self::assertTrue($ins->execute(['id' => 1, 's' => 'é☃', 'n' => '12.50', 'b' => 'blob text']));
        $ins->bindValue(':id', 2, \PDO::PARAM_INT);
        $ins->bindValue(':s', null, \PDO::PARAM_NULL);
        $ins->bindValue(':n', '-0.05');
        $ins->bindValue(':b', str_repeat('x', 200000), \PDO::PARAM_LOB);
        self::assertTrue($ins->execute());
        self::assertSame(1, $ins->rowCount());

        $rows = $db->query('select id, s, n, char_length(b) as len from t order by id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame([
            ['ID' => 1, 'S' => 'é☃', 'N' => '12.50', 'LEN' => Server::int64(9)],
            ['ID' => 2, 'S' => null, 'N' => '-0.05', 'LEN' => Server::int64(200000)],
        ], $rows);
        self::assertSame('blob text', $db->query('select b from t where id = 1')->fetchColumn());

        self::assertTrue($db->beginTransaction());
        self::assertTrue($db->inTransaction());
        self::assertSame(2, $db->exec('delete from t'));
        self::assertTrue($db->rollBack());
        self::assertFalse($db->inTransaction());
        self::assertSame(2, (int) $db->query('select count(*) from t')->fetchColumn());

        try {
            $db->exec('insert into t (id) values (1)');
            self::fail('no exception');
        } catch (\PDOException $e) {
            self::assertSame('23000', $e->getCode());
            self::assertSame(-803, $e->errorInfo[1]);
        }
        $ins = null;
        $db = null;
    }

    public function testUrlDsnWithRole(): void
    {
        $this->dbs[] = $path = Server::createDatabase('pdo');
        $host = str_contains(Server::host(), ':') ? '[' . Server::host() . ']' : Server::host();
        $dsn = 'firebird:dbname=inet://' . $host . ':' . Server::port() . '/' . $path . ';charset=UTF8';
        $db = new PDO($dsn, Server::user(), Server::password(), Server::auth());
        $db->exec('create role tester');
        $db->exec('grant tester to user ' . Server::user());
        $db = null;
        $db = new PDO($dsn . ';role=TESTER', Server::user(), Server::password(), Server::auth());
        self::assertSame('TESTER', trim($db->query('select current_role from rdb$database')->fetchColumn()));
        $db = null;
    }

    public function testScenarioRuns(): void
    {
        $out = $this->scenario(PDO::class);
        self::assertGreaterThan(90, \count($out));
        self::assertSame('firebird', $out['driver']);
    }

    /** @return array<string,mixed> */
    private function charsets(string $class): array
    {
        $this->dbs[] = $db = Server::createDatabase('pdocs');
        $dsn = 'firebird:dbname=' . Server::name($db);
        $scenario = require \dirname(__DIR__) . '/scenarios/charsets.php';
        $extra = $class === PDO::class ? Server::auth() : [];
        return $scenario(static fn (string $cs) => new $class("$dsn;charset=$cs", Server::user(), Server::password(), $extra), Server::major());
    }

    /** Text read in each connection character set can be written back unchanged, and too long text is refused. */
    public function testCharsetsRoundTrip(): void
    {
        $out = $this->charsets(PDO::class);
        foreach ($out as $label => $value) {
            [$set, $step] = explode(' ', $label, 2);
            if ($step === 'write back') {
                self::assertSame(2, $value, $label);
            } elseif ($step === 'read utf8') {
                self::assertCount(2, $value, $label);
                self::assertSame(\array_slice($value[0], 1), \array_slice($value[1], 1), $label);
            } elseif ($step === 'too long' && $set !== 'UNICODE_FSS') {
                // a data exception: 22001, or 22000 from Firebird 2.5 and 3 for some sets. UNICODE_FSS is left out:
                // Firebird 2.5 and 3 count its length in bytes and take the value
                self::assertSame('PDOException', $value[0] ?? null, $label);
                self::assertStringStartsWith('22', (string) $value[1], $label);
            }
        }
    }

    /** The character set scenario through pdo_firebird and through this library must give the same results. */
    public function testSameCharsetResultsAsPdoFirebird(): void
    {
        if (!\extension_loaded('pdo_firebird')) {
            self::markTestSkipped('pdo_firebird is not loaded, nothing to compare with');
        }
        if (PHP_VERSION_ID < 80400) {
            // the pdo_firebird of PHP 8.3 and older pads CHAR columns of UNICODE_FSS differently
            self::markTestSkipped('The comparison is written for pdo_firebird of PHP 8.4 and later');
        }
        $ext = $this->charsets(\PDO::class);
        $pure = $this->charsets(PDO::class);
        $different = [];
        foreach ($ext as $label => $value) {
            if ($value !== ($pure[$label] ?? null)) {
                $different[$label] = ['pdo_firebird' => $value, 'firebird-pure' => $pure[$label] ?? null];
            }
        }
        self::assertSame([], $different, (string) json_encode($different, JSON_PRETTY_PRINT));
    }

    /** The same scenario through pdo_firebird and through this library must give the same results. */
    public function testSameResultsAsPdoFirebird(): void
    {
        if (!\extension_loaded('pdo_firebird')) {
            self::markTestSkipped('pdo_firebird is not loaded, nothing to compare with');
        }
        if (PHP_VERSION_ID < 80400) {
            // pdo_firebird was reworked in PHP 8.4 (transactions, Firebird 4 types); the scenario follows the new behaviour
            self::markTestSkipped('The comparison is written for pdo_firebird of PHP 8.4 and later');
        }
        $ext = $this->scenario(\PDO::class);
        $pure = $this->scenario(PDO::class);
        self::assertSame(array_keys($ext), array_keys($pure));
        $different = [];
        foreach ($ext as $label => $value) {
            if (serialize($value) !== serialize($pure[$label])) {
                $different[$label] = ['pdo_firebird' => $value, 'firebird-pure' => $pure[$label]];
            }
        }
        self::assertSame([], $different, (string) json_encode($different, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRETTY_PRINT));
    }
}
