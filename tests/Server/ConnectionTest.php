<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    private static string $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('conn');
    }

    public static function tearDownAfterClass(): void
    {
        Server::dropDatabase(self::$db);
    }

    public function testAttachAndInfo(): void
    {
        $c = new Connection(Server::options(self::$db));
        self::assertTrue($c->isOpen());
        self::assertSame(Server::major(), Server::majorOf($c->serverVersion()));
        self::assertGreaterThanOrEqual(min(Server::major() >= 3 ? 13 : 12, Server::maxProtocol()), $c->protocol);
        self::assertContains($c->authPlugin, Server::major() >= 3 ? ['Srp256', 'Srp'] : ['Legacy_Auth']);
        self::assertTrue($c->ping());
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select current_user from rdb$database');
        $st->execute($tr);
        self::assertSame([strtoupper(Server::user())], $st->fetch());
        $c->commit($tr);
        $c->close();
        self::assertFalse($c->isOpen());
    }

    public static function plugins(): array
    {
        return [
            'Srp256' => [['authPlugin' => 'Srp256'], 3],
            'Srp' => [['authPlugin' => 'Srp'], 3],
            'Arc4' => [['cryptPlugin' => 'Arc4'], 3],
            'ChaCha' => [['cryptPlugin' => 'ChaCha'], 4],
            'ChaCha64' => [['cryptPlugin' => 'ChaCha64'], 4],
        ];
    }

    /** The server may switch the authentication plugin (Firebird 3 has Srp only by default); the login must still work. */
    #[DataProvider('plugins')]
    public function testPlugins(array $options, int $since): void
    {
        if (Server::major() < $since) {
            self::markTestSkipped('Firebird ' . Server::major() . ' does not have this plugin');
        }
        try {
            $c = new Connection(Server::options(self::$db, $options));
        } catch (FirebirdException $e) {
            // a forced encryption plugin must never end in a session in clear
            if (isset($options['cryptPlugin']) && self::serverEncryption() === null) {
                self::assertStringContainsString('encryption was required', $e->getMessage());
                return;
            }
            throw $e;
        }
        if (isset($options['cryptPlugin'])) {
            self::assertSame($options['cryptPlugin'], $c->cryptPlugin);
        }
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select first 300 rdb$field_name from rdb$relation_fields');
        $st->execute($tr);
        self::assertCount(300, $st->fetchAll());
        $c->rollback($tr);
        $c->close();
    }

    public function testWrongPassword(): void
    {
        try {
            new Connection(Server::options(self::$db, ['password' => 'not-the-password']));
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame('28000', $e->sqlState);
            self::assertSame(-902, $e->sqlCode);
            self::assertSame(335544472, $e->gdsCode());
        }
    }

    public function testMissingDatabase(): void
    {
        try {
            new Connection(Server::options('/no/such/dir/x.fdb'));
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame('08001', $e->sqlState);
            self::assertSame(-902, $e->sqlCode);
        }
    }

    public function testNothingListening(): void
    {
        $this->expectException(\Throwable::class);
        @new Connection(['host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'user' => 'a', 'password' => 'b', 'timeout' => 3]);
    }

    /** SRP with ext-bcmath instead of ext-gmp: a separate process, because the choice is made once. */
    public function testLoginWithBcmath(): void
    {
        if (!\extension_loaded('bcmath')) {
            self::markTestSkipped('ext-bcmath is not loaded');
        }
        $code = 'require $argv[1]; $c = new FirebirdPure\Connection(json_decode($argv[2], true));'
            . ' echo FirebirdPure\Wire\BigInt::backend(), " ", $c->isOpen() ? "open" : "closed";';
        // an argument list and an environment, not a shell command line, so that it runs on Windows too
        $p = proc_open([PHP_BINARY, '-r', $code, \dirname(__DIR__, 2) . '/src/autoload.php', json_encode(Server::options(self::$db))],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, ['FBPURE_BIGINT' => 'bcmath'] + getenv());
        $out = stream_get_contents($pipes[1]);
        proc_close($p);
        self::assertSame('bcmath open', $out);
    }

    /** The encryption plugin a default connection gets, null when the server has WireCrypt = Disabled */
    private static function serverEncryption(): ?string
    {
        $c = new Connection(Server::options(self::$db));
        $name = $c->cryptPlugin;
        $c->close();
        return $name;
    }

    public function testRequiredEncryption(): void
    {
        if (self::serverEncryption() === null) {
            $this->expectException(FirebirdException::class);
            $this->expectExceptionMessage('encryption was required');
        }
        $c = new Connection(Server::options(self::$db, ['wireCrypt' => 'required']));
        self::assertNotNull($c->cryptPlugin);
        $c->close();
    }

    /** Firebird 2.5 knows only Legacy_Auth, which is never offered unless named. */
    /**
     * Protocols 10 and 11, those of Firebird 2.0 and 2.1, which Firebird 2.5 still accepts. 10 has no lazy send, so
     * prepare and the first read of a BLOB each take a round trip of their own; neither has cancel.
     */
    public function testOldProtocols(): void
    {
        if (Server::major() >= 3) {
            self::markTestSkipped('Only for Firebird 2.5');
        }
        foreach ([10 => false, 11 => true] as $version => $lazy) {
            $c = new Connection(Server::options(self::$db, ['maxProtocol' => $version]));
            self::assertSame([$version, $lazy, 'Legacy_Auth'], [$c->protocol, $c->lazySend, $c->authPlugin]);
            $tr = $c->startTransaction();
            $blob = $c->writeBlob($tr, str_repeat('x', 100000));
            self::assertSame(100000, \strlen($c->readBlob($tr, $blob)));
            $st = $c->prepare($tr, 'select cast(? as integer) + 1 as n from rdb$database where 1 = ?');
            $st->execute($tr, [41, 1]);
            self::assertSame([[42]], $st->fetchAll());
            $st->execute($tr, [41, 2]);
            self::assertSame([], $st->fetchAll());
            $st->free();
            try {
                $c->prepare($tr, 'select nothing from nowhere');
                self::fail('no exception');
            } catch (FirebirdException $e) {
                self::assertSame(-204, $e->sqlCode);
            }
            try {
                $c->cancel();
                self::fail('no exception');
            } catch (FirebirdException $e) {
                self::assertSame([335544378], $e->gdsCodes);
            }
            $c->commit($tr);
            self::assertTrue($c->ping());
            $c->close();
        }
    }

    public function testFirebird25NeedsLegacyAuth(): void
    {
        if (Server::major() >= 3) {
            self::markTestSkipped('Only for Firebird 2.5');
        }
        try {
            new Connection(Server::options(self::$db, ['authPlugin' => 'Srp256']));
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame('28000', $e->sqlState);
            self::assertStringContainsString('Legacy_Auth', $e->getMessage());
        }
        $c = new Connection(Server::options(self::$db, ['authPlugin' => 'Srp256,Legacy_Auth']));
        self::assertSame([min(12, Server::maxProtocol()), 'Legacy_Auth', null, false], [$c->protocol, $c->authPlugin, $c->cryptPlugin, $c->compressed]);
        try {
            new Connection(Server::options(self::$db, ['authPlugin' => 'Legacy_Auth', 'wireCrypt' => 'required']));
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertStringContainsStringIgnoringCase('encrypt', $e->getMessage());
        }
        $c->close();
    }

    public static function authPlugins(): array
    {
        return [['Srp256'], ['Srp']];
    }

    /** Against a server with WireCrypt = Required the refusal is checked, otherwise an unencrypted session. */
    #[DataProvider('authPlugins')]
    public function testWithoutWireEncryption(string $authPlugin): void
    {
        if (Server::major() < 3) {
            self::markTestSkipped('Firebird 2.5 has no Srp');
        }
        try {
            $c = new Connection(Server::options(self::$db, ['wireCrypt' => false, 'authPlugin' => $authPlugin]));
        } catch (FirebirdException $e) {
            self::assertStringContainsStringIgnoringCase('encrypt', $e->getMessage());
            return;
        }
        self::assertNull($c->cryptPlugin);
        try {
            new Connection(Server::options(self::$db, ['wireCrypt' => false, 'authPlugin' => $authPlugin, 'password' => 'wrong']));
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame('28000', $e->sqlState);
        }
        $tr = $c->startTransaction();
        $data = random_bytes(200000);
        self::assertSame(md5($data), md5($c->readBlob($tr, $c->writeBlob($tr, $data))));
        $c->commit($tr);
        $c->close();
    }

    public static function charsets(): array
    {
        return [
            ['WIN1252', "caf\xe9 \x80", 'café €'],
            ['ISO8859_1', "caf\xe9", 'café'],
            ['WIN1250', "\xbf\xf3\xb3\xe6", 'żółć'],
            ['WIN1251', "\xcf\xf0\xe8", 'При'],
        ];
    }

    /** Text goes in and comes out in the connection character set; the server converts. */
    #[DataProvider('charsets')]
    public function testConnectionCharsets(string $charset, string $bytes, string $utf8): void
    {
        $c = new Connection(Server::options(self::$db, ['charset' => $charset]));
        $u = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        $c->executeImmediate($tr, "recreate table cs_$charset (s varchar(20) character set utf8, c char(8) character set utf8)");
        $c->commit($tr);
        $tr = $c->startTransaction();
        $c->prepare($tr, "insert into cs_$charset values (?, ?)")->execute($tr, [$bytes, $bytes]);
        $st = $c->prepare($tr, "select s, c from cs_$charset");
        $st->execute($tr);
        $row = $st->fetch();
        self::assertSame([bin2hex($bytes), bin2hex(str_pad($bytes, 8))], array_map('bin2hex', $row));
        $c->commit($tr);
        $tr = $u->startTransaction();
        $st = $u->prepare($tr, "select s from cs_$charset");
        $st->execute($tr);
        self::assertSame([$utf8], $st->fetch());
        $u->rollback($tr);
        $u->close();
        $c->close();
    }

    public function testCreateAndDrop(): void
    {
        $path = Server::createDatabase('drop');
        $c = new Connection(Server::options($path));
        $c->dropDatabase();
        self::assertFalse($c->isOpen());
        $this->expectException(FirebirdException::class);
        new Connection(Server::options($path));
    }
}
