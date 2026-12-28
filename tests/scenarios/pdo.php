<?php

/**
 * One scenario, run through any PDO class for Firebird. It returns a list of labelled
 * results; the parity test runs it with pdo_firebird and with FirebirdPure\PDO and
 * compares the two lists.
 *
 * @param callable(array):\PDO $connect  takes PDO options, returns a connection to an empty database
 * @return array<string,mixed>
 */
return static function (callable $connect, int $serverMajor, array &$out = []): array {
    $out = [];
    $try = static function (string $label, callable $fn) use (&$out): void {
        if (getenv('SCENARIO_TRACE')) {
            fwrite(STDERR, "  $label\n");
        }
        try {
            $out[$label] = $fn();
        } catch (\PDOException $e) {
            $out[$label] = ['PDOException', $e->getCode(), $e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null];
        } catch (\Throwable $e) {
            $out[$label] = [get_class($e), $e->getMessage()];
        }
    };

    /** @var \PDO $db */
    $db = $connect([]);
    $out['driver'] = $db->getAttribute(\PDO::ATTR_DRIVER_NAME);
    $out['autocommit default'] = $db->getAttribute(\PDO::ATTR_AUTOCOMMIT);
    $out['errmode default'] = $db->getAttribute(\PDO::ATTR_ERRMODE);
    $out['in transaction at start'] = $db->inTransaction();

    $out['create table'] = $db->exec('create table t (
        id integer not null primary key, sm smallint, bi bigint, n numeric(18,4), n2 numeric(9,2), dc decimal(4,1),
        f float, d double precision, s varchar(50), c char(6), dt date, tm time, ts timestamp, b ' . ($serverMajor >= 3 ? 'boolean' : 'smallint') . ',
        bt blob sub_type text, bb blob sub_type binary, o varchar(8) character set octets)');
    $ins = $db->prepare('insert into t values (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    // Firebird 2.5 has no BOOLEAN, and pdo_firebird sends false to a SMALLINT as '', which the server refuses
    [$yes, $no] = $serverMajor >= 3 ? [true, false] : [1, 0];
    // on 32-bit PHP this BIGINT is too wide for an int, and a float would lose digits
    $big = PHP_INT_SIZE === 8 ? 9007199254740993 : '9007199254740993';
    $out['param count ok'] = $ins->execute([1, 2, $big, '1234.5678', '-0.05', '3.5', 1.5, 0.1, 'héllo ☃', 'ab',
        '2026-12-20', '18:45:01', '2026-12-20 18:45:01', $yes, 'text blob ☃', "bin\x00\xff", "\x00\x01\x02"]);
    $out['insert rowCount'] = $ins->rowCount();
    $ins->execute([2, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null]);
    $ins->execute([3, -32768, '-9223372036854775808', '-0.0001', '0.00', '-0.1', -2.5, 1e100, '', '', '1001-01-01',
        '00:00:00', '1999-12-31 23:59:59', $no, '', '', '']);

    $rows = static function (\PDOStatement $st, int $mode = \PDO::FETCH_ASSOC) {
        $all = $st->fetchAll($mode);
        array_walk_recursive($all, static function (&$v): void {
            if (is_string($v) && !preg_match('//u', $v)) {
                $v = 'hex:' . bin2hex($v);
            }
        });
        return $all;
    };

    $out['select assoc'] = $rows($db->query('select * from t order by id'));
    $out['select num'] = $rows($db->query('select id, s, n from t order by id'), \PDO::FETCH_NUM);
    $out['select both'] = $rows($db->query('select id, s from t where id = 1'), \PDO::FETCH_BOTH);
    $out['select obj'] = array_map('get_object_vars', $db->query('select id, s from t order by id')->fetchAll(\PDO::FETCH_OBJ));
    $out['fetch column'] = $db->query('select s from t order by id')->fetchAll(\PDO::FETCH_COLUMN);
    $out['key pair'] = $db->query('select id, c from t order by id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    $out['group'] = $db->query('select b, id from t order by id')->fetchAll(\PDO::FETCH_GROUP | \PDO::FETCH_COLUMN);
    $out['unique'] = $db->query('select id, s, c from t order by id')->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
    $out['fetchColumn'] = $db->query('select count(*) from t')->fetchColumn();
    $out['fetchColumn 1'] = $db->query('select id, s from t where id = 1')->fetchColumn(1);
    $st = $db->query('select id from t order by id');
    $out['fetch loop'] = [$st->fetch(\PDO::FETCH_NUM), $st->fetch(\PDO::FETCH_ASSOC), $st->fetch(), $st->fetch()];
    $out['default fetch mode'] = $db->getAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE);
    $st = $db->query('select id from t order by id');
    $it = [];
    foreach ($st as $r) {
        $it[] = $r;
    }
    $out['iterate'] = $it;
    $out['expressions'] = $rows($db->query("select 1 as one, 1.5 as dcm, cast(2 as bigint) as b, 'x' as str, cast(null as integer) as nul, 1e0 as dbl, current_date - current_date as diff, cast('abc' as char(5)) as ch, 10/4 as intdiv, 10/4.0 as decdiv, char_length('héllo') as len from rdb\$database"));
    $out['column meta'] = array_map(static function (int $i) use ($db) {
        $st = $db->query('select id, n, s, c, f, d, dt, b, bt from t where id = 1');
        $m = $st->getColumnMeta($i);
        // pdo_firebird reports these four; other keys are optional in PDO
        return [$m['name'], $m['pdo_type'], $m['len'], $m['precision']];
    }, range(0, 8));
    $out['columnCount'] = $db->query('select id, s from t')->columnCount();

    // named parameters, bindValue, bindParam
    $st = $db->prepare('select id, s from t where id = :id or id = :other order by id');
    $st->bindValue(':id', 1, \PDO::PARAM_INT);
    $st->bindValue('other', 3, \PDO::PARAM_INT);
    $st->execute();
    $out['named params'] = $rows($st);
    $st = $db->prepare('select id from t where id >= ? and id <= ? order by id');
    $lo = 2;
    $hi = 2;
    $st->bindParam(1, $lo, \PDO::PARAM_INT);
    $st->bindParam(2, $hi, \PDO::PARAM_INT);
    $hi = 3;
    $st->execute();
    $out['bindParam'] = $rows($st);
    $st->execute();
    $out['re-execute'] = $rows($st);
    $st = $db->prepare('select id from t where s = :s');
    $st->execute([':s' => '']);
    $out['execute with names'] = $rows($st);
    $st = $db->prepare("select ':notparam' as a, id from t where id = :id -- :comment\n");
    $st->execute(['id' => 1]);
    $out['colon in literal'] = $rows($st);
    $st = $db->prepare('select id from t where b = ?');
    $st->bindValue(1, $yes, $serverMajor >= 3 ? \PDO::PARAM_BOOL : \PDO::PARAM_INT); // pdo_firebird: no PARAM_BOOL for SMALLINT
    $st->execute();
    $out['bool param'] = $rows($st);
    $st = $db->prepare('select id from t where id = ?');
    $st->bindValue(1, '3');
    $st->execute();
    $out['string for integer'] = $rows($st);
    $st = $db->prepare('select id from t where dt = ? and ts = ?');
    $st->execute(['2026-12-20', '2026-12-20 18:45:01']);
    $out['date params'] = $rows($st);
    $st = $db->prepare('select id from t where n = ?');
    $st->execute(['1234.5678']);
    $out['numeric param'] = $rows($st);
    $st = $db->prepare('select id from t where d = ?');
    $st->execute([0.1]);
    $out['float param'] = $rows($st);
    $st = $db->prepare('select id from t where bi = ?');
    $st->execute([$big]);
    $out['bigint param'] = $rows($st);

    // DML counts
    $out['update exec'] = $db->exec("update t set s = 'x' where id > 1");
    $st = $db->prepare('update t set s = ? where id > ?');
    $st->execute(['y', 0]);
    $out['update rowCount'] = $st->rowCount();
    $st = $db->prepare('delete from t where id = ?');
    $st->execute([99]);
    $out['delete none'] = $st->rowCount();
    $st = $db->prepare('insert into t (id, s) values (?, ?) returning id, s');
    $st->execute([10, 'ret']);
    $out['insert returning'] = $rows($st);
    $out['insert returning rowCount'] = $st->rowCount();
    $out['select rowCount'] = $db->query('select * from t')->rowCount();
    // for a cursor, pdo_firebird counts the rows fetched so far
    $st = $db->query('select * from t');
    $st->fetch();
    $out['select rowCount after fetch'] = $st->rowCount();
    $st->fetchAll();
    $out['select rowCount after fetchAll'] = $st->rowCount();

    // transactions
    $out['begin'] = $db->beginTransaction();
    $out['in transaction'] = $db->inTransaction();
    $db->exec("insert into t (id, s) values (20, 'tx')");
    $out['rollback'] = $db->rollBack();
    $out['after rollback'] = $db->query('select count(*) from t where id = 20')->fetchColumn();
    $db->beginTransaction();
    $db->exec("insert into t (id, s) values (21, 'tx')");
    $out['commit'] = $db->commit();
    $out['after commit'] = $db->query('select count(*) from t where id = 21')->fetchColumn();
    $out['in transaction after'] = $db->inTransaction();
    $try('commit without transaction', static fn () => $db->commit());
    $try('rollback without transaction', static fn () => $db->rollBack());

    // autocommit is visible to a second connection
    $db2 = $connect([]);
    $db->exec("insert into t (id, s) values (30, 'auto')");
    $out['autocommit visible'] = $db2->query('select count(*) from t where id = 30')->fetchColumn();
    $db->beginTransaction();
    $db->exec("insert into t (id, s) values (31, 'pending')");
    $out['uncommitted invisible'] = $db2->query('select count(*) from t where id = 31')->fetchColumn();
    $db->commit();
    $out['committed visible'] = $db2->query('select count(*) from t where id = 31')->fetchColumn();
    // with auto-commit off, pdo_firebird has no transaction until beginTransaction() is called
    $db->setAttribute(\PDO::ATTR_AUTOCOMMIT, false);
    $out['autocommit off attr'] = $db->getAttribute(\PDO::ATTR_AUTOCOMMIT);
    $db->beginTransaction();
    $db->exec("insert into t (id, s) values (32, 'manual')");
    $out['autocommit off invisible'] = $db2->query('select count(*) from t where id = 32')->fetchColumn();
    $db->commit();
    $db->setAttribute(\PDO::ATTR_AUTOCOMMIT, true);
    $out['autocommit back on'] = $db2->query('select count(*) from t where id = 32')->fetchColumn();
    $db2 = null;

    // isolation levels
    foreach (['READ_COMMITTED' => 1004, 'REPEATABLE_READ' => 1005, 'SERIALIZABLE' => 1006] as $name => $level) {
        $a = $connect([1003 => $level]);
        $out["isolation $name attr"] = $a->getAttribute(1003);
        $a->beginTransaction();
        if ($level === 1006) {
            // table-level locks: reading T here would wait for the other connection
            $out["isolation $name"] = $a->query("select rdb\$get_context('SYSTEM', 'ISOLATION_LEVEL') from rdb\$database")->fetchColumn();
        } else {
            $before = $a->query('select count(*) from t')->fetchColumn();
            $db->exec('insert into t (id) values (' . (100 + $level) . ')');
            $after = $a->query('select count(*) from t')->fetchColumn();
            $out["isolation $name sees new row"] = $after - $before;
            $out["isolation $name"] = $a->query("select rdb\$get_context('SYSTEM', 'ISOLATION_LEVEL') from rdb\$database")->fetchColumn();
        }
        $a->commit();
        $a = null;
    }
    $try('bad isolation level', static fn () => $connect([1003 => 5]));
    $ro = $connect([1007 => false]);
    $out['read only attr'] = $ro->getAttribute(1007);
    $try('read only insert', static fn () => $ro->exec('insert into t (id) values (500)'));
    $ro = null;

    // errors
    $try('syntax error', static fn () => $db->query('selec 1 from rdb$database'));
    $try('unknown table', static fn () => $db->prepare('select * from nosuchtable'));
    $try('duplicate key', static fn () => $db->exec('insert into t (id) values (1)'));
    $try('not null', static fn () => $db->exec('insert into t (id) values (null)'));
    $try('string too long', static function () use ($db) {
        $st = $db->prepare('insert into t (id, c) values (?, ?)');
        return $st->execute([600, 'much too long for six']);
    });
    $try('conversion error', static function () use ($db) {
        $st = $db->prepare('insert into t (id, dt) values (?, ?)');
        return $st->execute([601, 'not a date']);
    });
    $try('division by zero', static fn () => $db->query('select 1/0 from rdb$database')->fetchAll());
    $try('too few params', static function () use ($db) {
        $st = $db->prepare('select id from t where id = ? and sm = ?');
        return $st->execute([1]);
    });
    $try('lastInsertId', static fn () => $db->lastInsertId());
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $out['silent query'] = $db->query('select * from nosuchtable');
    $out['silent errorCode'] = $db->errorCode();
    $out['silent errorInfo'] = array_slice($db->errorInfo(), 0, 2);
    $out['silent exec'] = $db->exec('insert into t (id) values (1)');
    $out['silent exec errorInfo'] = array_slice($db->errorInfo(), 0, 2);
    $st = $db->prepare('insert into t (id) values (?)');
    $out['silent execute'] = $st->execute([1]);
    $out['silent stmt errorInfo'] = array_slice($st->errorInfo(), 0, 2);
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

    // attributes
    $out['quote'] = [$db->quote("it's"), $db->quote(''), $db->quote('a\\b')];
    $db->setAttribute(\PDO::ATTR_CASE, \PDO::CASE_LOWER);
    $out['case lower'] = $rows($db->query('select id, s as "MixedCase" from t where id = 1'));
    $db->setAttribute(\PDO::ATTR_CASE, \PDO::CASE_NATURAL);
    $out['case natural'] = $rows($db->query('select id, s as "MixedCase" from t where id = 1'));
    $db->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, true);
    $out['table names'] = $rows($db->query('select id, s as alias, 1 as expr from t where id = 1'));
    $db->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, false);
    $db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_NUM);
    $out['default fetch num'] = $db->query('select id from t where id = 1')->fetch();
    $db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_BOTH);
    $db->setAttribute(1000, '%d.%m.%Y');
    $db->setAttribute(1001, '%H-%M');
    $db->setAttribute(1002, '%Y/%m/%d %H:%M:%S');
    $out['date formats'] = $rows($db->query('select dt, tm, ts from t where id = 1'));
    $out['date format attrs'] = [$db->getAttribute(1000), $db->getAttribute(1001), $db->getAttribute(1002)];
    $db2 = $connect([\PDO::ATTR_STRINGIFY_FETCHES => true]);
    $out['stringify'] = $rows($db2->query('select id, sm, bi, b, n, d from t where id = 1'));
    $db2 = null;

    // large values
    $big = str_repeat('0123456789abcdef', 20000);
    $st = $db->prepare('update t set bt = ?, bb = ? where id = 1');
    $st->execute([$big, $big]);
    $r = $db->query('select bt, bb from t where id = 1')->fetch(\PDO::FETCH_NUM);
    $out['large blob'] = [strlen($r[0]), md5($r[0]) === md5($big), md5($r[1]) === md5($big)];
    $st = $db->prepare('update t set bb = ? where id = 1');
    $st->bindValue(1, "lob\x00value", \PDO::PARAM_LOB);
    $st->execute();
    $out['lob param'] = bin2hex($db->query('select bb from t where id = 1')->fetchColumn());

    // a few hundred rows across fetch batches
    $db->exec('create table n (i integer, v varchar(20))');
    $db->beginTransaction();
    $st = $db->prepare('insert into n values (?, ?)');
    for ($i = 0; $i < 3000; $i++) {
        $st->execute([$i, "row $i"]);
    }
    $db->commit();
    $all = $db->query('select i, v from n order by i')->fetchAll(\PDO::FETCH_NUM);
    $out['many rows'] = [count($all), $all[0], $all[2999], array_sum(array_column($all, 0))];
    $st = $db->query('select i from n order by i');
    $n = 0;
    while ($st->fetch(\PDO::FETCH_NUM)) {
        $n++;
    }
    $out['many rows loop'] = $n;

    // stored procedure and EXECUTE BLOCK
    $db->exec('create procedure p (a integer) returns (b integer, c varchar(10)) as begin b = a * 2; c = \'x\'; suspend; b = a * 3; suspend; end');
    $st = $db->prepare('select * from p(?)');
    $st->execute([5]);
    $out['selectable procedure'] = $rows($st);
    $db->exec('create procedure q (a integer) returns (b integer) as begin b = a + 1; end');
    $st = $db->prepare('execute procedure q(?)');
    $st->execute([5]);
    $out['executable procedure'] = $rows($st);
    $st = $db->query('execute block returns (x integer) as declare i integer = 0; begin while (i < 3) do begin x = :i; i = i + 1; suspend; end end');
    $out['execute block'] = $rows($st);
    // an EXECUTE BLOCK without output counts the rows it changed
    $db->exec('create table eb (id integer)');
    $out['execute block exec count'] = $db->exec('execute block as begin insert into eb values (1); insert into eb values (2); end');
    $st = $db->prepare('execute block as begin update eb set id = id + 10; insert into eb values (3); end');
    $st->execute();
    $out['execute block rowCount'] = $st->rowCount();
    // DDL through EXECUTE STATEMENT, on a statement handle that had an output format before
    $st = $db->prepare('insert into eb values (?) returning id');
    $st->execute([4]);
    $out['returning before block'] = $rows($st);
    $st = null;
    $st = $db->prepare("execute block as begin execute statement 'drop table eb'; end");
    $out['execute block with DDL'] = [$st->execute(), $st->rowCount()];
    $out['after execute block with DDL'] = $db->query('select count(*) from rdb$relations where rdb$relation_name = \'EB\'')->fetchColumn();

    // the less common fetch modes and statement methods
    $db->exec('create table m (id integer, name varchar(10), grp varchar(5))');
    foreach ([[1, 'one', 'a'], [2, 'two', 'b'], [3, null, 'a']] as $r) {
        $db->prepare('insert into m values (?, ?, ?)')->execute($r);
    }
    $sql = 'select id, name, grp from m order by id';
    $dump = static fn ($o) => is_object($o) ? [preg_replace('/@anonymous.*/s', '@anonymous', get_class($o)), get_object_vars($o)] : $o;
    $try('fetch named', static fn () => $db->query('select id, name as x, grp as x from m order by id')->fetch(\PDO::FETCH_NAMED));
    $try('fetch object', static fn () => array_map($dump, [$db->query($sql)->fetchObject()]));
    $row = new class () {
        public $ID = 'unset';
        public $NAME;
        public $GRP;
        public $seen;

        public function __construct($arg = null)
        {
            $this->seen = [$arg, $this->ID];
        }
    };
    $class = get_class($row);
    $try('fetch object class', static fn () => $dump($db->query($sql)->fetchObject($class, ['arg'])));
    $try('fetch class', static fn () => array_map($dump, $db->query($sql)->fetchAll(\PDO::FETCH_CLASS, $class, ['arg'])));
    $try('fetch class props late', static fn () => array_map($dump, $db->query($sql)->fetchAll(\PDO::FETCH_CLASS | \PDO::FETCH_PROPS_LATE, $class, ['arg'])));
    $try('fetch classtype', static fn () => array_map($dump, $db->query("select 'stdClass', id from m order by id")->fetchAll(\PDO::FETCH_CLASS | \PDO::FETCH_CLASSTYPE)));
    $try('fetch into', static function () use ($db, $sql, $dump) {
        $o = new \stdClass();
        $st = $db->query($sql);
        $st->setFetchMode(\PDO::FETCH_INTO, $o);
        $same = $st->fetch() === $o;
        return [$same, $dump($o)];
    });
    $try('fetch func', static fn () => $db->query($sql)->fetchAll(\PDO::FETCH_FUNC, static fn ($a, $b, $c) => [$c, $b, $a]));
    $try('bind column', static function () use ($db, $sql) {
        $st = $db->query($sql);
        $a = $b = null;
        $bound = [$st->bindColumn(1, $a), $st->bindColumn('NAME', $b, \PDO::PARAM_STR)];
        $got = [];
        while ($r = $st->fetch(\PDO::FETCH_BOUND)) {
            $got[] = [$r, $a, $b];
        }
        return [$bound, $got, $r];
    });
    $try('close cursor', static function () use ($db, $sql) {
        $st = $db->prepare($sql);
        $st->execute();
        $first = $st->fetch(\PDO::FETCH_NUM);
        $closed = $st->closeCursor();
        $st->execute();
        return [$first, $closed, count($st->fetchAll())];
    });
    foreach (['natural' => \PDO::NULL_NATURAL, 'empty string' => \PDO::NULL_EMPTY_STRING, 'to string' => \PDO::NULL_TO_STRING] as $name => $mode) {
        $db->setAttribute(\PDO::ATTR_ORACLE_NULLS, $mode);
        $try("oracle nulls $name", static fn () => $db->query("select name, '' from m where id = 3")->fetch(\PDO::FETCH_NUM));
    }
    $db->setAttribute(\PDO::ATTR_ORACLE_NULLS, \PDO::NULL_NATURAL);
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_WARNING);
    $warnings = 0;
    set_error_handler(static function () use (&$warnings): bool {
        $warnings++;
        return true;
    });
    $out['errmode warning'] = [$db->query('select * from nosuchtable'), $db->errorCode(), $warnings];
    restore_error_handler();
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

    // FETCH_LAZY. The row class is PDORow in PDO and FirebirdPure\PDORow here, and the statement class
    // PDOStatement or FirebirdPure\PDOStatement: class names are compared without the namespace.
    $short = static fn (string $s): string => str_replace(['FirebirdPure\\PDORow', 'FirebirdPure\\PDOStatement'], ['PDORow', 'PDOStatement'], $s);
    $lazySql = "select id, name, cast(null as integer) as nul, id as id from m where id in (1, 2) order by 1";
    $try('lazy row', static function () use ($db, $lazySql, $short) {
        $st = $db->query($lazySql);
        $r = $st->fetch(\PDO::FETCH_LAZY);
        return [$short(get_class($r)), $r->ID, $r->NAME, $r->NUL, $r->nope, $r[0], $r[1], $r[2], $r[9], $r['NAME'], $r['0'],
            $r->queryString === $lazySql, isset($r->ID), isset($r->NUL), isset($r[2]), isset($r['NUL']), isset($r[9]),
            get_object_vars($r), (array) $r, iterator_to_array((static function () use ($r) { foreach ($r as $k => $v) { yield $k => $v; } })()),
            json_encode($r), $short(print_r($r, true))];
    });
    $try('lazy row is reused', static function () use ($db, $lazySql) {
        $st = $db->query($lazySql);
        $a = $st->fetch(\PDO::FETCH_LAZY);
        $first = $a->ID;
        $num = $st->fetch(\PDO::FETCH_NUM);
        $afterNum = $a->ID;
        $end = $st->fetch(\PDO::FETCH_LAZY);
        $st2 = $db->query($lazySql);
        return [$first, $num, $afterNum, $end, $a->ID, $st2->fetch(\PDO::FETCH_LAZY) === $st2->fetch(\PDO::FETCH_LAZY)];
    });
    foreach ([
        'write' => static function ($r) { $r->ID = 5; },
        'write offset' => static function ($r) { $r[0] = 5; },
        'unset' => static function ($r) { unset($r->ID); },
        'serialize' => static function ($r) { serialize($r); },
        'clone' => static function ($r) { clone $r; },
    ] as $name => $fn) {
        $try("lazy row $name", static function () use ($db, $lazySql, $fn, $short, $name) {
            try {
                $fn($db->query($lazySql)->fetch(\PDO::FETCH_LAZY));
                return 'no error';
            } catch (\Throwable $e) {
                // the messages name the class, and cloning fails differently: PDO's class cannot be cloned at all
                return [get_class($e), $name === 'clone' ? null : $short($e->getMessage())];
            }
        });
    }
    $try('lazy fetch mode', static function () use ($db, $lazySql, $short) {
        $st = $db->query($lazySql, \PDO::FETCH_LAZY);
        $ids = [];
        foreach ($st as $row) {
            $ids[] = [$short(get_class($row)), $row->ID];
        }
        return $ids;
    });
    $try('lazy fetchAll', static fn () => $db->query($lazySql)->fetchAll(\PDO::FETCH_LAZY));
    $try('lazy with props late', static function () use ($db, $lazySql, $short) {
        $r = $db->query($lazySql)->fetch(\PDO::FETCH_LAZY | \PDO::FETCH_PROPS_LATE); // refused from PHP 8.5 on
        return [$short(get_class($r)), $r->ID];
    });
    $try('new PDORow', static function () use ($db) {
        $class = $db instanceof \FirebirdPure\PDO ? \FirebirdPure\PDORow::class : 'PDORow';
        return new $class();
    });

    // ATTR_STATEMENT_CLASS. A class for this library extends FirebirdPure\PDOStatement, one for PDO's drivers \PDOStatement.
    $base = get_class($db->query('select 1 from rdb$database'));
    $suffix = md5($base);
    if (!class_exists("ScenarioStatement$suffix", false)) {
        eval("class ScenarioStatement$suffix extends \\$base { public \$args; protected function __construct(...\$a) { \$this->args = \$a; } }
            class ScenarioPublicCtor$suffix extends \\$base { public function __construct() {} }
            class ScenarioNoCtor$suffix extends \\$base { }");
    }
    $statementClass = static function ($value) use ($db, $short): array {
        $got = $db->getAttribute(\PDO::ATTR_STATEMENT_CLASS);
        $got[0] = $short(preg_replace('/[0-9a-f]{32}$/', '', $got[0]));
        return $got;
    };
    $out['statement class default'] = $statementClass(null);
    foreach ([
        'set' => ["ScenarioStatement$suffix", [1, 'two']],
        'set without args' => ["ScenarioNoCtor$suffix"],
        'public constructor' => ["ScenarioPublicCtor$suffix"],
        'not derived' => ['ArrayObject'],
        'string' => "ScenarioStatement$suffix",
        'no such class' => ['NoSuchClass'],
        'args not array' => ["ScenarioStatement$suffix", 5],
    ] as $name => $value) {
        $try("statement class $name", static function () use ($db, $value, $statementClass, $short) {
            try {
                $set = $db->setAttribute(\PDO::ATTR_STATEMENT_CLASS, $value);
            } catch (\TypeError $e) {
                return ['TypeError', $short($e->getMessage())];
            }
            $st = $db->prepare('select 1 as a from rdb$database');
            $st->execute();
            return [$set, $statementClass(null), $short(preg_replace('/[0-9a-f]{32}$/', '', get_class($st))), $st->args ?? null,
                $st->queryString, $st->fetchAll(\PDO::FETCH_ASSOC), $db->query('select 2 as b from rdb$database')->fetchColumn()];
        });
    }
    $try('statement class prepare option', static function () use ($db, $suffix) {
        $db->setAttribute(\PDO::ATTR_STATEMENT_CLASS, ['PDOStatement']);
        $st = $db->prepare('select 1 from rdb$database', [\PDO::ATTR_STATEMENT_CLASS => ["ScenarioStatement$suffix", ['opt']]]);
        return [$st->args, get_class($db->prepare('select 1 from rdb$database')) === get_class($db->query('select 1 from rdb$database'))];
    });
    $out['statement class back to default'] = [$db->setAttribute(\PDO::ATTR_STATEMENT_CLASS, ['PDOStatement']), $statementClass(null)];
    $try('statement class in constructor', static fn () => $connect([\PDO::ATTR_STATEMENT_CLASS => ["ScenarioStatement$suffix", ['c']]])
        ->query('select 1 from rdb$database')->args);

    if ($serverMajor >= 4) {
        $db->exec('create table f4 (id integer, i128 int128, n38 numeric(38,4), df decfloat(34), df16 decfloat(16), tstz timestamp with time zone, ttz time with time zone)');
        $st = $db->prepare('insert into f4 values (?,?,?,?,?,?,?)');
        $st->execute([1, '170141183460469231731687303715884105727', '-12345678901234567890123456789.1234', '1.5E100', '0.001', '2026-12-20 18:45:01.1234 Europe/Bucharest', '18:45:01 +02:00']);
        $st->execute([2, '-170141183460469231731687303715884105728', '0.0001', '-0', '123', '2026-06-20 12:00:00 UTC', '00:00:00 UTC']);
        $st->execute([3, null, null, null, null, null, null]);
        $out['firebird 4 types'] = $rows($db->query('select * from f4 order by id'));
    }
    return $out;
};
