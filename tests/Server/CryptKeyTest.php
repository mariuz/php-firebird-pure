<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\PDO;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

/**
 * Encrypted databases whose key the server asks the client for (the cryptKey option). They need a server named by
 * FB_CRYPT_HOST (port FB_PORT) with the example plugins of Firebird, DbCrypt_example and CryptKeyHolder_example, and
 *   KeyHolderPlugin = CryptKeyHolder_example
 * The key of DbCrypt_example is one byte.
 */
final class CryptKeyTest extends TestCase
{
    private const KEY = "\x5a";

    private static string $host;
    private static string $db;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('FB_CRYPT_HOST');
        if (!$host) {
            self::markTestSkipped('FB_CRYPT_HOST names no server with the example encryption plugins');
        }
        self::$host = $host;
        $path = rtrim(getenv('FB_DIR') ?: '/var/lib/firebird/data', '/') . '/crypt_' . bin2hex(random_bytes(5)) . '.fdb';
        $c = new Connection(Server::options($path, ['host' => $host, 'create' => true, 'cryptKey' => self::KEY]));
        self::$db = $path;
        foreach (['create table t (v varchar(20))', "insert into t values ('secret')", 'alter database encrypt with "DbCrypt_example"'] as $sql) {
            $tr = $c->startTransaction();
            $c->executeImmediate($tr, $sql);
            $c->commit($tr);
        }
        // a small database is encrypted at once, but slower when the server is busy; wait until it says it is done
        for ($i = 0; $i < 300 && self::cryptPage($c) !== 0; $i++) {
            usleep(100000);
        }
        $c->close();
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$db)) {
            (new Connection(self::options(['cryptKey' => self::KEY])))->dropDatabase();
        }
    }

    private static function cryptPage(Connection $c): int
    {
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select mon$crypt_page from mon$database');
        $st->execute($tr);
        $page = (int) $st->fetch()[0];
        $c->commit($tr);
        return $page;
    }

    /** @param array<string,mixed> $extra */
    private static function options(array $extra = []): array
    {
        return Server::options(self::$db, $extra + ['host' => self::$host]);
    }

    private static function read(Connection $c): string
    {
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select v from t');
        $st->execute($tr);
        $v = $st->fetch()[0];
        $c->commit($tr);
        $c->close();
        return $v;
    }

    public function testKeyAsString(): void
    {
        $this->assertSame('secret', self::read(new Connection(self::options(['cryptKey' => self::KEY]))));
    }

    public function testKeyFromCallable(): void
    {
        $calls = [];
        $c = new Connection(self::options(['cryptKey' => function (string $data, int $maxLength) use (&$calls): string {
            $calls[] = [$data, $maxLength];
            return self::KEY;
        }]));
        $this->assertSame([['', 1]], $calls, 'the example key holder sends no data and wants one byte');
        $this->assertSame('secret', self::read($c));
    }

    /** Protocol 13 has no length of the answer, the others have; also with compression. */
    public function testProtocolsAndWire(): void
    {
        foreach ([['maxProtocol' => 13], ['maxProtocol' => 15], ['wireCompression' => true]] as $extra) {
            $c = new Connection(self::options($extra + ['cryptKey' => self::KEY]));
            $this->assertSame('secret', self::read($c), json_encode($extra));
        }
    }

    public function testNoKey(): void
    {
        try {
            new Connection(self::options());
            $this->fail('The attach should fail without the key');
        } catch (FirebirdException $e) {
            $this->assertContains(335544382, $e->gdsCodes); // the plugin's message
            $this->assertStringContainsString('Crypt key not set', $e->getMessage());
        }
    }

    public function testWrongKey(): void
    {
        try {
            new Connection(self::options(['cryptKey' => "\x11"]));
            $this->fail('The attach should fail with a wrong key');
        } catch (FirebirdException $e) {
            $this->assertContains(335545108, $e->gdsCodes); // Invalid crypt key
        }
    }

    public function testPdo(): void
    {
        $db = new PDO('firebird:dbname=' . self::$host . '/' . Server::port() . ':' . self::$db, Server::user(), Server::password(), [
            'cryptKey' => self::KEY,
        ]);
        $this->assertSame('secret', $db->query('select v from t')->fetchColumn());
    }

    public function testInvalidOption(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Connection(self::options(['cryptKey' => 42]));
    }

    /** The server says the database is encrypted. */
    public function testEncryptionState(): void
    {
        $c = new Connection(self::options(['cryptKey' => self::KEY]));
        $this->assertSame(0, self::cryptPage($c));
        $tr = $c->startTransaction();
        try {
            $st = $c->prepare($tr, 'select mon$crypt_state from mon$database');
            $st->execute($tr);
            $this->assertSame(1, (int) $st->fetch()[0], 'mon$crypt_state 1: encrypted'); // Firebird 4 and later
        } catch (FirebirdException $e) {
            $this->assertStringContainsString('MON$CRYPT_STATE', $e->getMessage()); // Firebird 3 has no such column
        }
        $c->close();
    }
}
