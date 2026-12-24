<?php

// The persistent-link settings of php-firebird: ibase.allow_persistent, max_persistent, max_links and
// reuse_connections. Run with this library and with php-firebird, with the same -d settings (see
// IbaseTest::testPersistentIniSettings()); the results must agree.
// Usage: php -d ibase.... ibase_persistent_ini.php <database> <user> <password>     prints one JSON object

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
}, E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE);

// server connections are named A, B, ... in the order they first appear, so the two runs can be compared
$names = [];
$conn = static function ($link) use (&$names): string {
    if ($link === false) {
        return 'false';
    }
    $r = ibase_query($link, 'select current_connection from rdb$database');
    $id = ibase_fetch_row($r)[0];
    ibase_free_result($r);
    return $names[$id] ??= \chr(\ord('A') + \count($names));
};
$step = static function (string $what, $link) use (&$out, &$warnings, $conn): void {
    $out[$what] = [$conn($link), $warnings];
    $warnings = [];
};

$p1 = ibase_pconnect($name, $user, $password, 'UTF8');
$step('pconnect', $p1);
$step('pconnect again', ibase_pconnect($name, $user, $password, 'UTF8'));
$step('connect, same arguments', ibase_connect($name, $user, $password, 'UTF8'));
$p1 && ibase_close($p1);
$step('pconnect after close', $p2 = ibase_pconnect($name, $user, $password, 'UTF8'));
$p2 && ibase_close($p2);
$step('connect after close', ibase_connect($name, $user, $password, 'UTF8'));

$q1 = ibase_pconnect($name, $user, $password, 'NONE');
$step('second pconnect, other charset', $q1);
$q1 && ibase_close($q1);
$step('second pconnect after close', ibase_pconnect($name, $user, $password, 'NONE'));

$c1 = ibase_connect($name, $user, $password, 'WIN1252');
$step('connect, third charset', $c1);
$step('connect, third charset again', ibase_connect($name, $user, $password, 'WIN1252'));
$c1 && ibase_close($c1);
$step('connect, third charset after close', ibase_connect($name, $user, $password, 'WIN1252'));
$step('connect, fourth charset', ibase_connect($name, $user, $password, 'WIN1251'));
$step('pconnect, fifth charset', ibase_pconnect($name, $user, $password, 'ISO8859_1'));

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
