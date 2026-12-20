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
        self::assertGreaterThanOrEqual(13, $c->protocol);
        self::assertContains($c->authPlugin, ['Srp256', 'Srp']);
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
        $c = new Connection(Server::options(self::$db, $options));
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
        $cmd = 'FBPURE_BIGINT=bcmath ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' '
            . escapeshellarg(\dirname(__DIR__, 2) . '/src/autoload.php') . ' ' . escapeshellarg(json_encode(Server::options(self::$db))) . ' 2>&1';
        self::assertSame('bcmath open', shell_exec($cmd));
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
