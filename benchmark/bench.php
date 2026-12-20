<?php

/**
 * Benchmark of one driver against one Firebird server. Run it once per driver; the ibase_*
 * functions exist once per process, so the extension and this library cannot share one.
 *
 *   php benchmark/bench.php --driver=pdo_firebird --host=localhost --dir=/var/lib/firebird/data --out=result.json
 *
 * --driver   pdo_firebird   PDO with the pdo_firebird extension
 *            php-firebird   ibase_* functions of the interbase extension
 *            pure-pdo       FirebirdPure\PDO
 *            pure-ibase     ibase_* functions of this library (the interbase extension must not be loaded: php -n)
 *            pure-core      FirebirdPure\Connection and Statement, no wrapper
 * --host, --port, --user, --password   the server (defaults: FB_HOST or localhost, 3050, SYSDBA, masterkey)
 * --dir      a directory on the server where a database may be created (default: FB_DIR or /var/lib/firebird/data)
 * --options  extra connection options for the pure drivers as JSON, e.g. '{"wireCompression":true}' or '{"inlineBlobSize":0}'
 * --out      write the result as JSON to this file (default: standard output)
 * --only     comma-separated test keys, to run a part
 *
 * Method: every test runs once as a warm-up, then 5 times (3 times if the warm-up took more
 * than 5 seconds). Wall time and the CPU time of this PHP process (user + system) are recorded
 * for each run. The database is created before and dropped after; that is not measured.
 */

declare(strict_types=1);

use FirebirdPure\Benchmark\Adapter;
use FirebirdPure\Benchmark\CoreAdapter;
use FirebirdPure\Benchmark\IbaseAdapter;
use FirebirdPure\Benchmark\PdoAdapter;
use FirebirdPure\Connection;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/adapters.php';

ini_set('memory_limit', '2G');
$opt = getopt('', ['driver:', 'host:', 'port:', 'user:', 'password:', 'dir:', 'out:', 'only:', 'options:']);
$driver = $opt['driver'] ?? '';
$o = [
    'host' => $opt['host'] ?? (getenv('FB_HOST') ?: 'localhost'),
    'port' => (int) ($opt['port'] ?? (getenv('FB_PORT') ?: 3050)),
    'user' => $opt['user'] ?? (getenv('FB_USER') ?: 'SYSDBA'),
    'password' => $opt['password'] ?? (getenv('FB_PASSWORD') ?: 'masterkey'),
];
$o['database'] = rtrim($opt['dir'] ?? (getenv('FB_DIR') ?: '/var/lib/firebird/data'), '/') . '/bench_' . bin2hex(random_bytes(5)) . '.fdb';
if (isset($opt['options'])) {
    if (!str_starts_with($driver, 'pure-')) {
        fwrite(STDERR, "--options is for the pure drivers only.\n");
        exit(2);
    }
    $o['options'] = json_decode($opt['options'], true, 4, JSON_THROW_ON_ERROR);
}
$only = isset($opt['only']) ? explode(',', $opt['only']) : null;

switch ($driver) {
    case 'pdo_firebird':
        if (!extension_loaded('pdo_firebird')) {
            fwrite(STDERR, "The pdo_firebird extension is not loaded.\n");
            exit(2);
        }
        $a = new PdoAdapter(\PDO::class, $o);
        break;
    case 'php-firebird':
        if (!extension_loaded('interbase')) {
            fwrite(STDERR, "The interbase extension (php-firebird) is not loaded.\n");
            exit(2);
        }
        $a = new IbaseAdapter($o);
        break;
    case 'pure-pdo':
        $a = new PdoAdapter(\FirebirdPure\PDO::class, $o);
        break;
    case 'pure-ibase':
        if (extension_loaded('interbase')) {
            fwrite(STDERR, "The interbase extension is loaded, so ibase_* are its functions. Run with php -n (and -d extension=gmp).\n");
            exit(2);
        }
        $a = new IbaseAdapter($o);
        break;
    case 'pure-core':
        $a = new CoreAdapter($o);
        break;
    default:
        fwrite(STDERR, "--driver must be one of pdo_firebird, php-firebird, pure-pdo, pure-ibase, pure-core\n");
        exit(2);
}
/** @var Adapter $a */

// ---------------------------------------------------------------- database (not measured)

$say = static function (string $s): void {
    fwrite(STDERR, $s . "\n");
};
$setup = new Connection(array_diff_key($o, ['options' => 0]) + ['create' => true, 'charset' => 'UTF8']);
$serverVersion = $setup->serverVersion();
$major = preg_match('/-[A-Z](\d+)\./', $serverVersion, $m) ? (int) $m[1] : 0;
$run = static function (string ...$sqls) use ($setup): void {
    $tr = $setup->startTransaction();
    foreach ($sqls as $sql) {
        $setup->executeImmediate($tr, $sql);
    }
    $setup->commit($tr);
};
$run(
    'create table bench_rows (id integer not null, big bigint, name varchar(50) character set utf8, amount numeric(18,4),
        ratio double precision, ts timestamp, d date, flag boolean)',
    'create table bench_ins (id integer not null, big bigint, name varchar(50) character set utf8, amount numeric(18,4),
        ratio double precision, ts timestamp, d date, flag boolean, note varchar(100) character set utf8)',
    'create table bench_blob (id integer not null primary key, data blob sub_type binary)',
    'create table bench_notes (id integer not null, note blob sub_type text character set utf8)'
);
$run("execute block as declare i integer = 0; begin
    while (i < 100000) do begin
        insert into bench_rows values (:i, :i * 1000000007, 'Zeile ' || :i || ' – żółć ☃ naïve', :i * 1.2345, :i / 7.0e0,
            dateadd(:i second to timestamp '2026-01-01 00:00:00'), dateadd(mod(:i, 3650) day to date '2020-01-01'), mod(:i, 2) = 0);
        i = i + 1;
    end end");
$run("execute block as declare i integer = 0; begin
    while (i < 2000) do begin
        insert into bench_notes values (:i, rpad('Note ' || :i || ' ', 500, 'some text '));
        i = i + 1;
    end end");
if ($major >= 4) {
    $run('create table bench_fb4 (id integer not null, i128 int128, df decfloat(34), tstz timestamp with time zone)');
    $run("execute block as declare i integer = 0; begin
        while (i < 10000) do begin
            insert into bench_fb4 values (:i, :i * cast('1000000000000000000007' as int128), cast(:i as decfloat(34)) / 7,
                dateadd(:i minute to timestamp '2026-01-01 00:00:00 Europe/Bucharest'));
            i = i + 1;
        end end");
}

// ---------------------------------------------------------------- tests

$insertRows = [];
for ($i = 0; $i < 5000; $i++) {
    $insertRows[] = [$i, $i * 1000000007, "Zeile $i – żółć ☃", sprintf('%d.%04d', $i, $i % 10000), $i / 7, date('Y-m-d H:i:s', 1767225600 + $i),
        date('Y-m-d', 1577836800 + 86400 * ($i % 3650)), $i % 2 === 0, "note for row $i"];
}
$blob = [1 => random_bytes(1 << 20), 10 => random_bytes(10 << 20)];
$blobId = 100;
$expect = static function ($got, $want, string $what): void {
    if ($got !== $want) {
        throw new \RuntimeException("$what: expected " . json_encode($want) . ', got ' . json_encode($got));
    }
};
$inTx = static function (callable $fn) use ($a): callable {
    return static function () use ($a, $fn): void {
        $a->begin();
        $fn();
        $a->commit();
    };
};
$fetch = static function (string $table, int $n) use ($a, $expect, $inTx): callable {
    return $inTx(static function () use ($a, $expect, $table, $n): void {
        $expect($a->fetchRows("select first $n * from $table"), [$n, intdiv($n * ($n - 1), 2)], 'rows and sum of ids');
    });
};
$blobWrite = static function (int $mb) use ($a, $blob, &$blobId, $inTx): callable {
    return $inTx(static function () use ($a, $blob, &$blobId, $mb): void {
        $a->blobWrite(++$blobId, $blob[$mb]);
    });
};
$blobRead = static function (int $mb) use ($a, $blob, $expect, $inTx): callable {
    return $inTx(static function () use ($a, $blob, $expect, $mb): void {
        $data = $a->blobRead($mb);
        $expect([strlen($data), md5($data)], [strlen($blob[$mb]), md5($blob[$mb])], 'BLOB content');
    });
};

// key => [title, needs an open connection, the measured work, preparation that is not measured]
$tests = [
    'connect' => ['Connect, attach, detach', false, static function () use ($a): void {
        $a->connect();
        $a->close();
    }],
    'select1' => ['1,000 × SELECT 1 FROM RDB$DATABASE, a new statement each time', true, $inTx(static function () use ($a, $expect): void {
        $expect($a->selectUnprepared('SELECT 1 FROM RDB$DATABASE', 1000), 1000, 'sum');
    })],
    'prepared' => ['1,000 × one prepared SELECT with a parameter', true, $inTx(static function () use ($a, $expect): void {
        $expect($a->selectPrepared('select cast(? as integer) from rdb$database', 1000), 499500, 'sum');
    })],
    'insert' => ['Insert 5,000 rows, 9 parameters, one prepared statement, commit', true, $inTx(static function () use ($a, $expect, $insertRows): void {
        $expect($a->insertRows('insert into bench_ins (id, big, name, amount, ratio, ts, d, flag, note) values (?,?,?,?,?,?,?,?,?)', $insertRows), 5000, 'inserted rows');
    })],
    'fetch10k' => ['Fetch 10,000 rows, 8 columns of mixed types', true, $fetch('bench_rows', 10000)],
    'fetch100k' => ['Fetch 100,000 rows, 8 columns of mixed types', true, $fetch('bench_rows', 100000)],
    'smallblobs' => ['Fetch 2,000 rows, each with a text BLOB of 500 characters', true, $inTx(static function () use ($a, $expect): void {
        $expect($a->fetchNotes('select id, note from bench_notes'), [2000, 1000000], 'rows and characters');
    })],
    'blobw1' => ['Write a 1 MB BLOB, commit', true, $blobWrite(1)],
    'blobr1' => ['Read a 1 MB BLOB', true, $blobRead(1), static function () use ($a, $blob): void {
        $a->begin();
        $a->blobWrite(1, $blob[1]);
        $a->commit();
    }],
    'blobw10' => ['Write a 10 MB BLOB, commit', true, $blobWrite(10)],
    'blobr10' => ['Read a 10 MB BLOB', true, $blobRead(10), static function () use ($a, $blob): void {
        $a->begin();
        $a->blobWrite(10, $blob[10]);
        $a->commit();
    }],
];
if ($major >= 4) {
    $tests['fetchfb4'] = ['Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE', true, $fetch('bench_fb4', 10000)];
}

$measure = static function (callable $fn): array {
    $u0 = getrusage();
    $t0 = hrtime(true);
    $fn();
    $wall = (hrtime(true) - $t0) / 1e6;
    $u1 = getrusage();
    $cpu = ($u1['ru_utime.tv_sec'] - $u0['ru_utime.tv_sec'] + $u1['ru_stime.tv_sec'] - $u0['ru_stime.tv_sec']) * 1e3
        + ($u1['ru_utime.tv_usec'] - $u0['ru_utime.tv_usec'] + $u1['ru_stime.tv_usec'] - $u0['ru_stime.tv_usec']) / 1e3;
    return [round($wall, 3), round($cpu, 3)];
};

$loadBefore = is_readable('/proc/loadavg') ? (float) file_get_contents('/proc/loadavg') : null;
$a->connect();
$version = $a->version();
// what the server says about this driver's connection
$tr = $setup->startTransaction();
$wire = [];
foreach ([
    'select mon$remote_version, mon$wire_crypt_plugin, mon$wire_compressed, mon$auth_method from mon$attachments where mon$attachment_id <> current_connection and mon$system_flag = 0',
    'select mon$remote_version, null, null, mon$auth_method from mon$attachments where mon$attachment_id <> current_connection and mon$system_flag = 0',
] as $sql) {
    try {
        $st = $setup->prepare($tr, $sql);
        $st->execute($tr);
        $row = $st->fetch();
        $st->free();
        $wire = ['protocol' => trim((string) $row[0]), 'crypt' => $row[1] === null ? null : trim((string) $row[1]), 'compressed' => $row[2], 'auth' => trim((string) $row[3])];
        break;
    } catch (\FirebirdPure\FirebirdException $e) {
        // Firebird 3 has no wire columns
    }
}
$setup->commit($tr);
$jit = function_exists('opcache_get_status') && ((@opcache_get_status(false))['jit']['on'] ?? false);
$say(sprintf('%s%s on %s, %s', $version, $jit ? ' with JIT' : '', $serverVersion, json_encode($wire)));

$results = [];
foreach ($tests as $key => $test) {
    if ($only !== null && !in_array($key, $only, true)) {
        continue;
    }
    [$title, $connected, $fn] = $test;
    try {
        if (!$connected) {
            $a->close();
        }
        if (isset($test[3])) {
            $test[3]();
        }
        [$warm] = $measure($fn);
        $runs = $warm > 5000 ? 3 : 5;
        $wall = $cpu = [];
        for ($i = 0; $i < $runs; $i++) {
            [$w, $c] = $measure($fn);
            $wall[] = $w;
            $cpu[] = $c;
        }
        if (!$connected) {
            $a->connect();
        }
        $results[$key] = ['title' => $title, 'warmup' => $warm, 'wall' => $wall, 'cpu' => $cpu];
        sort($wall);
        $say(sprintf('  %-70s %10.1f ms  (%.1f – %.1f)', $title, $wall[intdiv($runs, 2)], $wall[0], $wall[$runs - 1]));
    } catch (\Throwable $e) {
        $results[$key] = ['title' => $title, 'error' => get_class($e) . ': ' . strtok($e->getMessage(), "\n")];
        $say("  $title: FAILED, " . $results[$key]['error']);
        try {
            // start again with a new connection, whatever state the failed one is in
            try {
                $a->close();
            } catch (\Throwable $ignored) {
            }
            $a->connect();
        } catch (\Throwable $e2) {
            $say('  cannot reconnect: ' . $e2->getMessage());
            break;
        }
    }
}
try {
    $a->close();
} catch (\Throwable $e) {
}
unset($a);
gc_collect_cycles();
try {
    $setup->dropDatabase();
} catch (\Throwable $e) {
    $say('could not drop the database: ' . strtok($e->getMessage(), "\n"));
}

$cpuModel = null;
if (is_readable('/proc/cpuinfo') && preg_match('/^model name\s*:\s*(.+)$/m', (string) file_get_contents('/proc/cpuinfo'), $m)) {
    $cpuModel = trim($m[1]);
}
$mem = null;
if (is_readable('/proc/meminfo') && preg_match('/^MemTotal:\s*(\d+) kB/m', (string) file_get_contents('/proc/meminfo'), $m)) {
    $mem = round($m[1] / 1048576, 1);
}
$json = json_encode([
    'driver' => $driver . ($jit ? '+jit' : '') . (empty($o['options']['wireCompression']) ? '' : '+zlib')
        . (($o['options']['inlineBlobSize'] ?? null) === 0 ? '+noinline' : ''),
    'options' => $o['options'] ?? null,
    'driverVersion' => $version,
    'jit' => $jit,
    'php' => PHP_VERSION . (PHP_ZTS ? ' ZTS' : ' NTS') . ', ' . PHP_OS_FAMILY,
    'bigint' => str_starts_with($driver, 'pure') ? \FirebirdPure\Wire\BigInt::backend() : null,
    'server' => $serverVersion,
    'serverMajor' => $major,
    'connection' => $wire,
    'machine' => ['cpu' => $cpuModel, 'cores' => (int) @shell_exec('nproc 2>/dev/null'), 'memoryGb' => $mem, 'kernel' => php_uname('r'), 'arch' => php_uname('m')],
    'loadAverageAtStart' => $loadBefore,
    'date' => gmdate('Y-m-d\TH:i:s\Z'),
    'tests' => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
if (isset($opt['out'])) {
    file_put_contents($opt['out'], $json);
} else {
    echo $json;
}
