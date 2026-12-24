<?php

// Persistent connections: PDO with ATTR_PERSISTENT and ibase_pconnect(), in one process.
// Usage: php persistent.php <ext|pure> <database> <user> <password>     prints one JSON object
// "ext" needs pdo_firebird and php-firebird; run "pure" without them (php -n).

declare(strict_types=1);

if ($argv[1] === 'pure') {
    require \dirname(__DIR__, 2) . '/src/autoload.php';
}
[, $impl, $name, $user, $password] = $argv;
$auth = [];
if ($impl === 'pure') {
    if ((string) getenv('FB_AUTH_PLUGIN') !== '') {
        FirebirdPure\Ibase\Runtime::$connectionOptions['authPlugin'] = getenv('FB_AUTH_PLUGIN');
        $auth = ['authPlugin' => getenv('FB_AUTH_PLUGIN')];
    }
    $pdoClass = FirebirdPure\PDO::class;
} else {
    $pdoClass = \PDO::class;
}
$dsn = "firebird:dbname=$name;charset=UTF8";
$pdo = static fn (array $options = []): \PDO|FirebirdPure\PDO => new $pdoClass($dsn, $user, $password, $options + [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + $auth);
$id = static fn ($db): int => (int) $db->query('select current_connection from rdb$database')->fetchColumn();
$out = ['implementation' => $impl];

$a = $pdo([\PDO::ATTR_PERSISTENT => true]);
$out['pdo attribute'] = [$a->getAttribute(\PDO::ATTR_PERSISTENT), $pdo()->getAttribute(\PDO::ATTR_PERSISTENT)];
$a->exec('recreate table pp (id integer)');
$first = $id($a);
$a->beginTransaction();
$a->exec('insert into pp values (1)');
unset($a);
$b = $pdo([\PDO::ATTR_PERSISTENT => true]);
$out['pdo reused after unset'] = $id($b) === $first;
$out['pdo open transaction rolled back'] = [(int) $b->query('select count(*) from pp')->fetchColumn(), $b->inTransaction()];
$c = $pdo([\PDO::ATTR_PERSISTENT => 1]);
$out['pdo two at once share'] = $id($c) === $id($b);
$out['pdo "1" persistent, "0" not'] = [
    $id($pdo([\PDO::ATTR_PERSISTENT => '1'])) === $first,
    $id($pdo([\PDO::ATTR_PERSISTENT => '0'])) === $first,
];
$named = $pdo([\PDO::ATTR_PERSISTENT => 'reports']);
$out['pdo named set'] = [$id($named) === $first, $id($pdo([\PDO::ATTR_PERSISTENT => 'reports'])) === $id($named)];
$out['pdo not persistent'] = $id($pdo()) === $first;
// autocommit work done through a persistent PDO stays
$c->exec('insert into pp values (2)');
unset($b, $c, $named);
$out['pdo autocommit kept'] = (int) $pdo([\PDO::ATTR_PERSISTENT => true])->query('select count(*) from pp')->fetchColumn();

$iid = static function ($link): int {
    $r = ibase_query($link, 'select current_connection from rdb$database');
    $v = ibase_fetch_row($r)[0];
    ibase_free_result($r);
    return (int) $v; // a string on 32-bit PHP
};
$l = ibase_pconnect($name, $user, $password, 'UTF8');
$linkId = $iid($l);
ibase_query($l, 'insert into pp values (3)');
$t = ibase_trans($l);
ibase_query($t, 'insert into pp values (4)');
$out['ibase close'] = ibase_close($l);
try {
    ibase_query($l, 'select 1 from rdb$database');
    $out['ibase closed link'] = 'usable';
} catch (\TypeError $e) {
    $out['ibase closed link'] = $e->getMessage();
}
$l2 = ibase_pconnect($name, $user, $password, 'UTF8');
$out['ibase reused after close'] = $iid($l2) === $linkId;
$r = ibase_query($l2, 'select id from pp where id > 2 order by id');
$rows = [];
while ($row = ibase_fetch_row($r)) {
    $rows[] = $row[0];
}
ibase_free_result($r);
$out['ibase default committed, others rolled back'] = $rows;
$l3 = ibase_connect($name, $user, $password, 'UTF8');
$out['ibase_connect gives the same link'] = [$l3 === $l2, $iid($l3) === $linkId];
ibase_close($l3);
$l4 = ibase_connect($name, $user, $password, 'UTF8');
$out['ibase_connect takes the closed persistent one'] = $iid($l4) === $linkId;
ibase_close($l4);
$plain = ibase_connect($name, $user, $password, 'NONE');
$plainId = $iid($plain);
ibase_close($plain);
$out['ibase plain link really closed'] = $iid(ibase_pconnect($name, $user, $password, 'NONE')) !== $plainId;

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
