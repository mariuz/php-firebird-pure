<?php

// php-firebird's ibase_* and this library's firebird_* in one process, on one database.
// Usage: php side_by_side.php <database> <user> <password>     prints one JSON object; needs the interbase extension

declare(strict_types=1);

require \dirname(__DIR__, 2) . '/src/autoload.php';
if ((string) getenv('FB_AUTH_PLUGIN') !== '') {
    FirebirdPure\Ibase\Runtime::$connectionOptions['authPlugin'] = getenv('FB_AUTH_PLUGIN');
}

[, $name, $user, $password] = $argv;
$warnings = [];
set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
    $warnings[] = trim($msg);
    return true;
}, E_WARNING | E_USER_WARNING);

$out = [
    'ibase_connect is the extension' => (new ReflectionFunction('ibase_connect'))->isInternal(),
    'firebird_connect is this library' => !(new ReflectionFunction('firebird_connect'))->isInternal(),
];
// the IBASE_* constants are shared: the extension's, where it has them, must have this library's values
preg_match_all("/'(IBASE_\\w+)' => (\\d+)/", (string) file_get_contents(\dirname(__DIR__, 2) . '/src/ibase.php'), $m, PREG_SET_ORDER);
$extConstants = get_defined_constants(true)['interbase'];
$out['constants'] = [\count($m) > 50, array_values(array_filter(array_map(
    static fn (array $c): ?string => array_key_exists($c[1], $extConstants) && $extConstants[$c[1]] !== (int) $c[2] ? $c[1] : null,
    $m,
)))];
$ext = ibase_connect($name, $user, $password, 'UTF8');
$pure = firebird_connect($name, $user, $password, 'UTF8');
$out['handles'] = [get_debug_type($ext), get_debug_type($pure)];
firebird_query($pure, 'create table sb (id integer, s varchar(20))');
firebird_commit($pure);
ibase_query($ext, "insert into sb values (1, 'from the extension')");
ibase_commit($ext);
firebird_query($pure, "insert into sb values (2, 'from firebird-pure')");
firebird_commit($pure);
$rows = static function ($fetch, $result): array {
    $all = [];
    while ($row = $fetch($result)) {
        $all[] = $row;
    }
    return $all;
};
$out['read by the extension'] = $rows('ibase_fetch_row', ibase_query($ext, 'select id, s from sb order by id'));
$out['read by firebird-pure'] = $rows('firebird_fetch_row', firebird_query($pure, 'select id, s from sb order by id'));
// each API keeps its own error state and its own handles
$out['pure error'] = [firebird_query($pure, 'select * from no_such_table'), firebird_errcode(), ibase_errcode()];
try {
    ibase_query($pure, 'select 1 from rdb$database');
    $out['pure handle to ibase_query'] = 'accepted';
} catch (TypeError $e) {
    $out['pure handle to ibase_query'] = 'TypeError';
}
try {
    firebird_query($ext, 'select 1 from rdb$database');
    $out['extension handle to firebird_query'] = 'accepted';
} catch (TypeError $e) {
    $out['extension handle to firebird_query'] = $e->getMessage();
}
$out['close'] = [ibase_close($ext), firebird_close($pure)];
$out['warnings'] = $warnings;
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
