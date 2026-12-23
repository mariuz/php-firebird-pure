<?php

// The ibase.* php.ini settings: default database, user, password and character set, the date formats (for columns read
// and for string parameters) and max_links. Run with this library and with php-firebird, with the same -d settings
// (see IbaseTest::testIniSettings()); the results must agree.
// Usage: php -d ibase.default_db=... ... ibase_ini.php     prints one JSON object

declare(strict_types=1);

if (!\extension_loaded('interbase')) {
    require \dirname(__DIR__, 2) . '/src/autoload.php';
    if ((string) getenv('FB_AUTH_PLUGIN') !== '') {
        FirebirdPure\Ibase\Runtime::$connectionOptions['authPlugin'] = getenv('FB_AUTH_PLUGIN');
    }
}

$out = ['implementation' => \extension_loaded('interbase') ? 'extension' : 'pure'];
$warnings = [];
set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
    $warnings[] = trim($msg);
    return true;
}, E_WARNING | E_USER_WARNING);
$try = static function (callable $f) use (&$warnings) {
    $warnings = [];
    $r = $f();
    return [$r === false ? false : $r, ibase_errmsg(), $warnings];
};
$charsetOf = static fn ($link) => trim((string) ibase_fetch_row(ibase_query($link, 'select c.rdb$character_set_name from mon$attachments a
    join rdb$character_sets c on c.rdb$character_set_id = a.mon$character_set_id where a.mon$attachment_id = current_connection'))[0]);

// no arguments: database, user, password and character set from the settings
$db = ibase_connect();
$out['connect with defaults'] = \is_object($db) || \is_resource($db);
$out['user'] = trim((string) ibase_fetch_row(ibase_query($db, 'select current_user from rdb$database'))[0]);
$out['charset'] = $charsetOf($db);

ibase_query($db, 'create table d (id integer, d date, t time, ts timestamp)');
ibase_commit($db);
$ins = ibase_prepare($db, 'insert into d values (?, ?, ?, ?)');
// the settings use day/month/year, which Firebird itself reads as month/day/year or not at all
$out['insert formatted'] = $try(static fn () => ibase_execute($ins, 1, '23/12/2026', '18.45', '23/12/2026 18:45:01'));
// a string that does not match the format goes to Firebird as text
$out['insert Firebird spelling'] = $try(static fn () => ibase_execute($ins, 2, '2026-12-24', '07:08:09', '2026-12-24 07:08:09.1234'));
$out['insert neither'] = $try(static fn () => ibase_execute($ins, 3, 'not a date', null, null));
$out['insert year 0'] = $try(static fn () => ibase_execute($ins, 4, '01/01/0000', null, null));
$out['insert nulls'] = $try(static fn () => ibase_execute($ins, 5, null, null, null));
ibase_commit($db);
$r = ibase_query($db, 'select id, d, t, ts, cast(d as varchar(30)), cast(t as varchar(30)), cast(ts as varchar(30)) from d order by id');
$rows = [];
while ($row = ibase_fetch_row($r)) {
    $rows[] = $row;
}
$out['rows'] = $rows;
$out['unixtime still wins'] = ibase_fetch_row(ibase_query($db, 'select d from d where id = 1'), IBASE_UNIXTIME)[0];

// max_links is 2: the default link is one, a second one with another character set is allowed, a third is not
$name = (string) get_cfg_var('ibase.default_db');
$second = ibase_connect($name, '', '', 'NONE');
$out['second link'] = [\is_object($second) || \is_resource($second), $charsetOf($second)];
$out['same link again'] = $try(static fn () => ibase_connect($name, '', '', 'NONE') === $second);
$out['third link'] = $try(static fn () => ibase_connect($name, '', '', 'WIN1252'));
ibase_close($second);
$third = ibase_connect($name, '', '', 'WIN1252');
$out['after a close'] = [\is_object($third) || \is_resource($third), $charsetOf($third)];
ibase_close($third);

// a service manager connection takes the default user and password too
$host = preg_match('~^(\[[^\]]*\][^:]*|[^:]*):~', $name, $m) ? $m[1] : '';
try {
    $svc = ibase_service_attach($host);
    $out['service attach with defaults'] = \is_object($svc) || \is_resource($svc);
    if ($out['service attach with defaults']) {
        ibase_service_detach($svc);
    }
} catch (\Throwable $e) {
    $out['service attach with defaults'] = get_class($e);
}

ibase_close($db);
$out['warnings'] = $warnings;
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
