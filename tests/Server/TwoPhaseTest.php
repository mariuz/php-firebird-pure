<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Connection;
use FirebirdPure\DistributedTransaction;
use FirebirdPure\FirebirdException;
use FirebirdPure\Service;
use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

/** Transactions over several databases, committed in two phases, and transactions left in limbo. */
final class TwoPhaseTest extends TestCase
{
    private string $a;
    private string $b;
    /** @var list<Connection> */
    private array $open = [];

    protected function setUp(): void
    {
        $this->a = Server::createDatabase('2pca');
        $this->b = Server::createDatabase('2pcb');
        foreach ([$this->a, $this->b] as $db) {
            $c = $this->connect($db);
            $tr = $c->startTransaction();
            $c->executeImmediate($tr, 'create table t (id integer not null primary key)');
            $c->commit($tr);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->open as $c) {
            $c->close();
        }
        $this->open = [];
        // a transaction left in limbo would keep its rows, and the database cannot be dropped with them in it
        foreach ([$this->a, $this->b] as $db) {
            $c = new Connection(Server::options($db));
            foreach ($c->limboTransactions() as $id) {
                $c->rollback($c->reconnectTransaction($id));
            }
            $c->close();
            Server::dropDatabase($db);
        }
    }

    private function connect(string $db): Connection
    {
        return $this->open[] = new Connection(Server::options($db));
    }

    /** @return list<int> the ids in t, read in a new transaction */
    private static function ids(Connection $c): array
    {
        $tr = $c->startTransaction(\chr(Connection::TPB_VERSION3) . \chr(Connection::TPB_READ)
            . \chr(Connection::TPB_READ_COMMITTED) . \chr(Connection::TPB_REC_VERSION) . \chr(Connection::TPB_NOWAIT));
        $st = $c->prepare($tr, 'select id from t order by id');
        $st->execute($tr);
        $ids = [];
        while ($row = $st->fetch()) {
            $ids[] = $row[0];
        }
        $c->commit($tr);
        return $ids;
    }

    private static function insert(DistributedTransaction $t, Connection $c, int $id): void
    {
        $c->executeImmediate($t->handle($c), "insert into t values ($id)");
    }

    public function testCommit(): void
    {
        [$ca, $cb] = [$this->connect($this->a), $this->connect($this->b)];
        $t = new DistributedTransaction([$ca, $cb]);
        self::assertSame([$ca, $cb], $t->connections());
        self::insert($t, $ca, 1);
        self::insert($t, $cb, 2);
        self::assertSame([], self::ids($this->connect($this->a)), 'not visible before the commit');
        $t->commit();
        self::assertFalse($t->isActive());
        self::assertSame([1], self::ids($this->connect($this->a)));
        self::assertSame([2], self::ids($this->connect($this->b)));
        // a committed transaction leaves nothing behind in RDB$TRANSACTIONS
        $o = $this->connect($this->a);
        $tr = $o->startTransaction();
        $st = $o->prepare($tr, 'select count(*) from rdb$transactions');
        $st->execute($tr);
        self::assertSame([Server::int64(0)], $st->fetch());
        $o->commit($tr);
    }

    public function testRollbackAfterPrepare(): void
    {
        [$ca, $cb] = [$this->connect($this->a), $this->connect($this->b)];
        $t = new DistributedTransaction([$ca, [$cb, \chr(Connection::TPB_VERSION3) . \chr(Connection::TPB_WRITE) . \chr(Connection::TPB_CONSISTENCY)]]);
        self::insert($t, $ca, 1);
        self::insert($t, $cb, 2);
        $t->prepare();
        self::assertTrue($t->isPrepared());
        $t->prepare(); // nothing more to do
        $t->rollback();
        self::assertFalse($t->isActive());
        self::assertSame([], self::ids($this->connect($this->a)));
        self::assertSame([], self::ids($this->connect($this->b)));
    }

    public function testRetaining(): void
    {
        [$ca, $cb] = [$this->connect($this->a), $this->connect($this->b)];
        $t = new DistributedTransaction([$ca, $cb]);
        self::insert($t, $ca, 1);
        self::insert($t, $cb, 1);
        $t->commitRetaining();
        self::insert($t, $ca, 2);
        self::insert($t, $cb, 2);
        $t->rollbackRetaining();
        self::assertTrue($t->isActive());
        self::insert($t, $ca, 3);
        $t->commit();
        self::assertSame([1, 3], self::ids($this->connect($this->a)));
        self::assertSame([1], self::ids($this->connect($this->b)));
    }

    /** The description stored with each part is the one fbclient writes, which gfix reads. */
    public function testDescription(): void
    {
        [$ca, $cb] = [$this->connect($this->a), $this->connect($this->b)];
        $t = new DistributedTransaction([$ca, $cb]);
        $ids = [$ca->transactionId($t->handle($ca)), $cb->transactionId($t->handle($cb))];
        self::assertGreaterThan(0, $ids[0]);
        $host = (string) gethostname();
        $expected = "\x01\x01" . \chr(\strlen($host)) . $host
            . "\x02" . \chr(\strlen($ca->name)) . $ca->name . "\x03\x04" . pack('V', $ids[0])
            . "\x02" . \chr(\strlen($cb->name)) . $cb->name . "\x03\x04" . pack('V', $ids[1]);
        // the database as in a connection string of fbclient, which stores that
        $port = Server::port() === 3050 ? '' : '/' . Server::port();
        self::assertSame(Server::host() . $port . ':' . $this->a, $ca->name);
        self::assertSame($expected, $t->description());
        $t->prepare();
        foreach ([[$this->a, $ids[0]], [$this->b, $ids[1]]] as [$db, $id]) {
            $o = $this->connect($db);
            $tr = $o->startTransaction();
            $st = $o->prepare($tr, 'select rdb$transaction_id, rdb$transaction_state, rdb$transaction_description from rdb$transactions');
            $st->execute($tr);
            self::assertSame([Server::int64($id), 1, $expected], $st->fetch()); // state 1: in limbo
            $o->commit($tr);
        }
        $t->commit();
    }

    /** A message of one's own instead of the description; and the first phase alone, on one connection. */
    public function testOwnMessage(): void
    {
        $c = $this->connect($this->a);
        $tr = $c->startTransaction();
        $c->executeImmediate($tr, 'insert into t values (1)');
        $c->prepareTransaction($tr, 'my coordinator, step 7');
        $o = $this->connect($this->a);
        $otr = $o->startTransaction();
        $st = $o->prepare($otr, 'select rdb$transaction_description from rdb$transactions');
        $st->execute($otr);
        self::assertSame(['my coordinator, step 7'], $st->fetch());
        $o->commit($otr);
        $c->commit($tr);
        self::assertSame([1], self::ids($o));
    }

    /** Clients lost between the two phases leave their parts in limbo; they are finished afterwards. */
    public function testLimbo(): void
    {
        [$ca, $cb] = [$this->connect($this->a), $this->connect($this->b)];
        $t = new DistributedTransaction([$ca, $cb]);
        $ids = [$ca->transactionId($t->handle($ca)), $cb->transactionId($t->handle($cb))];
        self::insert($t, $ca, 1);
        self::insert($t, $cb, 2);
        $t->prepare();
        $ca->close();
        $cb->close();
        [$oa, $ob] = [$this->connect($this->a), $this->connect($this->b)];
        self::assertSame([$ids[0]], $oa->limboTransactions());
        self::assertSame([$ids[1]], $ob->limboTransactions());
        try {
            self::ids($oa);
            self::fail('rows in limbo were read');
        } catch (FirebirdException $e) {
            self::assertContains(335544459, $e->gdsCodes, $e->getMessage()); // record from transaction is stuck in limbo
        }
        // only a transaction in limbo can be taken over
        try {
            $oa->reconnectTransaction($ids[0] + 1000);
            self::fail('no exception');
        } catch (FirebirdException $e) {
            self::assertSame(335544353, $e->gdsCodes[0], $e->getMessage()); // transaction is not in limbo
        }
        $oa->commit($oa->reconnectTransaction($ids[0]));
        self::assertSame([], $oa->limboTransactions());
        self::assertSame([1], self::ids($oa));
        $ob->rollback($ob->reconnectTransaction($ids[1]));
        self::assertSame([], $ob->limboTransactions());
        self::assertSame([], self::ids($ob));
    }

    /** gfix -two_phase, -commit and -rollback through the services API. */
    public function testServiceRecovery(): void
    {
        [$ca, $cb] = [$this->connect($this->a), $this->connect($this->b)];
        $t = new DistributedTransaction([$ca, $cb]);
        $ids = [$ca->transactionId($t->handle($ca)), $cb->transactionId($t->handle($cb))];
        self::insert($t, $ca, 1);
        self::insert($t, $cb, 2);
        $t->prepare();
        // and on a: one prepared alone, without a description
        $c = $this->connect($this->a);
        $single = [$c->startTransaction(), $c->startTransaction()];
        $c->executeImmediate($single[0], 'insert into t values (3)');
        $c->executeImmediate($single[1], 'insert into t values (4)');
        $singleIds = [$c->transactionId($single[0]), $c->transactionId($single[1])];
        $c->prepareTransaction($single[0]);
        $c->prepareTransaction($single[1]);
        foreach ([$ca, $cb, $c] as $x) {
            $x->close();
        }
        $s = new Service(['host' => Server::host(), 'port' => Server::port(), 'user' => Server::user(), 'password' => Server::password()] + Server::auth());
        try {
            // gfix attaches to every database named in the description, through the host named there: the
            // client's (as with fbclient). The tests run in another container than the server, so that fails.
            foreach (Server::major() >= 3 ? ['recoverLimbo', 'commitLimbo', 'rollbackLimbo'] : [] as $method) {
                try {
                    $s->$method($this->a, $ids[0]);
                    self::fail("$method: no exception");
                } catch (FirebirdException $e) {
                    self::assertSame(335741014, $e->gdsCodes[0], $e->getMessage()); // Could not reattach to database
                }
            }
            if (Server::major() < 3) {
                // Firebird 2.5 cannot reach the other database either, but says nothing: the transaction stays in limbo
                $s->recoverLimbo($this->a, $ids[0]);
            }
            $s->commitLimbo($this->a, $singleIds[0]);
            $s->rollbackLimbo($this->a, $singleIds[1]);
        } finally {
            $s->close();
        }
        [$oa, $ob] = [$this->connect($this->a), $this->connect($this->b)];
        self::assertSame([[$ids[0]], [$ids[1]]], [$oa->limboTransactions(), $ob->limboTransactions()]);
        $oa->commit($oa->reconnectTransaction($ids[0]));
        $ob->commit($ob->reconnectTransaction($ids[1]));
        self::assertSame([[1, 3], [2]], [self::ids($oa), self::ids($ob)]);
    }

    public function testOneConnection(): void
    {
        $c = $this->connect($this->a);
        $t = new DistributedTransaction([$c]);
        self::insert($t, $c, 1);
        $t->commit(); // in one phase
        self::assertSame([1], self::ids($c));
    }

    public function testMisuse(): void
    {
        [$ca, $cb] = [$this->connect($this->a), $this->connect($this->b)];
        try {
            new DistributedTransaction([$ca, $ca]);
            self::fail('no exception');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('A connection is given twice', $e->getMessage());
        }
        $t = new DistributedTransaction([$ca]);
        try {
            $t->handle($cb);
            self::fail('no exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('takes no part', $e->getMessage());
        }
        $t->rollback();
        // a part that cannot start: the parts started before it are rolled back
        $bad = \chr(Connection::TPB_VERSION3) . "\x7F";
        try {
            new DistributedTransaction([$ca, [$cb, $bad]]);
            self::fail('no exception');
        } catch (FirebirdException $e) {
        }
        self::assertSame([], self::ids($ca));
    }
}
