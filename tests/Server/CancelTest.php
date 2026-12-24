<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Connection;
use FirebirdPure\FirebirdException;
use FirebirdPure\PDO;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

/** Statement and idle timeouts (Firebird 4+) and Connection::cancel(). */
final class CancelTest extends TestCase
{
    /** Runs for tens of seconds unless it is stopped; the work happens in the first fetch. */
    private const LONG = 'execute block returns (i bigint) as begin i = 0; while (i < 300000000) do i = i + 1; suspend; end';

    private static string $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = Server::createDatabase('cancel');
    }

    public static function tearDownAfterClass(): void
    {
        Server::dropDatabase(self::$db);
    }

    protected function tearDown(): void
    {
        if (\function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals(false);
        }
    }

    /** Run LONG and return the exception it ended with, and the seconds it took. */
    private static function runLong(Connection $c, int $tr, int $timeout = 0): array
    {
        $t = hrtime(true) / 1e9;
        try {
            $st = $c->prepare($tr, self::LONG);
            $st->timeout = $timeout;
            $st->execute($tr);
            $st->fetch();
        } catch (FirebirdException $e) {
            return [$e, hrtime(true) / 1e9 - $t];
        }
        self::fail('The statement was not stopped');
    }

    private static function selectOne(Connection $c, int $tr): array
    {
        $st = $c->prepare($tr, 'select 1 from rdb$database');
        $st->execute($tr);
        $row = $st->fetch();
        $st->free();
        return $row;
    }

    public function testStatementTimeout(): void
    {
        $c = new Connection(Server::options(self::$db));
        $tr = $c->startTransaction();
        if ($c->protocol < 16) {
            $st = $c->prepare($tr, self::LONG);
            $st->timeout = 300;
            try {
                $st->execute($tr);
                self::fail('no exception');
            } catch (FirebirdException $e) {
                self::assertSame('0A000', $e->sqlState);
            }
            try {
                $c->setStatementTimeout(300);
                self::fail('no exception');
            } catch (FirebirdException $e) {
                self::assertSame('0A000', $e->sqlState);
            }
            self::assertSame([1], self::selectOne($c, $tr));
            $c->close();
            self::markTestSkipped('Statement timeouts need Firebird 4; checked that they are refused');
        }

        // one statement
        [$e, $took] = self::runLong($c, $tr, 300);
        self::assertSame([335544794, 335545129], $e->gdsCodes, $e->getMessage());
        self::assertGreaterThanOrEqual(0.25, $took);
        self::assertLessThan(10, $took);
        self::assertSame([1], self::selectOne($c, $tr));

        // the whole attachment, then off again
        $c->setStatementTimeout(400);
        [$e, $took] = self::runLong($c, $tr);
        self::assertSame([335544794, 335545128], $e->gdsCodes, $e->getMessage());
        self::assertLessThan(10, $took);
        // the shorter of the two applies
        [$e] = self::runLong($c, $tr, 200);
        self::assertContains(335545129, $e->gdsCodes);
        $c->setStatementTimeout(0);
        $st = $c->prepare($tr, 'execute block returns (i bigint) as begin i = 0; while (i < 300000) do i = i + 1; suspend; end');
        $st->timeout = 60000;
        $st->execute($tr);
        self::assertSame([Server::int64(300000)], $st->fetch());
        $c->rollback($tr);
        $c->close();

        // as a connection option, also through PDO
        $c = new Connection(Server::options(self::$db, ['statementTimeout' => 300]));
        [$e] = self::runLong($c, $c->startTransaction());
        self::assertContains(335545128, $e->gdsCodes);
        $c->close();
        $pdo = new PDO('firebird:dbname=' . Server::name(self::$db) . ';charset=UTF8', Server::user(), Server::password(), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            'statementTimeout' => 300,
        ] + Server::auth());
        try {
            $pdo->query(self::LONG)->fetch();
            self::fail('no exception');
        } catch (\PDOException $e) {
            self::assertSame('HY008', $e->errorInfo[0]);
            self::assertStringContainsString('Attachment level timeout expired', $e->getMessage());
        }
        self::assertSame(1, (int) $pdo->query('select 1 from rdb$database')->fetchColumn());
    }

    public function testIdleTimeout(): void
    {
        $c = new Connection(Server::options(self::$db));
        if ($c->protocol < 16) {
            try {
                $c->setIdleTimeout(1);
                self::fail('no exception');
            } catch (FirebirdException $e) {
                self::assertSame('0A000', $e->sqlState);
            }
            self::assertSame([1], self::selectOne($c, $c->startTransaction()));
            $c->close();
            self::markTestSkipped('Idle timeouts need Firebird 4; checked that they are refused');
        }
        $value = static function (Connection $c): string {
            $tr = $c->startTransaction();
            $st = $c->prepare($tr, "select rdb\$get_context('SYSTEM', 'SESSION_IDLE_TIMEOUT') from rdb\$database");
            $st->execute($tr);
            [$v] = $st->fetch();
            $c->commit($tr);
            return $v;
        };
        // the largest value is accepted, and 0 switches it off again
        $c->setIdleTimeout(0x7FFFFFFF);
        self::assertSame('2147483647', $value($c));
        $c->setIdleTimeout(1);
        $c->setIdleTimeout(0);
        $limited = new Connection(Server::options(self::$db, ['idleTimeout' => 1]));
        self::assertSame('1', $value($limited));
        $pdo = new PDO('firebird:dbname=' . Server::name(self::$db) . ';charset=UTF8', Server::user(), Server::password(), ['idleTimeout' => 1] + Server::auth());
        sleep(3);
        self::assertSame('0', $value($c), 'without a limit the connection lives on');
        $c->close();
        try {
            $limited->startTransaction();
            self::fail('the connection is still alive');
        } catch (FirebirdException $e) {
            self::assertSame([335544856, 335545131], $e->gdsCodes, $e->getMessage());
        }
        $limited->close();
        try {
            $pdo->query('select 1 from rdb$database')->fetch();
            self::fail('the PDO connection is still alive');
        } catch (\PDOException $e) {
            self::assertStringContainsString('Idle timeout expired', $e->getMessage());
        }
    }

    public static function cancelOptions(): array
    {
        return [
            'default' => [[]],
            'compressed' => [['wireCompression' => true]],
        ];
    }

    /** cancel() from a SIGALRM handler stops the running statement; the connection goes on. */
    #[\PHPUnit\Framework\Attributes\DataProvider('cancelOptions')]
    public function testCancelFromSignalHandler(array $options): void
    {
        if (!\function_exists('pcntl_async_signals')) {
            self::markTestSkipped('Needs ext-pcntl');
        }
        if (Server::maxProtocol() < 12) {
            self::markTestSkipped('Protocols 10 and 11 have no cancel');
        }
        $c = new Connection(Server::options(self::$db, $options));
        $tr = $c->startTransaction();
        pcntl_async_signals(true);
        $calls = 0;
        pcntl_signal(SIGALRM, static function () use ($c, &$calls): void {
            $calls++;
            $c->cancel();
        });
        pcntl_alarm(1);
        [$e, $took] = self::runLong($c, $tr);
        self::assertSame(1, $calls);
        self::assertSame([335544794], $e->gdsCodes, $e->getMessage());
        self::assertSame('HY008', $e->sqlState);
        self::assertGreaterThanOrEqual(0.9, $took);
        self::assertLessThan(10, $took);
        // the connection, the transaction and later statements are fine
        self::assertSame([1], self::selectOne($c, $tr));
        $c->commit($tr);

        // a cancel while nothing runs is ignored
        $c->cancel();
        usleep(200000);
        $tr = $c->startTransaction();
        self::assertSame([1], self::selectOne($c, $tr));
        self::assertSame([1], self::selectOne($c, $tr));

        // with cancelling disabled the statement runs on until its own timeout (Firebird 4+) or the alarm is ignored
        if ($c->protocol >= 16) {
            $c->cancel(Connection::CANCEL_DISABLE);
            pcntl_alarm(1);
            [$e] = self::runLong($c, $tr, 2500);
            self::assertSame(2, $calls);
            self::assertContains(335545129, $e->gdsCodes, 'stopped by the timeout, not by the cancel');
            $c->cancel(Connection::CANCEL_ENABLE);
            pcntl_alarm(1);
            [$e] = self::runLong($c, $tr);
            self::assertSame([335544794], $e->gdsCodes);
        }
        $c->rollback($tr);
        $c->close();
    }

    public function testAbortClosesTheConnection(): void
    {
        $c = new Connection(Server::options(self::$db));
        $c->cancel(Connection::CANCEL_ABORT);
        try {
            $c->startTransaction();
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertNotSame(0, $e->gdsCode());
        }
        $this->expectException(\InvalidArgumentException::class);
        (new Connection(Server::options(self::$db)))->cancel(7);
    }
}
