<?php

// ibase_trans() over two databases; run with this library and with php-firebird, the results must agree.
// Usage: php ibase_twophase.php <database a> <database b> <user> <password>     prints one JSON object

declare(strict_types=1);

if (!\extension_loaded('interbase')) {
    require \dirname(__DIR__, 2) . '/src/autoload.php';
    if ((string) getenv('FB_AUTH_PLUGIN') !== '') {
        FirebirdPure\Ibase\Runtime::$connectionOptions['authPlugin'] = getenv('FB_AUTH_PLUGIN');
    }
}

[, $nameA, $nameB, $user, $password] = $argv;
$out = ['implementation' => \extension_loaded('interbase') ? 'extension' : 'pure'];
$a = ibase_connect($nameA, $user, $password, 'UTF8');
$b = ibase_connect($nameB, $user, $password, 'UTF8');
foreach ([$a, $b] as $db) {
    ibase_query($db, 'create table t (id integer not null primary key)');
    ibase_commit($db);
}
$rows = static function () use ($a, $b): array {
    $r = [];
    foreach (['a' => $a, 'b' => $b] as $k => $db) {
        $res = ibase_query($db, 'select id from t order by id');
        $r[$k] = [];
        while ($row = ibase_fetch_row($res)) {
            $r[$k][] = $row[0];
        }
        ibase_free_result($res);
        ibase_commit($db);
    }
    return $r;
};

$tr = ibase_trans($a, $b);
$out['insert a'] = ibase_query($a, $tr, 'insert into t values (1)');
$out['insert b'] = ibase_query($b, $tr, 'insert into t values (2)');
$out['execute b'] = ibase_execute(ibase_prepare($b, $tr, 'insert into t values (?)'), 3);
$out['select a'] = ibase_fetch_row(ibase_query($a, $tr, 'select count(*) from t'));
$out['transaction alone'] = [@ibase_query($tr, 'select 1 from rdb$database'), trim((string) ibase_errmsg())];
$out['rows before commit'] = $rows();
$out['commit'] = ibase_commit($tr);
$out['rows after commit'] = $rows();

$tr = ibase_trans($a, $b);
ibase_query($a, $tr, 'insert into t values (10)');
ibase_query($b, $tr, 'insert into t values (20)');
$out['rollback'] = ibase_rollback($tr);
$out['rows after rollback'] = $rows();

$tr = ibase_trans($a, $b);
ibase_query($a, $tr, 'insert into t values (11)');
$out['commit retaining'] = ibase_commit_ret($tr);
ibase_query($b, $tr, 'insert into t values (21)');
$out['rollback retaining'] = ibase_rollback_ret($tr);
ibase_query($b, $tr, 'insert into t values (22)');
$out['commit after retaining'] = ibase_commit($tr);
$out['rows after retaining'] = $rows();

// the flags before a link apply to it
$tr = ibase_trans(IBASE_READ, $a, IBASE_WRITE, $b);
$out['write in read-only part'] = [@ibase_query($a, $tr, 'insert into t values (30)'), trim((string) ibase_errmsg())];
$out['write in the other part'] = ibase_query($b, $tr, 'insert into t values (30)');
// an error in one part leaves the transaction usable
$out['duplicate'] = [@ibase_query($b, $tr, 'insert into t values (30)'), ibase_errcode()];
$out['commit with flags'] = ibase_commit($tr);
$out['rows after flags'] = $rows();

// a transaction on one link, used with the other link
$tr = ibase_trans($a);
$out['wrong link'] = @ibase_query($b, $tr, 'insert into t values (40)');
ibase_rollback($tr);
$out['rows at the end'] = $rows();
ibase_close($a);
ibase_close($b);
echo json_encode($out);
