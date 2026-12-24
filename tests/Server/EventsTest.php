<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Connection::listen() and POST_EVENT. */
final class EventsTest extends TestCase
{
    private static string $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('events');
    }

    public static function tearDownAfterClass(): void
    {
        Server::dropDatabase(self::$db);
    }

    private static function connect(array $extra = []): Connection
    {
        return new Connection(Server::options(self::$db, $extra));
    }

    /** Post in a transaction of its own; without $commit, return the open transaction. */
    private static function post(Connection $c, string $name, int $times = 1, bool $commit = true): int
    {
        $tr = $c->startTransaction();
        for ($i = 0; $i < $times; $i++) {
            $c->executeImmediate($tr, "execute block as begin post_event '$name'; end");
        }
        if ($commit) {
            $c->commit($tr);
        }
        return $tr;
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function connections(): iterable
    {
        yield 'default' => [[]];
        yield 'compressed' => [['wireCompression' => true]];
        yield 'protocol 13' => [['maxProtocol' => 13]];
    }

    #[DataProvider('connections')]
    public function testCounts(array $options): void
    {
        $poster = self::connect();
        self::post($poster, 'a');
        $c = self::connect($options);
        $ev = $c->listen(['a', 'b']);
        self::assertSame([], $ev->poll(), 'a post made before listen() was reported');

        self::post($poster, 'a', 2);
        self::assertSame(['a' => 2], $ev->wait(10));
        self::assertSame([], $ev->poll());

        // nothing is sent before the commit
        $tr = self::post($poster, 'b', 1, false);
        $t = hrtime(true) / 1e9;
        self::assertNull($ev->wait(0.3));
        self::assertGreaterThan(0.25, hrtime(true) / 1e9 - $t);
        $poster->commit($tr);
        self::assertSame(['b' => 1], $ev->wait(10));

        // the main connection works between notifications
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select 7 from rdb$database');
        $st->execute($tr);
        self::assertSame(7, $st->fetch()[0]);
        $st->free();
        $c->commit($tr);

        // a connection hears its own posts
        self::post($c, 'a');
        self::assertSame(['a' => 1], $ev->wait(10));

        $ev->close();
        self::assertFalse($ev->isOpen());
        $c->close();
        $poster->close();
    }

    public function testNoPostIsLostWhileNotWaiting(): void
    {
        $poster = self::connect();
        $c = self::connect();
        $ev = $c->listen(['many']);
        $sum = 0;
        for ($i = 0; $i < 50; $i++) {
            self::post($poster, 'many');
            $sum += $ev->poll()['many'] ?? 0;
        }
        while ($sum < 50 && ($p = $ev->wait(10)) !== null) {
            $sum += $p['many'];
        }
        self::assertSame(50, $sum);
        self::assertNull($ev->wait(0.2));
        $c->close();
        $poster->close();
    }

    public function testSeveralSets(): void
    {
        $poster = self::connect();
        $c = self::connect();
        $one = $c->listen(['x', 'y']);
        $two = $c->listen(['y', 'z']);
        self::post($poster, 'y');
        self::assertSame(['y' => 1], $two->wait(10));
        self::assertSame(['y' => 1], $one->wait(10));
        $one->close();
        self::post($poster, 'y');
        self::assertSame(['y' => 1], $two->wait(10));
        $c->close();
        $poster->close();
        $this->expectException(\LogicException::class);
        $one->wait(0);
    }

    public function testSignalEndsTheWait(): void
    {
        if (!\function_exists('pcntl_alarm')) {
            self::markTestSkipped('Needs ext-pcntl');
        }
        $c = self::connect();
        $ev = $c->listen(['never']);
        pcntl_async_signals(true);
        $ran = false;
        pcntl_signal(SIGALRM, static function () use (&$ran): void {
            $ran = true;
        });
        try {
            pcntl_alarm(1);
            self::assertNull($ev->wait());
            self::assertTrue($ran);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals(false);
        }
        $c->close();
    }

    /** When the second connection cannot be made, the first one stays usable at once. */
    public function testSecondConnectionFails(): void
    {
        if (Server::major() < 3) {
            // the server waits for the event connection that never comes, and answers nothing else meanwhile
            self::markTestSkipped('Firebird 2.5 blocks the connection when the event connection fails');
        }
        $c = self::connect(['timeout' => 20]);
        $host = new \ReflectionProperty($c, 'host');
        $real = $host->getValue($c);
        // an address where nothing listens: not the server's own, as when the tests reach it through a published port
        $host->setValue($c, $real === '127.0.0.1' ? '127.0.0.2' : '127.0.0.1');
        try {
            $c->listen(['a']);
            self::fail('listen() worked without a server');
        } catch (FirebirdException $e) {
            self::assertStringStartsWith('08', $e->sqlState);
        }
        $t = hrtime(true) / 1e9;
        $host->setValue($c, $real);
        self::post($c, 'a');
        self::assertLessThan(5, hrtime(true) / 1e9 - $t);
        $ev = $c->listen(['a']);
        self::post($c, 'a');
        self::assertSame(['a' => 1], $ev->wait(10));
        $c->close();
    }

    /** @return iterable<string,array{0:list<string>}> */
    public static function badNames(): iterable
    {
        yield 'none' => [[]];
        yield 'empty name' => [['']];
        yield 'long name' => [[str_repeat('n', 128)]];
        yield 'too many' => [array_map(static fn ($i) => "e$i", range(1, 16))];
    }

    #[DataProvider('badNames')]
    public function testBadNames(array $names): void
    {
        $c = self::connect();
        $this->expectException(\InvalidArgumentException::class);
        try {
            $c->listen($names);
        } finally {
            $c->close();
        }
    }
}
