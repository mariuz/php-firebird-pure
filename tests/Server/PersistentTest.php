<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\PDO;
use FirebirdPure\Ibase\Runtime;
use FirebirdPure\Pool;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

/** PDO with ATTR_PERSISTENT and ibase_pconnect(), compared with pdo_firebird and php-firebird where they are loaded. */
final class PersistentTest extends TestCase
{
    /** The results tests/scenarios/persistent.php gives with pdo_firebird and php-firebird (PHP 8.6, Firebird 5) */
    private const EXPECTED = [
        'pdo attribute' => [true, false],
        'pdo reused after unset' => true,
        'pdo open transaction rolled back' => [0, false],
        'pdo two at once share' => true,
        'pdo "1" persistent, "0" not' => [true, false],
        'pdo named set' => [false, true],
        'pdo not persistent' => false,
        'pdo autocommit kept' => 1,
        'ibase close' => true,
        'ibase closed link' => 'ibase_query(): supplied resource is not a valid Firebird/InterBase link resource',
        'ibase reused after close' => true,
        'ibase default committed, others rolled back' => [3],
        'ibase_connect gives the same link' => [true, true],
        'ibase_connect takes the closed persistent one' => true,
        'ibase plain link really closed' => true,
    ];

    /** @return array<string,mixed> */
    private function scenario(bool $withExtensions): array
    {
        $db = Server::createDatabase('persist');
        try {
            $php = escapeshellarg(PHP_BINARY);
            if (!$withExtensions && (\extension_loaded('interbase') || \extension_loaded('pdo_firebird'))) {
                $php .= ' -n';
                foreach (['gmp', 'bcmath', 'openssl', 'pdo'] as $ext) {
                    if (\extension_loaded($ext) && is_file(\ini_get('extension_dir') . "/$ext." . PHP_SHLIB_SUFFIX)) {
                        $php .= ' -d extension=' . $ext;
                    }
                }
            }
            $text = (string) shell_exec($php . ' ' . escapeshellarg(\dirname(__DIR__) . '/scenarios/persistent.php') . ' '
                . escapeshellarg($withExtensions ? 'ext' : 'pure') . ' ' . escapeshellarg(Server::name($db)) . ' '
                . escapeshellarg(Server::user()) . ' ' . escapeshellarg(Server::password()) . ' 2>&1');
            $out = json_decode($text, true);
            self::assertIsArray($out, "The scenario did not finish:\n" . substr($text, 0, 3000));
            unset($out['implementation']);
            return $out;
        } finally {
            Server::dropDatabase($db);
        }
    }

    public function testSameAsTheExtensions(): void
    {
        if (\extension_loaded('interbase') && !\function_exists('shell_exec')) {
            self::markTestSkipped('Needs shell_exec to run without the extensions');
        }
        $out = $this->scenario(false);
        // pdo_firebird shares the transaction state of two persistent PDO objects open at once; here each has its own
        self::assertSame(self::EXPECTED, $out);
        // with a Firebird 2.5 server, pdo_firebird 8.6 cannot use a persistent connection again ("invalid database handle")
        if (\extension_loaded('interbase') && \extension_loaded('pdo_firebird') && PHP_VERSION_ID >= 80400 && Server::major() >= 3) {
            self::assertSame($this->scenario(true), $out);
        }
    }

    public function testDeadConnectionIsReplaced(): void
    {
        $db = Server::createDatabase('persist');
        try {
            $dsn = 'firebird:dbname=' . Server::name($db);
            $open = static fn (array $o = []): PDO => new PDO($dsn, Server::user(), Server::password(), $o + [\PDO::ATTR_PERSISTENT => true] + Server::auth());
            $a = $open();
            $conn = $a->getConnection();
            self::assertTrue(Pool::holds($conn));
            $conn->close(); // as if the server had dropped it
            $b = $open();
            self::assertNotSame($conn, $b->getConnection());
            self::assertSame('1', (string) $b->query('select 1 from rdb$database')->fetchColumn());
            self::assertFalse(Pool::holds($conn));
            // other options, another connection
            $c = $open([PDO::ATTR_TIMEOUT => 7]);
            self::assertNotSame($b->getConnection(), $c->getConnection());
            $count = Pool::count();
            unset($a, $b, $c);
            self::assertSame($count, Pool::count(), 'connections stay in the pool');
        } finally {
            Pool::closeAll();
            self::assertSame(0, Pool::count());
            Server::dropDatabase($db);
        }
    }

    public function testDropDatabaseForgetsTheConnection(): void
    {
        // firebird_* are this library's functions also where php-firebird is loaded
        $db = Server::createDatabase('persist');
        $saved = Runtime::$connectionOptions;
        Runtime::$connectionOptions = Server::auth() + $saved;
        try {
            $link = firebird_pconnect(Server::name($db), Server::user(), Server::password());
        } finally {
            Runtime::$connectionOptions = $saved;
        }
        $conn = $link->conn;
        self::assertTrue(Pool::holds($conn));
        self::assertTrue(firebird_drop_db($link));
        self::assertFalse(Pool::holds($conn));
        self::assertFalse($conn->isOpen());
    }
}
