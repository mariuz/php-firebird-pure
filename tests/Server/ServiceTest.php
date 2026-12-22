<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\Service;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The services API. */
final class ServiceTest extends TestCase
{
    private const ROWS = 20000;

    private static string $db;
    /** @var list<string> databases to drop */
    private array $made = [];
    /** @var list<string> files to delete here */
    private array $files = [];

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('svc');
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        $c->executeImmediate($tr, 'create table t (id integer not null primary key, s varchar(200) character set octets)');
        $c->commit($tr);
        $tr = $c->startTransaction();
        // random bytes, so that the backup is larger than several blocks of the wire protocol
        $c->executeImmediate($tr, 'execute block as declare i integer = 0; begin while (i < ' . self::ROWS . ') do begin
            insert into t values (:i, gen_uuid() || gen_uuid() || gen_uuid() || gen_uuid()); i = i + 1; end end');
        $c->commit($tr);
        $c->close();
    }

    public static function tearDownAfterClass(): void
    {
        Server::dropDatabase(self::$db);
    }

    protected function tearDown(): void
    {
        foreach ($this->made as $db) {
            Server::dropDatabase($db);
        }
        foreach ($this->files as $f) {
            @unlink($f);
        }
    }

    private static function service(array $extra = []): Service
    {
        if (Server::major() < 3 && isset($extra['authPlugin'])) {
            self::markTestSkipped('Firebird 2.5 has no Srp');
        }
        $o = Server::options('', $extra);
        unset($o['database']);
        return new Service($o);
    }

    private function newPath(string $suffix = '.fdb'): string
    {
        return \dirname(self::$db) . '/svc2_' . bin2hex(random_bytes(5)) . $suffix;
    }

    private function localFile(): string
    {
        return $this->files[] = (string) tempnam(sys_get_temp_dir(), 'fbk');
    }

    /** Row count and a hash over all rows. */
    private static function content(string $db): array
    {
        $c = new Connection(Server::options($db));
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select id, s from t order by id');
        $st->execute($tr);
        $h = hash_init('sha256');
        for ($n = 0; ($row = $st->fetch()) !== null; $n++) {
            hash_update($h, $row[0] . ':' . bin2hex($row[1]) . "\n");
        }
        $st->free();
        $c->commit($tr);
        $c->close();
        return [$n, hash_final($h)];
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function connections(): iterable
    {
        yield 'default' => [[]];
        yield 'compressed' => [['wireCompression' => true]];
        yield 'protocol 13, Srp' => [['maxProtocol' => 13, 'authPlugin' => 'Srp']];
    }

    #[DataProvider('connections')]
    public function testInformation(array $options): void
    {
        $s = self::service($options);
        self::assertSame(Server::major(), Server::majorOf($s->serverVersion()));
        self::assertStringContainsString('Firebird', $s->implementation());
        self::assertMatchesRegularExpression('/security\d\.fdb$/i', $s->securityDatabase());
        $c = new Connection(Server::options(self::$db));
        $d = $s->databases();
        self::assertContains(self::$db, $d['names']);
        self::assertGreaterThanOrEqual(1, $d['attachments']);
        self::assertCount($d['databases'], $d['names']);
        $c->close();
        self::assertStringContainsString('Page size', $s->statistics(self::$db));
        self::assertTrue($s->isOpen());
        $s->close();
        self::assertFalse($s->isOpen());
    }

    public function testBackupAndRestoreOnTheServer(): void
    {
        $s = self::service();
        $fbk = $this->newPath('.fbk');
        $report = '';
        $s->backup(self::$db, $fbk, 0, function (string $text) use (&$report): void {
            $report .= $text;
        });
        self::assertStringContainsString('gbak:', $report);
        self::assertStringContainsString(self::ROWS . ' records written', $report);

        $this->made[] = $db = $this->newPath();
        $s->restore($fbk, $db, Service::RES_CREATE, 16384);
        self::assertSame(self::content(self::$db), self::content($db));
        self::assertMatchesRegularExpression('/Page size\s+16384/', $s->statistics($db));

        try {
            $s->restore($fbk, $db);
            self::fail('The restore overwrote a database');
        } catch (FirebirdException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }
        // the connection is still good after an error
        $s->restore($fbk, $db, Service::RES_REPLACE);
        self::assertSame(self::ROWS, self::content($db)[0]);
        $s->close();
    }

    #[DataProvider('connections')]
    public function testBackupAndRestoreFromHere(array $options): void
    {
        $s = self::service($options);
        $file = $this->localFile();
        $bytes = $s->backupTo(self::$db, $file);
        clearstatcache();
        self::assertSame($bytes, filesize($file));
        self::assertGreaterThan(self::ROWS * 64, $bytes);
        $this->made[] = $db = $this->newPath();
        $s->restoreFrom($file, $db);
        self::assertSame(self::content(self::$db), self::content($db));
        self::assertNotSame('', $s->serverVersion());
        $s->close();
    }

    public function testRestoreOfABrokenFileFails(): void
    {
        $s = self::service();
        $file = $this->localFile();
        $s->backupTo(self::$db, $file);
        file_put_contents($file, substr((string) file_get_contents($file), 0, 300000));
        $this->made[] = $db = $this->newPath();
        $this->expectException(FirebirdException::class);
        $s->restoreFrom($file, $db);
    }

    public function testErrors(): void
    {
        $s = self::service();
        try {
            $s->backup($this->newPath(), $this->newPath('.fbk'));
            self::fail('A missing database was backed up');
        } catch (FirebirdException $e) {
            self::assertStringContainsString('No such file', $e->getMessage());
        }
        self::assertNotSame('', $s->serverVersion());
        $s->close();
        $this->expectException(FirebirdException::class);
        self::service(['password' => 'wrong ' . bin2hex(random_bytes(4))]);
    }

    public function testUsers(): void
    {
        $s = self::service();
        $name = 'PURE_' . strtoupper(bin2hex(random_bytes(5)));
        $find = static function () use ($s, $name): ?array {
            foreach ($s->users() as $u) {
                if ($u['user'] === $name) {
                    return $u;
                }
            }
            return null;
        };
        $login = static function (string $password) use ($name): bool {
            try {
                (new Connection(['user' => $name, 'password' => $password] + Server::options(self::$db)))->close();
                return true;
            } catch (FirebirdException $e) {
                return false;
            }
        };
        self::assertContains('SYSDBA', array_column($s->users(), 'user'));
        $first = bin2hex(random_bytes(8));
        $second = bin2hex(random_bytes(8));
        $s->addUser($name, $first, 'Zoë', null, 'Test');
        try {
            $u = $find();
            self::assertSame(['Zoë', '', 'Test', false], [$u['first'], $u['middle'], $u['last'], $u['admin']]);
            self::assertTrue($login($first));
            $s->modifyUser($name, null, null, 'M.', null, true);
            $u = $find();
            self::assertSame(['Zoë', 'M.', 'Test', true], [$u['first'], $u['middle'], $u['last'], $u['admin']]);
            self::assertTrue($login($first), 'the password changed');
            $s->modifyUser($name, $second);
            self::assertTrue($login($second));
            self::assertFalse($login($first));
            try {
                $s->addUser($name, $first);
                self::fail('The user was added twice');
            } catch (FirebirdException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        } finally {
            $s->deleteUser($name);
        }
        self::assertNull($find());
        $s->close();
    }

    public function testMaintenance(): void
    {
        $s = self::service();
        $this->made[] = $db = Server::createDatabase('svc3');
        $query = static function (string $sql) use ($db): array {
            $c = new Connection(Server::options($db));
            $tr = $c->startTransaction();
            $st = $c->prepare($tr, $sql);
            $st->execute($tr);
            $row = $st->fetch();
            $st->free();
            $c->commit($tr);
            $c->close();
            return $row;
        };
        $s->setSweepInterval($db, 12345);
        $s->setPageBuffers($db, 321);
        $s->setForcedWrites($db, false);
        self::assertSame([12345, 321, 0], $query('select mon$sweep_interval, mon$page_buffers, mon$forced_writes from mon$database'));
        $s->setForcedWrites($db, true);
        self::assertSame([1], $query('select mon$forced_writes from mon$database'));
        $s->setReadOnly($db, true);
        self::assertSame([1], $query('select mon$read_only from mon$database'));
        $s->setReadOnly($db, false);
        $s->sweep($db);
        $s->repair($db, Service::RPR_VALIDATE | Service::RPR_FULL);
        self::assertStringContainsString('Validation', $s->validateOnline($db));

        $s->shutdown($db);
        try {
            $query('select 1 from rdb$database');
            self::fail('The database is open after shutdown()');
        } catch (FirebirdException $e) {
            self::assertStringContainsString('shutdown', $e->getMessage());
        }
        $s->online($db);
        self::assertSame([1], $query('select 1 from rdb$database'));
        $s->close();
    }

    public function testLog(): void
    {
        $s = self::service();
        $s->log();
        self::assertNotSame('', $s->serverVersion());
        $s->close();
    }
}
