<?php

// Lock timeouts, IBASE_CREATE, ibase_name_result() and ibase_query_affected_rows(); run with this library and with
// php-firebird, the results must agree.
// Usage: php ibase_extras.php <database> <user> <password>     prints one JSON object

declare(strict_types=1);

if (!\extension_loaded('interbase')) {
    require \dirname(__DIR__, 2) . '/src/autoload.php';
    if ((string) getenv('FB_AUTH_PLUGIN') !== '') {
        FirebirdPure\Ibase\Runtime::$connectionOptions['authPlugin'] = getenv('FB_AUTH_PLUGIN');
    }
}

[, $name, $user, $password] = $argv;
$out = ['implementation' => \extension_loaded('interbase') ? 'extension' : 'pure'];
$warnings = [];
set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
    $warnings[] = trim($msg);
    return true;
}, E_WARNING | E_USER_WARNING);
$took = static function (callable $f): array {
    $t = microtime(true);
    $r = $f();
    return [$r, round(microtime(true) - $t)];
};

$db = ibase_connect($name, $user, $password, 'UTF8');
ibase_query($db, 'create table t (id integer not null primary key, s varchar(10))');
ibase_commit($db);
ibase_query($db, "insert into t values (1, 'a')");
ibase_query($db, "insert into t values (2, 'b')");
ibase_commit($db);

// lock timeouts: a second link to the same database waits for the row the first one changed
$other = ibase_connect($name, $user, $password, 'NONE');
$t1 = ibase_trans(IBASE_WRITE | IBASE_CONCURRENCY | IBASE_NOWAIT, $db);
ibase_query($db, $t1, "update t set s = 'x' where id = 1");
// with IBASE_REC_VERSION too, php-firebird 6.1.1 writes 9 bytes into its 8-byte transaction parameter buffer; on
// 32-bit PHP that corrupts the timeout, and the statement waits for 43 minutes instead of 2 seconds
$recVersion = PHP_INT_SIZE === 8 ? IBASE_REC_VERSION : 0;
$t2 = ibase_trans(IBASE_WRITE | IBASE_COMMITTED | $recVersion | IBASE_WAIT | IBASE_LOCK_TIMEOUT, 2, $other);
[$r, $seconds] = $took(static fn () => @ibase_query($other, $t2, "update t set s = 'y' where id = 1"));
$out['lock timeout'] = [$r, ibase_errcode(), $seconds];
ibase_rollback($t2);
$t2 = ibase_trans(IBASE_WRITE | IBASE_COMMITTED | IBASE_REC_VERSION | IBASE_NOWAIT, $other);
[$r, $seconds] = $took(static fn () => @ibase_query($other, $t2, "update t set s = 'y' where id = 1"));
$out['no wait'] = [$r, ibase_errcode(), $seconds];
ibase_rollback($t2);
ibase_rollback($t1);
$warnings = [];
$t = ibase_trans(IBASE_WAIT | IBASE_LOCK_TIMEOUT, 0, $other);
ibase_rollback($t);
$t = ibase_trans(IBASE_WAIT | IBASE_LOCK_TIMEOUT, $other);
ibase_rollback($t);
$out['timeout warnings'] = $warnings;
// the flags alone, without a link: the default link (the last one connected)
$t = ibase_trans(IBASE_READ);
$out['read only'] = [@ibase_query($t, "update t set s = 'z'"), ibase_errcode()];
ibase_rollback($t);
ibase_close($other);

// a named cursor, for UPDATE ... WHERE CURRENT OF
$tr = ibase_trans($db);
$res = ibase_query($db, $tr, 'select id, s from t order by id for update');
$out['name result'] = ibase_name_result($res, 'C1');
$out['first row'] = ibase_fetch_row($res);
$out['update current'] = ibase_query($db, $tr, "update t set s = 'cur' where current of C1");
ibase_free_result($res);
$out['bad cursor'] = [@ibase_query($db, $tr, "update t set s = 'no' where current of NOSUCH"), ibase_errcode()];
ibase_commit($tr);
$out['after cursor'] = ibase_fetch_row(ibase_query($db, 'select s from t where id = 1'));

// rows changed by the last run of a query
$q = ibase_prepare($db, 'update t set s = ? where id >= ?');
$out['affected before'] = ibase_query_affected_rows($q);
ibase_execute($q, 'q', 1);
$out['affected'] = ibase_query_affected_rows($q);
ibase_execute($q, 'q', 2);
$out['affected again'] = ibase_query_affected_rows($q);
$res = ibase_query($db, 'select id from t');
$out['affected by a select'] = ibase_query_affected_rows($res);
ibase_free_result($res);
ibase_commit($db);

// CREATE DATABASE without a link
$path = substr($name, 0, strrpos($name, '/') + 1) . 'ibcreate_' . bin2hex(random_bytes(4)) . '.fdb';
$sql = "CREATE DATABASE '$path' USER '$user' PASSWORD '$password' PAGE_SIZE = 16384 DEFAULT CHARACTER SET WIN1252";
$new = ibase_query(IBASE_CREATE, $sql);
$out['create'] = \is_resource($new) || \is_object($new);
$row = ibase_fetch_row(ibase_query('select mon$page_size, trim(rdb$character_set_name) from mon$database, rdb$database'));
$out['created'] = $row;
$out['default link is the new one'] = ibase_fetch_row(ibase_query('select count(*) from rdb$relations where rdb$relation_name = \'T\''));
ibase_commit($new);
$out['drop created'] = ibase_drop_db($new);
$path2 = substr($path, 0, -4) . 'b.fdb';
$new = ibase_query(IBASE_CREATE, "create database \"$path2\" user \"$user\" password '$password' set names 'UTF8'");
$out['created with set names'] = ibase_fetch_row(ibase_query($new, 'select trim(coalesce(rdb$character_set_name, \'NONE\')), iif(current_connection > 0, 1, 0) from rdb$database'));
ibase_commit($new);
$out['drop second'] = ibase_drop_db($new);
$out['not a create'] = [@ibase_query(IBASE_CREATE, 'select 1 from rdb$database'), ibase_errcode()];

$out['drop db'] = ibase_drop_db($db);
echo json_encode($out);
