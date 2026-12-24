<?php

/**
 * One scenario written against the ibase_* API. It prints a JSON object of labelled results.
 * The parity test runs it twice, once with the interbase extension (php-firebird) and once
 * with this library's functions, and compares the output.
 *
 * Usage: php ibase.php <host:/path/to/empty-database.fdb> <user> <password> <server major version>
 */

if (!function_exists('ibase_connect')) {
    require __DIR__ . '/../../src/autoload.php';
    if ((string) getenv('FB_AUTH_PLUGIN') !== '') {
        FirebirdPure\Ibase\Runtime::$connectionOptions['authPlugin'] = getenv('FB_AUTH_PLUGIN');
    }
}
[, $database, $user, $password, $serverMajor] = $argv;
$out = ['implementation' => extension_loaded('interbase') ? 'extension' : 'pure'];
$handle = static fn ($h) => is_resource($h) || is_object($h) ? 'handle' : $h;
$clean = static function ($v) use (&$clean) {
    if (is_array($v)) {
        return array_map($clean, $v);
    }
    if (is_object($v)) {
        return array_map($clean, get_object_vars($v));
    }
    if (is_string($v) && !preg_match('//u', $v)) {
        return 'hex:' . bin2hex($v);
    }
    return $v;
};
set_error_handler(static function (int $no, string $msg) use (&$out): bool {
    $out['warnings'][] = preg_replace('/ in .*$/', '', $msg);
    return true;
});

$db = ibase_connect($database, $user, $password, 'UTF8');
$out['connect'] = $handle($db);
$out['connect again is same link'] = ibase_connect($database, $user, $password, 'UTF8') === $db;

$out['create table'] = ibase_query($db, 'create table t (
    id integer not null primary key, sm smallint, bi bigint, n numeric(18,4), n2 numeric(9,2), dc decimal(4,1),
    f float, d double precision, s varchar(50), c char(6), dt date, tm time, ts timestamp, b ' . ($serverMajor >= 3 ? 'boolean' : 'smallint') . ',
    bt blob sub_type text, bb blob sub_type binary, o varchar(8) character set octets)');
$out['commit'] = ibase_commit($db);

$ins = ibase_prepare($db, 'insert into t values (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
// on 32-bit PHP this BIGINT is too wide for an int, and a float would lose digits
$big = PHP_INT_SIZE === 8 ? 9007199254740993 : '9007199254740993';
$out['prepare'] = $handle($ins);
$out['num params'] = ibase_num_params($ins);
$out['param info'] = [ibase_param_info($ins, 0), ibase_param_info($ins, 3), ibase_param_info($ins, 8), ibase_param_info($ins, 14)];
$out['insert 1'] = ibase_execute($ins, 1, 2, $big, '1234.5678', '-0.05', '3.5', 1.5, 0.1, 'héllo ☃', 'ab',
    '2026-12-20', '18:45:01', '2026-12-20 18:45:01', true, 'text blob ☃', "bin\x00\xff", "\x00\x01\x02");
$out['affected after insert'] = ibase_affected_rows($db);
$out['insert 2'] = ibase_execute($ins, 2, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null);
$out['insert 3'] = ibase_execute($ins, 3, -32768, '-9223372036854775808', '-0.0001', '0.00', '-0.1', -2.5, 1e100, '', '',
    '1001-01-01', '00:00:00', '1999-12-31 23:59:59', false, '', '', '');
$out['free query'] = ibase_free_query($ins);
ibase_commit($db);

$res = ibase_query($db, 'select * from t order by id');
$out['query'] = $handle($res);
$out['num fields'] = ibase_num_fields($res);
$out['field info'] = [ibase_field_info($res, 0), ibase_field_info($res, 3), ibase_field_info($res, 8), ibase_field_info($res, 9), ibase_field_info($res, 14), ibase_field_info($res, 13)];
$rows = [];
while ($row = ibase_fetch_assoc($res, IBASE_TEXT)) {
    $rows[] = $row;
}
$out['fetch assoc text'] = $clean($rows);
$out['fetch past end'] = ibase_fetch_assoc($res);
$out['free result'] = ibase_free_result($res);

$res = ibase_query($db, 'select id, bt, bb from t order by id');
$r = ibase_fetch_row($res);
$out['blob id shape'] = [gettype($r[1]), strlen($r[1]), substr($r[1], 0, 2), $r[1] === $r[2]];
$info = ibase_blob_info($db, $r[1]);
$out['blob info'] = $info;
$bh = ibase_blob_open($db, $r[1]);
$out['blob open'] = $handle($bh);
$out['blob get'] = [ibase_blob_get($bh, 4), ibase_blob_get($bh, 100), ibase_blob_get($bh, 100)];
$out['blob close (read)'] = ibase_blob_close($bh);
ob_start();
$echo = ibase_blob_echo($db, $r[2]);
$out['blob echo'] = [bin2hex(ob_get_clean()), $echo];
$r2 = ibase_fetch_row($res);
$out['null blob row'] = $r2;
ibase_free_result($res);

$res = ibase_query($db, 'select id, s, n, f, d, b, dt, tm, ts, c from t order by id');
$out['fetch row'] = [ibase_fetch_row($res), ibase_fetch_row($res), ibase_fetch_row($res), ibase_fetch_row($res)];
$res = ibase_query($db, 'select id, s as "Alias One", n from t where id = 1');
$out['fetch object'] = $clean(ibase_fetch_object($res));
$res = ibase_query($db, 'select dt, tm, ts from t where id = 1');
$u = ibase_fetch_row($res, IBASE_UNIXTIME);
$out['unixtime types'] = array_map('gettype', $u);
$out['unixtime ts'] = $u[2] === mktime(18, 45, 1, 12, 20, 2026);
$out['unixtime date'] = $u[0] === mktime(0, 0, 0, 12, 20, 2026);
$res = ibase_query($db, "select 1 as one, 1.5 as dcm, cast(2 as bigint) as b, 'x' as str, cast(null as integer) as nul, 1e0 as dbl, cast('abc' as char(5)) as ch, 10/4 as intdiv, 10/4.0 as decdiv from rdb\$database");
$out['expressions'] = ibase_fetch_assoc($res);

// parameters through ibase_query
$res = ibase_query($db, 'select id from t where id >= ? and id <= ? order by id', 2, 3);
$out['query with params'] = [ibase_fetch_row($res), ibase_fetch_row($res), ibase_fetch_row($res)];
$res = ibase_query($db, 'select id from t where s = ? and b = ? and dt = ? and d = ? and n = ?', 'héllo ☃', true, '2026-12-20', 0.1, '1234.5678');
$out['typed params'] = ibase_fetch_row($res);
$res = ibase_query($db, 'select id from t where id = ?', '3');
$out['string for integer'] = ibase_fetch_row($res);
$q = ibase_prepare($db, 'select s from t where id = ?');
$a = ibase_fetch_row(ibase_execute($q, 1));
$b = ibase_fetch_row(ibase_execute($q, 3));
$out['prepared reuse'] = [$a, $b];
ibase_free_query($q);
$out['query without link'] = ibase_fetch_row(ibase_query('select count(*) from t'));

// DML results
$out['update result'] = ibase_query($db, "update t set s = 'x' where id > 1");
$out['affected rows'] = ibase_affected_rows($db);
$out['update none'] = ibase_query($db, "update t set s = 'x' where id > 100");
$out['affected none'] = ibase_affected_rows($db);
$out['delete none'] = ibase_query($db, 'delete from t where id = 99');
$res = ibase_query($db, "insert into t (id, s) values (10, 'ret') returning id, s");
$out['insert returning'] = [$handle($res), is_bool($res) || is_int($res) ? null : ibase_fetch_row($res)];
$out['commit 2'] = ibase_commit($db);

// transactions
$tr = ibase_trans(IBASE_DEFAULT, $db);
$out['trans'] = $handle($tr);
$out['insert in trans'] = ibase_query($tr, "insert into t (id, s) values (20, 'tx')");
$out['rollback'] = ibase_rollback($tr);
$out['after rollback'] = ibase_fetch_row(ibase_query($db, 'select count(*) from t where id = 20'));
$tr = ibase_trans(IBASE_WRITE | IBASE_COMMITTED | IBASE_REC_VERSION | IBASE_NOWAIT, $db);
ibase_query($tr, "insert into t (id, s) values (21, 'tx')");
$out['isolation of trans'] = ibase_fetch_row(ibase_query($tr, "select rdb\$get_context('SYSTEM', 'ISOLATION_LEVEL') from rdb\$database"));
$out['commit trans'] = ibase_commit($tr);
ibase_commit($db);
$out['after commit'] = ibase_fetch_row(ibase_query($db, 'select count(*) from t where id = 21'));
$tr = ibase_trans(IBASE_READ, $db);
$out['read only insert'] = @ibase_query($tr, 'insert into t (id) values (500)');
$out['read only errcode'] = ibase_errcode();
ibase_rollback($tr);
foreach (['default' => IBASE_DEFAULT, 'concurrency' => IBASE_CONCURRENCY, 'consistency' => IBASE_CONSISTENCY, 'committed' => IBASE_COMMITTED] as $name => $flags) {
    $tr = ibase_trans($flags, $db);
    $out["isolation $name"] = ibase_fetch_row(ibase_query($tr, "select rdb\$get_context('SYSTEM', 'ISOLATION_LEVEL') from rdb\$database"));
    ibase_commit($tr);
}
$tr = ibase_trans($db);
$q = ibase_prepare($db, $tr, 'insert into t (id, s) values (?, ?)');
ibase_execute($q, 22, 'prepared in trans');
$out['commit_ret'] = ibase_commit_ret($tr);
ibase_execute($q, 23, 'second');
$out['rollback_ret'] = ibase_rollback_ret($tr);
ibase_commit($tr);
ibase_commit($db);
$out['after ret'] = ibase_fetch_row(ibase_query($db, 'select count(*) from t where id in (22, 23)'));

// a second connection sees committed work only
$db2 = ibase_connect($database, $user, $password, 'UTF8', 0, 3, 'RDB$ADMIN');
$out['second link differs'] = $db2 !== $db;
ibase_query($db, "insert into t (id, s) values (30, 'pending')");
$out['uncommitted invisible'] = ibase_fetch_row(ibase_query($db2, 'select count(*) from t where id = 30'));
ibase_commit($db2);
ibase_commit($db);
$out['committed visible'] = ibase_fetch_row(ibase_query($db2, 'select count(*) from t where id = 30'));
ibase_commit($db2);
$out['close second'] = ibase_close($db2);

// errors
$out['errmsg before'] = ibase_errmsg();
$out['syntax error'] = @ibase_query($db, 'selec 1 from rdb$database');
$out['syntax errcode'] = ibase_errcode();
$out['syntax errmsg is string'] = is_string(ibase_errmsg());
$out['unknown table'] = @ibase_query($db, 'select * from nosuchtable');
$out['unknown table errcode'] = ibase_errcode();
$out['duplicate key'] = @ibase_query($db, 'insert into t (id) values (1)');
$out['duplicate errcode'] = ibase_errcode();
$out['prepare error'] = @ibase_prepare($db, 'select * from nosuchtable');
$out['ok after error'] = ibase_fetch_row(ibase_query($db, 'select 1 from rdb$database'));
$out['errmsg after ok'] = ibase_errmsg();
$out['bad login'] = @ibase_connect($database, $user, 'wrong-password', 'UTF8');
$out['bad login errcode'] = ibase_errcode();

// BLOB writing
$bh = ibase_blob_create($db);
$out['blob create'] = $handle($bh);
$out['blob add'] = [ibase_blob_add($bh, 'first '), ibase_blob_add($bh, 'second')];
$bid = ibase_blob_close($bh);
$out['blob id from close'] = [gettype($bid), strlen((string) $bid), substr((string) $bid, 0, 2)];
$out['update with blob id'] = ibase_query($db, 'update t set bt = ? where id = 1', $bid);
$out['blob read back'] = ibase_fetch_row(ibase_query($db, 'select bt from t where id = 1'), IBASE_TEXT);
$big = str_repeat('0123456789abcdef', 20000);
ibase_query($db, 'update t set bb = ? where id = 1', $big);
$r = ibase_fetch_row(ibase_query($db, 'select bb from t where id = 1'), IBASE_TEXT);
$out['large blob'] = [strlen($r[0]), md5($r[0]) === md5($big)];
$r = ibase_fetch_row(ibase_query($db, 'select bb from t where id = 1'));
$info = ibase_blob_info($db, $r[0]);
$out['large blob info'] = [$info[0], $info['length'] ?? null, $info['isnull'] ?? null];
$bh = ibase_blob_open($db, $r[0]);
$n = 0;
while (($chunk = ibase_blob_get($bh, 8192)) !== false && $chunk !== '') {
    $n += strlen($chunk);
}
$out['blob get loop'] = $n;
ibase_blob_close($bh);
$bh = ibase_blob_create($db);
ibase_blob_add($bh, 'x');
$out['blob cancel'] = ibase_blob_cancel($bh);
$tmp = tmpfile();
fwrite($tmp, 'imported from a file');
rewind($tmp);
$bid = ibase_blob_import($db, $tmp);
ibase_query($db, 'update t set bt = ? where id = 3', $bid);
$out['blob import'] = ibase_fetch_row(ibase_query($db, 'select bt from t where id = 3'), IBASE_TEXT);
ibase_commit($db);

// generators, procedures
ibase_query($db, 'create sequence g');
ibase_commit($db);
$out['gen_id'] = [ibase_gen_id('g', 1, $db), ibase_gen_id('g', 10, $db), ibase_gen_id('g', 1, $db)];
ibase_query($db, "create procedure p (a integer) returns (b integer, c varchar(10)) as begin b = a * 2; c = 'x'; suspend; b = a * 3; suspend; end");
ibase_query($db, 'create procedure q (a integer) returns (b integer) as begin b = a + 1; end');
ibase_commit($db);
$res = ibase_query($db, 'select * from p(?)', 5);
$out['selectable procedure'] = [ibase_fetch_row($res), ibase_fetch_row($res), ibase_fetch_row($res)];
$res = ibase_query($db, 'execute procedure q(?)', 5);
$out['executable procedure'] = [$handle($res), is_bool($res) || is_int($res) ? null : ibase_fetch_row($res)];

// many rows
ibase_query($db, 'create table n (i integer, v varchar(20))');
ibase_commit($db);
$q = ibase_prepare($db, 'insert into n values (?, ?)');
for ($i = 0; $i < 3000; $i++) {
    ibase_execute($q, $i, "row $i");
}
ibase_commit($db);
$res = ibase_query($db, 'select i, v from n order by i');
$n = 0;
$sum = 0;
while ($row = ibase_fetch_row($res)) {
    $n++;
    $sum += $row[0];
    $last = $row;
}
$out['many rows'] = [$n, $sum, $last];

if ($serverMajor >= 4) {
    ibase_query($db, 'create table f4 (id integer, i128 int128, n38 numeric(38,4), df decfloat(34), df16 decfloat(16), tstz timestamp with time zone, ttz time with time zone)');
    ibase_commit($db);
    ibase_query($db, 'insert into f4 values (?,?,?,?,?,?,?)', 1, '170141183460469231731687303715884105727', '-12345678901234567890123456789.1234', '1.5E100', '0.001', '2026-12-20 18:45:01.1234 Europe/Bucharest', '18:45:01 +02:00');
    ibase_query($db, 'insert into f4 values (?,?,?,?,?,?,?)', 2, '-170141183460469231731687303715884105728', '0.0001', '-0', '123', '2026-06-20 12:00:00 UTC', '00:00:00 UTC');
    $res = ibase_query($db, 'select * from f4 order by id');
    $out['firebird 4 types'] = [ibase_fetch_assoc($res), ibase_fetch_assoc($res)];
    $res = ibase_query($db, 'select * from f4 order by id');
    $out['firebird 4 field info'] = array_map(static fn ($i) => ibase_field_info($res, $i)['type'], range(1, 6));
}

$out['fbird twin'] = function_exists('fbird_connect') ? fbird_fetch_row(fbird_query($db, 'select 2 from rdb$database')) : 'no fbird_ functions';
$out['client version type'] = gettype(ibase_get_client_version());
// the less common flags
foreach (['rec_version' => IBASE_COMMITTED | IBASE_REC_VERSION | IBASE_WAIT, 'no_rec_version' => IBASE_COMMITTED | IBASE_REC_NO_VERSION | IBASE_WAIT] as $name => $flags) {
    $tr = ibase_trans($flags, $db);
    $res = ibase_query($tr, 'select mon$isolation_mode, mon$lock_timeout from mon$transactions where mon$transaction_id = current_transaction');
    $out["trans $name"] = ibase_fetch_row($res);
    ibase_free_result($res);
    ibase_commit($tr);
}
$out['fetch blobs flag'] = ibase_fetch_row(ibase_query($db, "select cast('abc' as blob sub_type text) from rdb\$database"), IBASE_FETCH_BLOBS);

// events: another process posts ev_b until it is stopped, so it does not matter when the wait begins
$poster = static fn (string $event) => proc_open([PHP_BINARY, __DIR__ . '/post_event.php', $database, $user, $password, $event],
    [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
$p = $poster('ev_b');
$out['wait event'] = ibase_wait_event($db, 'ev_a', 'ev_b');
proc_terminate($p);
proc_close($p);
// php-firebird calls the handler from a thread of the client library, which crashes PHP
if (!extension_loaded('interbase')) {
    $calls = [];
    $h = ibase_set_event_handler($db, static function ($name, $link) use (&$calls): bool {
        $calls[] = $name;
        return false;
    }, 'ev_c');
    $out['set event handler'] = $handle($h);
    $p = $poster('ev_c');
    for ($until = microtime(true) + 20; $calls === [] && microtime(true) < $until; usleep(20000)) {
        ibase_free_result(ibase_query($db, 'select 1 from rdb$database'));
    }
    proc_terminate($p);
    proc_close($p);
    $out['event handler calls'] = $calls;
    $out['free event handler'] = ibase_free_event_handler($h);
}

$out['commit default'] = ibase_commit($db);
$out['close'] = ibase_close($db);

$db = ibase_pconnect($database, $user, $password, 'UTF8');
$out['pconnect'] = [$handle($db), ibase_fetch_row(ibase_query($db, 'select 1 from rdb$database'))];
ibase_commit($db);

// services; the calls without output return before the work is done, so each gets a connection and a moment
// "host/port:path"; an IPv6 host is in brackets and has colons of its own: "[::1]/3050:path"
preg_match('~^(\[[^\]]*\][^:]*|[^:]*):(.*)$~s', $database, $m);
[, $host, $path] = $m;
$attach = static fn () => ibase_service_attach($host, $user, $password);
$mask = static fn ($text) => is_string($text) ? preg_replace(['~/\S+\.f(db|bk)~', '/\{[0-9A-F-]+\}/', '/\d+/'], ['FILE', 'GUID', 'N'], $text) : $text;
$svc = $attach();
$out['service attach'] = $handle($svc);
$out['server version'] = ibase_server_info($svc, IBASE_SVC_SERVER_VERSION);
$out['server implementation'] = ibase_server_info($svc, IBASE_SVC_IMPLEMENTATION);
$out['server env'] = array_map(static fn ($i) => ibase_server_info($svc, $i), [IBASE_SVC_GET_ENV, IBASE_SVC_GET_ENV_LOCK, IBASE_SVC_GET_ENV_MSG, IBASE_SVC_USER_DBPATH]);
$info = ibase_server_info($svc, IBASE_SVC_SVR_DB_INFO);
$out['server databases'] = [array_slice(array_keys($info), 0, 3), in_array($path, $info, true)];
// SYSDBA only: other tests may add users at the same time
$out['server users'] = array_values(array_filter(ibase_server_info($svc, IBASE_SVC_GET_USERS), static fn ($u) => $u['user_name'] === 'SYSDBA'));
$out['db info header'] = $mask(ibase_db_info($svc, $path, IBASE_STS_HDR_PAGES));
$out['db info bad option'] = ibase_db_info($svc, $path, 3);
$out['maintain bad option'] = ibase_maintain_db($svc, $path, 3);
$out['service detach'] = ibase_service_detach($svc);
ibase_close($db);

$newUser = 'IBT' . strtoupper(bin2hex(random_bytes(5)));
$userRow = static function () use ($attach, $newUser) {
    usleep(500000);
    $svc = $attach();
    foreach (ibase_server_info($svc, IBASE_SVC_GET_USERS) as $u) {
        if ($u['user_name'] === $newUser) {
            return array_diff_key($u, ['user_name' => 1]);
        }
    }
    return null;
};
$out['add user'] = [ibase_add_user($attach(), $newUser, bin2hex(random_bytes(6)), 'First', null, 'Last'), $userRow()];
$out['modify user'] = [ibase_modify_user($attach(), $newUser, bin2hex(random_bytes(6)), 'Second'), $userRow()];
$out['delete user'] = [ibase_delete_user($attach(), $newUser), $userRow()];

$out['maintain'] = [ibase_maintain_db($attach(), $path, IBASE_PRP_SWEEP_INTERVAL, 4321)];
usleep(500000);
$out['maintain'][] = ibase_maintain_db($attach(), $path, IBASE_PRP_WRITE_MODE, IBASE_PRP_WM_ASYNC);
usleep(500000);
$db = ibase_connect($database, $user, $password, 'UTF8');
$out['maintain'][] = ibase_fetch_row(ibase_query($db, 'select mon$sweep_interval, mon$forced_writes from mon$database'));
ibase_close($db);

$svc = $attach();
$out['backup'] = $mask(ibase_backup($svc, $path, "$path.fbk", 0, true));
// php-firebird 6.1.1 mixes up the two paths, so there it takes the wrong order to restore anything
$files = extension_loaded('interbase') ? ["$path.r.fdb", "$path.fbk"] : ["$path.fbk", "$path.r.fdb"];
$out['restore'] = $mask(ibase_restore($svc, $files[0], $files[1], IBASE_RES_CREATE, true));
$db = ibase_connect($host . ':' . "$path.r.fdb", $user, $password, 'UTF8');
$out['restored'] = ibase_fetch_row(ibase_query($db, 'select count(*) from t'));
ibase_drop_db($db);
$out['backup error'] = ibase_backup($svc, "$path.missing", "$path.fbk", 0, true);
$out['warnings'] = str_replace($path, 'FILE', $out['warnings']);

$db = ibase_connect($database, $user, $password, 'UTF8');
$out['drop db'] = ibase_drop_db($db);

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRETTY_PRINT), "\n";
