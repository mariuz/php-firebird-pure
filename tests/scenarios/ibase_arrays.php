<?php

// Arrays through the ibase_* functions of this library (php-firebird 6.1.1 has no support for them).
// Usage: php ibase_arrays.php <database> <user> <password>     prints one JSON object

declare(strict_types=1);

require \dirname(__DIR__, 2) . '/src/autoload.php';
if ((string) getenv('FB_AUTH_PLUGIN') !== '') {
    FirebirdPure\Ibase\Runtime::$connectionOptions['authPlugin'] = getenv('FB_AUTH_PLUGIN');
}

[, $name, $user, $password] = $argv;
$out = ['implementation' => \extension_loaded('interbase') ? 'extension' : 'pure'];
$db = ibase_connect($name, $user, $password, 'UTF8');
ibase_query($db, 'create table a (id integer, v integer[2], b blob)');
ibase_commit($db);
$out['query'] = ibase_query($db, 'insert into a values (1, ?, ?)', [1, 2], 'blob');
$out['execute'] = ibase_execute(ibase_prepare($db, 'insert into a values (2, ?, null)'), [3, 4]);
$res = ibase_query($db, 'select v, b from a order by id');
$out['row'] = ibase_fetch_row($res, IBASE_FETCH_ARRAYS | IBASE_FETCH_BLOBS);
$out['assoc'] = ibase_fetch_assoc($res, IBASE_FETCH_ARRAYS);
$id = ibase_fetch_row(ibase_query($db, 'select v from a where id = 1'))[0];
$out['id'] = preg_match('/^0x[0-9a-f]{16}$/', $id);
ibase_query($db, 'insert into a (id, v) values (3, ?)', $id);
$out['copied by id'] = ibase_fetch_row(ibase_query($db, 'select v from a where id = 3'), IBASE_FETCH_ARRAYS);
$out['error'] = [@ibase_query($db, 'insert into a (id, v) values (4, ?)', [1]), trim((string) ibase_errmsg())];
$out['drop db'] = ibase_drop_db($db);
echo json_encode($out);
