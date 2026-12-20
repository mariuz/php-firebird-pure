<?php
// Quick manual check of the protocol core: php tests/smoke.php
require __DIR__ . '/../src/autoload.php';

use FirebirdPure\Connection;

$opts = [
    'host' => getenv('FB_HOST') ?: 'localhost',
    'port' => (int) (getenv('FB_PORT') ?: 3050),
    'user' => getenv('FB_USER') ?: 'SYSDBA',
    'password' => getenv('FB_PASSWORD') ?: 'masterkey',
    'database' => (getenv('FB_DIR') ?: '/var/lib/firebird/data') . '/smoke_' . bin2hex(random_bytes(3)) . '.fdb',
];
foreach ($argv as $a) {
    if (preg_match('/^--(\w+)=(.*)$/', $a, $m)) {
        $opts[$m[1]] = $m[2] === 'false' ? false : $m[2];
    }
}
$t0 = microtime(true);
$c = new Connection($opts + ['create' => true]);
printf("connected in %.1f ms: %s, protocol %d, auth %s, crypt %s\n", (microtime(true) - $t0) * 1000, $c->serverVersion(), $c->protocol, $c->authPlugin, $c->cryptPlugin ?? 'none');
$tr = $c->startTransaction();
$c->executeImmediate($tr, 'create table t (id integer not null primary key, s varchar(50), c char(5), n numeric(18,4), d double precision, ts timestamp, dt date, tm time, b boolean, bl blob sub_type text, bb blob, sm smallint, bi bigint, f float, o varchar(8) character set octets)');
$c->commit($tr);
$tr = $c->startTransaction();
$ins = $c->prepare($tr, 'insert into t values (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
echo 'params: ', implode(',', array_map(fn ($p) => $p->typeName(), $ins->params)), "\n";
$ins->execute($tr, [1, 'héllo wörld', 'ab', '1234.5678', 3.25, '2026-12-20 18:45:01.1234', '2026-12-20', '18:45:01', true, 'text blob ☃', random_bytes(100000), -5, 9007199254740993, 1.5, "\x00\xff\x80\x01"], true);
echo 'affected: ', $ins->affectedRows(), "\n";
$ins->execute($tr, [2, null, null, null, null, null, null, null, null, null, null, null, null, null, null]);
$ins->execute($tr, [3, '', 'x', '-0.0001', -1e300, new DateTimeImmutable('1999-12-31 23:59:59'), new DateTimeImmutable('1600-01-01'), '00:00:00', false, '', '', 32767, PHP_INT_MIN, -0.0, '']);
$c->commit($tr);
$tr = $c->startTransaction();
$sel = $c->prepare($tr, 'select * from t order by id');
$sel->execute($tr);
while (($row = $sel->fetch()) !== null) {
    $row[10] = $row[10] === null ? null : 'blob(' . strlen($row[10]) . ')';
    $row[14] = $row[14] === null ? null : bin2hex($row[14]);
    echo json_encode($row, JSON_UNESCAPED_UNICODE), "\n";
}
$q = $c->prepare($tr, 'select count(*), cast(? as varchar(10)) from t where id > ?');
$q->execute($tr, ['x', 1]);
echo json_encode($q->fetchAll()), "\n";
$p = $c->prepare($tr, 'insert into t (id, s) values (?, ?) returning id, s');
$p->execute($tr, [10, 'ret']);
echo 'returning: ', json_encode($p->fetch()), ' type ', $p->type, "\n";
try {
    $c->prepare($tr, 'select * from nosuchtable');
} catch (FirebirdPure\FirebirdException $e) {
    echo 'expected error: ', str_replace("\n", ' | ', $e->getMessage()), ' [', $e->sqlState, ' ', $e->sqlCode, ' ', $e->gdsCode(), "]\n";
}
try {
    $ins->execute($tr, [1, null, null, null, null, null, null, null, null, null, null, null, null, null, null]);
} catch (FirebirdPure\FirebirdException $e) {
    echo 'expected error: ', str_replace("\n", ' | ', $e->getMessage()), ' [', $e->sqlState, ' ', $e->sqlCode, ' ', $e->gdsCode(), "]\n";
}
$big = $c->prepare($tr, 'select first 30000 a.rdb$relation_id, a.rdb$relation_name, b.rdb$field_position from rdb$relations a cross join rdb$relation_fields b');
$t0 = microtime(true);
$big->execute($tr);
$n = count($big->fetchAll());
printf("%d rows in %.1f ms\n", $n, (microtime(true) - $t0) * 1000);
$c->rollback($tr);
$c->dropDatabase();
echo "ok\n";
