<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\PDO;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

/**
 * Legacy_Auth logins. They need a server with Legacy_Auth switched on, named by FB_LEGACY_HOST (port FB_PORT), with
 *   AuthServer = Srp256, Srp, Legacy_Auth
 *   UserManager = Srp, Legacy_UserManager
 *   WireCrypt = Enabled
 * The test adds a user that exists only for Legacy_Auth and removes it again.
 */
final class LegacyAuthTest extends TestCase
{
    private static string $user;
    private const PASSWORD = 'legacypw';

    private static string $host;
    private static string $db;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('FB_LEGACY_HOST');
        if (!$host) {
            self::markTestSkipped('FB_LEGACY_HOST names no server with Legacy_Auth');
        }
        self::$host = $host;
        // a name of its own, so that test runs on the same server do not collide
        self::$user = 'FBPURE_L_' . strtoupper(bin2hex(random_bytes(4)));
        $path = rtrim(getenv('FB_DIR') ?: '/var/lib/firebird/data', '/') . '/legacy_' . bin2hex(random_bytes(5)) . '.fdb';
        $c = new Connection(Server::options($path, ['host' => $host, 'create' => true]));
        self::$db = $path;
        self::sysdbaExec($c, 'create user ' . self::$user . " password '" . self::PASSWORD . "' using plugin Legacy_UserManager");
        $c->close();
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$db)) {
            return;
        }
        $c = new Connection(Server::options(self::$db, ['host' => self::$host]));
        self::sysdbaExec($c, 'drop user ' . self::$user . ' using plugin Legacy_UserManager');
        $c->dropDatabase();
    }

    private static function sysdbaExec(Connection $c, string $sql): void
    {
        $tr = $c->startTransaction();
        $c->executeImmediate($tr, $sql);
        $c->commit($tr);
    }

    /** @param array<string,mixed> $extra */
    private static function connect(array $extra = [], bool $service = false): Connection
    {
        return new Connection($extra + [
            'host' => self::$host,
            'port' => Server::port(),
            'database' => $service ? 'service_mgr' : self::$db,
            'user' => self::$user,
            'password' => self::PASSWORD,
            'timeout' => 30,
            'service' => $service,
        ]);
    }

    private static function authMethod(Connection $c): array
    {
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select mon$auth_method, current_user from mon$attachments where mon$attachment_id = current_connection');
        $st->execute($tr);
        $row = $st->fetch();
        $c->commit($tr);
        return array_map('trim', $row);
    }

    public function testLegacyFirst(): void
    {
        $c = self::connect(['authPlugin' => 'Legacy_Auth']);
        $this->assertSame('Legacy_Auth', $c->authPlugin);
        $this->assertNull($c->cryptPlugin, 'Legacy_Auth has no session key, so no wire encryption');
        $this->assertSame(['Legacy_Auth', self::$user], self::authMethod($c));
        $c->close();
    }

    /** The server tries Srp first, which fails for this user, and goes on with Legacy_Auth. */
    public function testServerFallsBack(): void
    {
        foreach ([true, false] as $wireCrypt) {
            $c = self::connect(['authPlugin' => 'Srp256,Srp,Legacy_Auth', 'wireCrypt' => $wireCrypt]);
            $this->assertSame('Legacy_Auth', $c->authPlugin);
            $this->assertSame(['Legacy_Auth', self::$user], self::authMethod($c));
            $c->close();
        }
    }

    public function testSrpUserWithTheList(): void
    {
        $c = new Connection(Server::options(self::$db, ['host' => self::$host, 'authPlugin' => 'Srp256,Srp,Legacy_Auth']));
        $this->assertSame('Srp256', $c->authPlugin);
        $this->assertNotNull($c->cryptPlugin);
        $this->assertSame('Srp256', self::authMethod($c)[0]);
        $c->close();
    }

    public function testNotOfferedByDefault(): void
    {
        $this->expectLoginFailure(fn () => self::connect());
    }

    public function testWrongPassword(): void
    {
        $this->expectLoginFailure(fn () => self::connect(['authPlugin' => 'Legacy_Auth', 'password' => 'wrong']));
    }

    /** Like the DES crypt() it is built on, Legacy_Auth uses the first 8 characters of the password. */
    public function testOnlyEightCharactersCount(): void
    {
        $c = self::connect(['authPlugin' => 'Legacy_Auth', 'password' => self::PASSWORD . '-ignored']);
        $this->assertSame('Legacy_Auth', $c->authPlugin);
        $c->close();
    }

    public function testEncryptionRequired(): void
    {
        $this->expectException(FirebirdException::class);
        $this->expectExceptionMessage('Wire encryption was required');
        self::connect(['authPlugin' => 'Legacy_Auth', 'wireCrypt' => 'required']);
    }

    public function testService(): void
    {
        foreach (['Legacy_Auth', 'Srp256,Srp,Legacy_Auth'] as $plugins) {
            $c = self::connect(['authPlugin' => $plugins], true);
            $this->assertSame('Legacy_Auth', $c->authPlugin);
            $c->close();
        }
    }

    public function testPdo(): void
    {
        $db = new PDO('firebird:dbname=' . self::$host . '/' . Server::port() . ':' . self::$db, self::$user, self::PASSWORD, [
            'authPlugin' => 'Legacy_Auth',
        ]);
        $this->assertSame('Legacy_Auth', rtrim((string) $db->query('select mon$auth_method from mon$attachments where mon$attachment_id = current_connection')->fetchColumn()));
    }

    public function testUnknownPlugin(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::connect(['authPlugin' => 'Srp256,Win_Sspi']);
    }

    private function expectLoginFailure(callable $connect): void
    {
        try {
            $connect();
            $this->fail('The login should fail');
        } catch (FirebirdException $e) {
            $this->assertContains(335544472, $e->gdsCodes, $e->getMessage());
        }
    }
}
