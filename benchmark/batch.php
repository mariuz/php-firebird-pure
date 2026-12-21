<?php

/**
 * Batch inserts (Connection::batch(), Firebird 4 and later) against one execute per row.
 *
 *   php benchmark/batch.php
 *
 * The server comes from FB_HOST, FB_PORT, FB_USER, FB_PASSWORD and FB_DIR, as in bench.php. The rows are those
 * of its insert test: 5,000 rows with 9 parameters, one prepared statement, then a commit. Each way runs once to warm
 * up, then 7 times, taking turns; the median is printed. pdo_firebird joins in when it is loaded. It has no batches.
 */

declare(strict_types=1);

use FirebirdPure\Connection;

require __DIR__ . '/../src/autoload.php';

$o = [
    'host' => getenv('FB_HOST') ?: 'localhost',
    'port' => (int) (getenv('FB_PORT') ?: 3050),
    'user' => getenv('FB_USER') ?: 'SYSDBA',
    'password' => getenv('FB_PASSWORD') ?: 'masterkey',
    'database' => rtrim(getenv('FB_DIR') ?: '/var/lib/firebird/data', '/') . '/batch_' . bin2hex(random_bytes(5)) . '.fdb',
];
$c = new Connection($o + ['create' => true]);
$tr = $c->startTransaction();
$c->executeImmediate($tr, 'create table bench_ins (id integer, big bigint, name varchar(60), amount numeric(12,4), ratio double precision,
    ts timestamp, d date, flag boolean, note varchar(200))');
$c->commit($tr);

$rows = [];
for ($i = 0; $i < 5000; $i++) {
    $rows[] = [$i, $i * 1000000007, "Zeile $i – żółć ☃", sprintf('%d.%04d', $i, $i % 10000), $i / 7,
        date('Y-m-d H:i:s', 1767225600 + $i), date('Y-m-d', 1767225600 + $i * 86400), $i % 2 === 0, $i % 3 ? "note $i" : null];
}
$sql = 'insert into bench_ins values (?, ?, ?, ?, ?, ?, ?, ?, ?)';

$ways = [
    'one execute per row' => static function () use ($c, $sql, $rows): void {
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, $sql);
        foreach ($rows as $row) {
            $st->execute($tr, $row);
        }
        $c->commit($tr);
    },
    'batch' => static function () use ($c, $sql, $rows): void {
        $tr = $c->startTransaction();
        $b = $c->batch($tr, $sql);
        foreach ($rows as $row) {
            $b->add($row);
        }
        $b->execute($tr);
        $c->commit($tr);
    },
];
$pdo = null;
if (extension_loaded('pdo_firebird')) {
    $pdo = new \PDO("firebird:dbname={$o['host']}/{$o['port']}:{$o['database']};charset=UTF8", $o['user'], $o['password'],
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $ways['pdo_firebird, one execute per row'] = static function () use (&$pdo, $sql, $rows): void {
        $pdo->beginTransaction();
        $st = $pdo->prepare($sql);
        foreach ($rows as $row) {
            $st->execute($row);
        }
        $pdo->commit();
    };
}

$times = [];
for ($run = 0; $run < 8; $run++) {
    foreach ($ways as $name => $f) {
        $t = hrtime(true);
        $f();
        if ($run > 0) {
            $times[$name][] = (hrtime(true) - $t) / 1e6;
        }
        $tr = $c->startTransaction();
        $st = $c->prepare($tr, 'select count(*) from bench_ins');
        $st->execute($tr);
        if ($st->fetch() !== [5000]) {
            throw new \RuntimeException("$name did not store 5000 rows");
        }
        $st->free();
        $c->executeImmediate($tr, 'delete from bench_ins');
        $c->commit($tr);
    }
}
printf("%s, PHP %s, 5,000 rows\n", $c->serverVersion(), PHP_VERSION);
foreach ($times as $name => $t) {
    sort($t);
    printf("%-36s median %6.0f ms, from %.0f to %.0f\n", $name, $t[3], $t[0], $t[6]);
}
unset($ways, $f);
$pdo = null;
$c->dropDatabase();
