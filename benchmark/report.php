<?php

/**
 * Turn benchmark/results/*.json (written by bench.php) into benchmark/RESULTS.md.
 * Usage: php benchmark/report.php [results directory] [output file]
 */

declare(strict_types=1);

$dir = $argv[1] ?? __DIR__ . '/results';
$outFile = $argv[2] ?? __DIR__ . '/RESULTS.md';
$order = ['pdo_firebird', 'php-firebird', 'pure-pdo', 'pure-ibase', 'pure-core', 'pure-pdo+jit', 'pure-ibase+jit', 'pure-core+jit', 'pure-pdo+zlib', 'pure-pdo+noinline'];
$names = [
    'pdo_firebird' => 'pdo_firebird',
    'php-firebird' => 'php-firebird',
    'pure-pdo' => 'pure, PDO API',
    'pure-ibase' => 'pure, ibase API',
    'pure-core' => 'pure, no wrapper',
    'pure-pdo+jit' => 'pure, PDO API, JIT',
    'pure-ibase+jit' => 'pure, ibase API, JIT',
    'pure-core+jit' => 'pure, no wrapper, JIT',
    'pure-pdo+zlib' => 'pure, PDO API, compressed',
    'pure-pdo+noinline' => 'pure, PDO API, no inline BLOBs',
];

$byServer = [];
foreach (glob($dir . '/*.json') ?: [] as $file) {
    $r = json_decode((string) file_get_contents($file), true);
    if (is_array($r) && isset($r['driver'], $r['tests'])) {
        $byServer[$r['server']][$r['driver']] = $r;
    }
}
if (!$byServer) {
    fwrite(STDERR, "No results in $dir\n");
    exit(1);
}
uksort($byServer, static fn ($a, $b) => strnatcmp(preg_replace('/^.*?-[A-Z]/', '', $a), preg_replace('/^.*?-[A-Z]/', '', $b)));

$median = static function (array $v): float {
    sort($v);
    $n = count($v);
    return $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
};
$ms = static function (float $v): string {
    return $v >= 100 ? number_format($v, 0, '.', ',') : ($v >= 10 ? number_format($v, 1) : number_format($v, 2));
};

$first = reset($byServer);
$any = reset($first);
$dates = [];
foreach ($byServer as $drivers) {
    foreach ($drivers as $r) {
        $dates[] = substr($r['date'], 0, 10);
    }
}
$loads = [];
foreach ($byServer as $drivers) {
    foreach ($drivers as $r) {
        if (isset($r['loadAverageAtStart'])) {
            $loads[] = $r['loadAverageAtStart'];
        }
    }
}
$m = $any['machine'];
$out = [];
$out[] = '# Benchmark results';
$out[] = '';
$out[] = 'Written by `benchmark/report.php` from the files in `benchmark/results/`. Do not edit; run `benchmark/run.sh` again.';
$out[] = '';
$out[] = sprintf(
    '- Machine: %s, %d cores, %s GB of memory visible to the containers, Linux %s (%s).',
    $m['cpu'] ?? 'unknown CPU',
    $m['cores'],
    $m['memoryGb'] ?? '?',
    $m['kernel'],
    $m['arch']
);
$out[] = '- PHP: ' . $any['php'] . '. Client and server each run in a Docker container on the same host, connected over a Docker bridge network (TCP).';
$out[] = '- Measured on ' . implode(' and ', array_unique($dates)) . ' (UTC).';
if ($loads) {
    $out[] = sprintf(
        '- The machine was not idle: its 1-minute load average when the runs started was between %.1f and %.1f (%d cores), from other work on the same host. Expect the ranges to be wider than on a quiet machine.',
        min($loads),
        max($loads),
        $m['cores']
    );
}
$out[] = '- Every test runs once as a warm-up and then 5 times (3 times if the warm-up took more than 5 seconds). The tables show the median, and the fastest and slowest run in brackets.';
$out[] = '- Wall time is what a program waits. Client CPU time is user + system time of the PHP process only; the rest of the wall time is the server and the network.';
$out[] = '';

foreach ($byServer as $server => $drivers) {
    $cols = array_values(array_filter($order, static fn ($d) => isset($drivers[$d])));
    $out[] = '## ' . $server;
    $out[] = '';
    $out[] = '| Driver | Version | Protocol | Wire encryption | Wire compression | Authentication |';
    $out[] = '|---|---|---|---|---|---|';
    foreach ($cols as $d) {
        $r = $drivers[$d];
        $c = $r['connection'];
        $version = $r['driverVersion'] . ($r['bigint'] ? ', ext-' . $r['bigint'] : '') . ($r['jit'] ? ', opcache JIT (tracing)' : '');
        $out[] = sprintf('| %s | %s | %s | %s | %s | %s |', $names[$d], $version, $c['protocol'] ?? '?', $c['crypt'] ?? 'not reported by this server',
            isset($c['compressed']) ? ($c['compressed'] ? 'zlib' : 'no') : 'not reported by this server', $c['auth'] ?? '?');
    }
    $out[] = '';
    $keys = [];
    foreach ($cols as $d) {
        foreach ($drivers[$d]['tests'] as $k => $t) {
            $keys[$k] = $t['title'];
        }
    }
    foreach (['wall' => 'Wall time, milliseconds', 'cpu' => 'Client CPU time, milliseconds'] as $what => $heading) {
        $out[] = '### ' . $heading;
        $out[] = '';
        $out[] = '| Test | ' . implode(' | ', array_map(static fn ($d) => $names[$d], $cols)) . ' |';
        $out[] = '|---|' . str_repeat('---:|', count($cols));
        foreach ($keys as $k => $title) {
            $cells = [];
            foreach ($cols as $d) {
                $t = $drivers[$d]['tests'][$k] ?? null;
                if ($t === null) {
                    $cells[] = 'not run';
                } elseif (isset($t['error'])) {
                    $cells[] = 'failed: ' . str_replace('|', '\\|', $t['error']);
                } else {
                    $v = $t[$what];
                    $cells[] = sprintf('**%s** (%s – %s)', $ms($median($v)), $ms(min($v)), $ms(max($v)));
                }
            }
            $out[] = '| ' . str_replace('$', '\\$', $title) . ' | ' . implode(' | ', $cells) . ' |';
        }
        $out[] = '';
    }
}
file_put_contents($outFile, implode("\n", $out));
fwrite(STDERR, "wrote $outFile\n");
