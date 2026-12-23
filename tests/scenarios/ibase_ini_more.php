<?php

// The ibase.* settings other than those of ibase_ini.php: default_trans_params, default_lock_timeout, timeformat_tz,
// timestampformat_tz, legacy_flags and warnings. Run with this library and with php-firebird, with the same -d settings
// (see IbaseTest::testMoreIniSettings()); the results must agree.
// Usage: php -d ibase.... ibase_ini_more.php <database> <user> <password> <server major version>     prints one JSON object

declare(strict_types=1);

if (!\extension_loaded('interbase')) {
    require \dirname(__DIR__, 2) . '/src/autoload.php';
    if ((string) getenv('FB_AUTH_PLUGIN') !== '') {
        FirebirdPure\Ibase\Runtime::$connectionOptions['authPlugin'] = getenv('FB_AUTH_PLUGIN');
    }
}

[, $name, $user, $password, $major] = $argv;
$out = ['implementation' => \extension_loaded('interbase') ? 'extension' : 'pure'];
$warnings = [];
set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
    $warnings[] = ($no === E_NOTICE || $no === E_USER_NOTICE ? 'notice: ' : '') . trim($msg);
    return true;
}, E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE);
$shape = static fn ($v) => \is_resource($v) || \is_object($v) ? 'handle' : $v;
$all = static function ($result): array {
    $rows = [];
    while ($row = ibase_fetch_row($result)) {
        $rows[] = $row;
    }
    return $rows;
};

$db = ibase_connect($name, $user, $password, 'UTF8');
// the default transaction, as the server sees it
$out['default transaction'] = ibase_fetch_row(ibase_query($db, 'select mon$isolation_mode, mon$read_only, mon$lock_timeout, mon$auto_undo
    from mon$transactions where mon$transaction_id = current_transaction'));
$out['warnings at start'] = $warnings;
$warnings = [];
ibase_commit($db);

ibase_query($db, 'create table m (id integer not null primary key, s varchar(10), d date, t time, ts timestamp)');
ibase_query($db, 'create procedure p (x integer) as begin update m set s = s where id = :x; end');
ibase_query($db, 'create procedure q (x integer) returns (y integer) as begin y = x * 2; end');
ibase_commit($db);

// what ibase_query() and ibase_execute() return, and what the affected-rows functions say
$r = ibase_query($db, "insert into m values (1, 'a', '2026-12-23', '18:45:01', '2026-12-23 18:45:01')");
$out['insert result'] = $shape($r);
$out['affected after insert'] = ibase_affected_rows($db);
$out['query affected after insert'] = \is_resource($r) || \is_object($r) ? ibase_query_affected_rows($r) : 'no handle';
ibase_query($db, "insert into m values (2, 'b', null, null, null)");
$r = ibase_query($db, "update m set s = 'c' where id > 0");
$out['update result'] = $shape($r);
$out['affected after update'] = ibase_affected_rows($db);
$out['query affected after update'] = \is_resource($r) || \is_object($r) ? ibase_query_affected_rows($r) : 'no handle';
$r = ibase_query($db, 'update m set s = s where id = 99');
$out['update none'] = [$shape($r), ibase_affected_rows($db)];
$out['fetch from an update'] = \is_resource($r) || \is_object($r) ? ibase_fetch_row($r) : 'no handle';
$warnings = [];
$out['warnings of fetching an update'] = $warnings;
$p = ibase_prepare($db, 'delete from m where id = ?');
$r = ibase_execute($p, 99);
$out['execute delete none'] = [$shape($r), ibase_affected_rows($db)];
$out['execute procedure'] = [$shape(ibase_query($db, 'execute procedure p 1')), ibase_affected_rows($db)];
$out['execute procedure with output'] = [$shape($r = ibase_query($db, 'execute procedure q 4')), \is_resource($r) || \is_object($r) ? ibase_fetch_row($r) : $r];
$out['select'] = $shape(ibase_query($db, 'select id from m'));
ibase_commit($db);

// a cursor executed again while open
$warnings = [];
$p = ibase_prepare($db, 'select id from m order by id');
$r1 = ibase_execute($p);
$first = ibase_fetch_row($r1);
$r2 = ibase_execute($p);
$out['execute an open cursor again'] = [$first, ibase_fetch_row($r2), $warnings];
$warnings = [];
$p = ibase_prepare($db, 'execute procedure q ?');
ibase_execute($p, 1);
ibase_execute($p, 2);
$out['execute a procedure again'] = $warnings;
ibase_commit($db);

// IBASE_UNIXTIME, with the time zone of PHP and of the system set apart by the test
$r = ibase_query($db, 'select d, t, ts from m where id = 1');
$out['unixtime'] = ibase_fetch_row($r, IBASE_UNIXTIME);
$out['zones'] = [date_default_timezone_get(), getenv('TZ')];

// zoned types (Firebird 4 and later)
if ((int) $major >= 4) {
    ibase_query($db, 'create table z (id integer, tz time with time zone, tsz timestamp with time zone)');
    ibase_commit($db);
    $ins = ibase_prepare($db, 'insert into z values (?, ?, ?)');
    $out['insert zoned'] = [
        $shape(ibase_execute($ins, 1, '18:45:01 Europe/Bucharest', '2026-12-23 18:45:01 Europe/Bucharest')),
        $shape(ibase_execute($ins, 2, '18.45 Europe/Bucharest', '23/12/2026 18.45 Europe/Bucharest')),
        $shape(ibase_execute($ins, 3, '07:08:09 +02:00', '2026-12-24 07:08:09 +02:00')),
        $shape(ibase_execute($ins, 4, '07.08', '24/12/2026 07.08')),
        // objects keep their zone: a region by name, an offset or an abbreviation as an offset
        $shape(ibase_execute($ins, 5, new DateTimeImmutable('2026-12-23 18:45:01.25', new DateTimeZone('Europe/Bucharest')),
            new DateTimeImmutable('2026-07-01 18:45:01.25', new DateTimeZone('Europe/Bucharest')))),
        $shape(ibase_execute($ins, 6, new DateTimeImmutable('2026-12-23 18:45:01 +05:30'), new DateTime('2026-12-23 18:45:01 EET'))),
    ];
    $warnings = [];
    ibase_commit($db);
    $out['zoned'] = $all(ibase_query($db, 'select id, tz, tsz, cast(tz as varchar(60)), cast(tsz as varchar(60)) from z order by id'));
    $out['zoned unixtime'] = ibase_fetch_row(ibase_query($db, 'select tsz from z where id = 1'), IBASE_UNIXTIME);
}

ibase_close($db);
$out['warnings'] = $warnings;
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
