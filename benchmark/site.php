<?php

/**
 * Build the benchmark web page (one static HTML file) from the results of every release.
 *
 *   php benchmark/site.php <data directory> <output file>
 *
 * The data directory holds one directory per release (named by its version, for example 0.2.0) with the
 * files that benchmark/run.sh wrote (fb5-pure-pdo.json, ...), plus features.json (benchmark/features.php)
 * and meta.json ({"version", "tag", "commit", "date", "runner"}). The GitHub workflow
 * .github/workflows/benchmark.yml fills it on the gh-pages branch when a release is tagged.
 */

declare(strict_types=1);

if ($argc < 3) {
    fwrite(STDERR, "Usage: php benchmark/site.php <data directory> <output file>\n");
    exit(2);
}
[, $dataDir, $outFile] = $argv;

const DRIVERS = [
    // key => [label, colour slot]; the slot is fixed per driver so a colour always means the same driver
    'pdo_firebird' => ['pdo_firebird (C)', 1],
    'php-firebird' => ['php-firebird (C)', 2],
    'pure-pdo' => ['pure, PDO API', 3],
    'pure-ibase' => ['pure, ibase API', 4],
    'pure-core' => ['pure, no wrapper', 5],
    'pure-pdo+jit' => ['pure, PDO API, JIT', 6],
    'pure-pdo+zlib' => ['pure, PDO API, compressed', 7],
    'pure-pdo+noinline' => ['pure, PDO API, no inline BLOBs', 8],
];
const REFERENCE = 'pdo_firebird';

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @param float[] $v */
function median(array $v): float
{
    sort($v);
    $n = count($v);
    return $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
}

function ms(float $v): string
{
    return $v >= 100 ? number_format($v, 0) : ($v >= 10 ? number_format($v, 1) : number_format($v, 2));
}

function ratio(float $r): string
{
    return number_format($r, $r >= 10 ? 0 : 2) . '×';
}

/** @param float[] $v */
function geomean(array $v): ?float
{
    $v = array_filter($v, static fn ($x) => $x > 0);
    return $v ? exp(array_sum(array_map('log', $v)) / count($v)) : null;
}

/** A round upper bound for an axis. */
function niceMax(float $v): float
{
    if ($v <= 0) {
        return 1;
    }
    $p = 10 ** floor(log10($v));
    foreach ([1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $m) {
        if ($m * $p >= $v) {
            return $m * $p;
        }
    }
    return 10 * $p;
}

// ---------------------------------------------------------------- read the data

/** @var array<string, array{meta: array<string,mixed>, features: list<array<string,string>>, runs: array<int, array<string, array<string,mixed>>>}> $releases */
$releases = [];
foreach (glob(rtrim($dataDir, '/') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
    $version = basename($dir);
    $meta = json_decode((string) @file_get_contents("$dir/meta.json"), true) ?: ['version' => $version];
    $features = [];
    foreach (json_decode((string) @file_get_contents("$dir/features.json"), true) ?: [] as $f) {
        // features renamed or split since that release, so that each has one row
        $names = [
            'Batch API of Firebird 4' => ['Batch API'],
            'Events' => ['Events (POST_EVENT)'],
            'Statement timeouts, cancelling a statement' => ['Statement timeouts', 'Cancelling a running statement'],
            'Legacy_Auth, Win_Sspi and other plugins' => ['Legacy_Auth authentication', 'Win_Sspi and other plugins'],
            'Firebird 2.5 and older (protocol below 13)' => ['Firebird 2.5 (protocol 12)', 'Firebird 2.1 and older'],
        ][$f['feature']] ?? [$f['feature']];
        foreach ($names as $name) {
            $features[] = ['feature' => $name] + $f;
        }
    }
    $runs = [];
    foreach (glob("$dir/fb*.json") ?: [] as $file) {
        $r = json_decode((string) file_get_contents($file), true);
        if (is_array($r) && isset($r['driver'], $r['tests'], $r['serverMajor'])) {
            $runs[(int) $r['serverMajor']][$r['driver']] = $r;
        }
    }
    ksort($runs);
    $releases[$version] = ['meta' => $meta, 'features' => $features, 'runs' => $runs];
}
if (!$releases) {
    fwrite(STDERR, "No releases in $dataDir\n");
    exit(1);
}
uksort($releases, 'version_compare');
$versions = array_keys($releases);
$latest = end($versions);
$current = $releases[$latest];

/** Median wall time of a test, or null when it did not run or failed. */
function wall(?array $run, string $test): ?float
{
    $t = $run['tests'][$test] ?? null;
    return isset($t['wall']) && $t['wall'] ? median($t['wall']) : null;
}

/** Geometric mean over the tests both runs have of driver time / reference time. */
function relative(array $runs, string $driver): ?float
{
    if (!isset($runs[$driver], $runs[REFERENCE])) {
        return null;
    }
    $r = [];
    foreach ($runs[$driver]['tests'] as $test => $_) {
        $a = wall($runs[$driver], $test);
        $b = wall($runs[REFERENCE], $test);
        if ($a !== null && $b !== null && $b > 0) {
            $r[] = $a / $b;
        }
    }
    return geomean($r);
}

// ---------------------------------------------------------------- charts

/** Small horizontal bar chart for one test: median per driver, a whisker from the fastest to the slowest run. */
function barChart(array $runs, string $test, string $title): string
{
    $rows = [];
    foreach (DRIVERS as $d => [$label, $slot]) {
        if (!isset($runs[$d])) {
            continue;
        }
        $t = $runs[$d]['tests'][$test] ?? null;
        $rows[] = [$d, $label, $slot, $t];
    }
    $max = 0.0;
    foreach ($rows as [, , , $t]) {
        if (isset($t['wall']) && $t['wall']) {
            $max = max($max, max($t['wall']));
        }
    }
    $max = niceMax($max);
    $labelW = 170;
    $plotW = 250;
    $valueW = 56;
    $rowH = 20;
    $top = 6;
    $w = $labelW + $plotW + $valueW;
    $hgt = $top + count($rows) * $rowH + 22;
    $x = static fn (float $v): float => $labelW + $v / $max * $plotW;
    $ref = wall($runs[REFERENCE] ?? null, $test);

    $svg = "<svg class=\"bars\" viewBox=\"0 0 $w $hgt\" role=\"img\" aria-label=\"" . h($title) . "\">";
    foreach ([0, 0.5, 1] as $f) {
        $gx = $labelW + $f * $plotW;
        $svg .= "<line class=\"grid\" x1=\"$gx\" x2=\"$gx\" y1=\"$top\" y2=\"" . ($hgt - 18) . '"/>';
        $svg .= "<text class=\"tick\" x=\"$gx\" y=\"" . ($hgt - 5) . '" text-anchor="' . ($f === 0 ? 'start' : ($f === 1 ? 'end' : 'middle')) . '">' . ms($f * $max) . ($f === 1 ? ' ms' : '') . '</text>';
    }
    foreach ($rows as $i => [$d, $label, $slot, $t]) {
        $y = $top + $i * $rowH;
        $cy = $y + $rowH / 2;
        $svg .= "<text class=\"lab\" x=\"" . ($labelW - 8) . "\" y=\"" . ($cy + 4) . "\" text-anchor=\"end\">" . h($label) . '</text>';
        if (!isset($t['wall']) || !$t['wall']) {
            $why = isset($t['error']) ? 'failed' : 'not run';
            $svg .= "<text class=\"val\" x=\"" . ($labelW + 4) . "\" y=\"" . ($cy + 4) . "\">$why</text>";
            continue;
        }
        $med = median($t['wall']);
        $lo = min($t['wall']);
        $hi = max($t['wall']);
        $cpu = isset($t['cpu']) ? median($t['cpu']) : null;
        $x1 = $x($med);
        $bw = max(1.5, $x1 - $labelW);
        $r = min(4, $bw / 2);
        $by = $cy - 5;
        // square at the baseline, rounded at the data end
        $path = sprintf('M%.1f %.1fh%.1fa%.1f %.1f 0 0 1 %.1f %.1fv%.1fa%.1f %.1f 0 0 1 %.1f %.1fh%.1fz',
            $labelW, $by, $bw - $r, $r, $r, $r, $r, 10 - 2 * $r, $r, $r, -$r, $r, -($bw - $r));
        $tip = sprintf('%s — %s: median %s ms (fastest %s, slowest %s, %d runs)%s%s',
            $label, $title, ms($med), ms($lo), ms($hi), count($t['wall']),
            $cpu !== null ? '; PHP CPU ' . ms($cpu) . ' ms' : '',
            $ref && $d !== REFERENCE ? '; ' . ratio($med / $ref) . ' the time of pdo_firebird' : '');
        $svg .= '<g class="mark" data-tip="' . h($tip) . '">'
            . "<rect class=\"hit\" x=\"0\" y=\"$y\" width=\"$w\" height=\"$rowH\"/>"
            . "<path class=\"s$slot\" d=\"$path\"/>"
            . sprintf('<line class="whisker" x1="%.1f" x2="%.1f" y1="%.1f" y2="%.1f"/>', $x($lo), $x($hi), $cy, $cy)
            . "<text class=\"val\" x=\"" . ($labelW + $plotW + $valueW) . "\" y=\"" . ($cy + 4) . "\" text-anchor=\"end\">" . ms($med) . '</text>'
            . '</g>';
    }
    return $svg . '</svg>';
}

/** Line chart across releases: each pure driver's time relative to pdo_firebird (geometric mean over the tests). */
function trendChart(array $releases, int $server): string
{
    $versions = array_keys($releases);
    $series = [];
    $max = 1.0;
    foreach (DRIVERS as $d => [$label, $slot]) {
        if ($d === REFERENCE || $d === 'php-firebird') {
            continue;
        }
        $pts = [];
        foreach ($versions as $i => $v) {
            $r = relative($releases[$v]['runs'][$server] ?? [], $d);
            if ($r !== null) {
                $pts[$i] = $r;
                $max = max($max, $r);
            }
        }
        if ($pts) {
            $series[$d] = [$label, $slot, $pts];
        }
    }
    if (!$series) {
        return '<p class="note">No release has results against this server yet.</p>';
    }
    // ticks at round steps: 0.25×, 0.5×, 1× ...
    $step = 0.1;
    foreach ([0.1, 0.2, 0.25, 0.5, 1, 2, 2.5, 5, 10, 20, 50] as $st) {
        $step = $st;
        if ($max * 1.05 / $st <= 5) {
            break;
        }
    }
    $max = ceil($max * 1.05 / $step) * $step;
    $left = 44;
    $right = 16;
    $top = 12;
    $plotW = 640;
    $plotH = 220;
    $w = $left + $plotW + $right;
    $hgt = $top + $plotH + 40;
    $n = count($versions);
    $x = static fn (int $i): float => $left + ($n === 1 ? $plotW / 2 : $i / ($n - 1) * $plotW);
    $y = static fn (float $v): float => $top + $plotH - $v / $max * $plotH;
    $svg = "<svg class=\"trend\" viewBox=\"0 0 $w $hgt\" role=\"img\" aria-label=\"Time relative to pdo_firebird, by release, Firebird $server\">";
    for ($v = 0.0; $v <= $max + 1e-9; $v += $step) {
        $gy = $y($v);
        $svg .= sprintf('<line class="grid" x1="%d" x2="%d" y1="%.1f" y2="%.1f"/>', $left, $left + $plotW, $gy, $gy);
        $svg .= sprintf('<text class="tick" x="%d" y="%.1f" text-anchor="end">%s</text>', $left - 6, $gy + 4, ratio($v));
    }
    $gy = $y(1);
    $svg .= sprintf('<line class="refline" x1="%d" x2="%d" y1="%.1f" y2="%.1f"/>', $left, $left + $plotW, $gy, $gy);
    foreach ($versions as $i => $v) {
        $svg .= sprintf('<text class="tick" x="%.1f" y="%d" text-anchor="middle">%s</text>', $x($i), $top + $plotH + 18, h($v));
    }
    foreach ($series as $d => [$label, $slot, $pts]) {
        $coords = [];
        foreach ($pts as $i => $r) {
            $coords[] = sprintf('%.1f,%.1f', $x($i), $y($r));
        }
        if (count($coords) > 1) {
            $svg .= "<polyline class=\"line s$slot\" points=\"" . implode(' ', $coords) . '"/>';
        }
        foreach ($pts as $i => $r) {
            $tip = sprintf('%s, release %s, Firebird %d: %s the time of pdo_firebird (geometric mean over the tests)', $label, $versions[$i], $server, ratio($r));
            $svg .= sprintf('<g class="mark" data-tip="%s"><circle class="hit" cx="%.1f" cy="%.1f" r="12"/><circle class="dot s%d" cx="%.1f" cy="%.1f" r="4.5"/></g>',
                h($tip), $x($i), $y($r), $slot, $x($i), $y($r));
        }
    }
    return $svg . '</svg>';
}

function legend(array $drivers): string
{
    $out = '<ul class="legend">';
    foreach ($drivers as $d) {
        [$label, $slot] = DRIVERS[$d];
        $out .= "<li><span class=\"key s$slot\"></span>" . h($label) . '</li>';
    }
    return $out . '</ul>';
}

// ---------------------------------------------------------------- page

$servers = array_keys($current['runs']);
$defaultServer = in_array(5, $servers, true) ? 5 : (end($servers) ?: 5);
$meta = $current['meta'];
$anyRun = null;
foreach ($current['runs'] as $byDriver) {
    $anyRun = reset($byDriver);
    break;
}

ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>firebird-pure benchmark</title>
<style>
:root {
  color-scheme: light;
  --page: #f9f9f9; --surface: #ffffff; --ink: #191919; --ink2: #666666; --grid: #e7e7e7; --axis: #c2c2c2;
  --border: rgba(11,11,11,0.10);
  --s1: #257de0; --s2: #f47230; --s3: #00b894; --s4: #f2a600; --s5: #ee7fac; --s6: #008a17; --s7: #6a4ce2; --s8: #ec4647;
  --good: #006c10; --bad: #dc3c3d;
}
@media (prefers-color-scheme: dark) {
  :root {
    color-scheme: dark;
    --page: #0b0b0b; --surface: #191919; --ink: #efefef; --ink2: #9c9c9c; --grid: #303030; --axis: #474747;
    --border: rgba(255,255,255,0.10);
    --s1: #338ced; --s2: #e76624; --s3: #00a888; --s4: #d28e05; --s5: #e24d8b; --s6: #0aac23; --s7: #9887ef; --s8: #eb6263;
    --good: #53c556; --bad: #eb6263;
  }
}
* { box-sizing: border-box; }
body { margin: 0; background: var(--page); color: var(--ink); font: 15px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
main { max-width: 1120px; margin: 0 auto; padding: 24px 20px 64px; }
h1 { font-size: 28px; margin: 8px 0 4px; }
h2 { font-size: 20px; margin: 40px 0 8px; }
h3 { font-size: 14px; font-weight: 600; margin: 0 0 6px; }
a { color: var(--s1); }
.sub, .note { color: var(--ink2); }
.note { font-size: 13px; }
.card { background: var(--surface); border: 1px solid var(--border); border-radius: 10px; padding: 16px; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin: 20px 0; }
.tile .n { font-size: 30px; font-weight: 600; }
.tile .l { color: var(--ink2); font-size: 13px; }
.tabs { display: flex; gap: 6px; flex-wrap: wrap; margin: 12px 0; }
.tabs button { font: inherit; padding: 6px 14px; border-radius: 999px; border: 1px solid var(--border); background: var(--surface); color: var(--ink); cursor: pointer; }
.tabs button[aria-selected="true"] { background: var(--ink); color: var(--surface); }
.server[hidden] { display: none; }
.grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(460px, 1fr)); gap: 12px; }
svg { width: 100%; height: auto; display: block; font: 12px system-ui, -apple-system, "Segoe UI", sans-serif; }
svg .grid { stroke: var(--grid); stroke-width: 1; }
svg .refline { stroke: var(--axis); stroke-width: 1.5; stroke-dasharray: 4 3; }
svg .tick { fill: var(--ink2); font-size: 11px; font-variant-numeric: tabular-nums; }
svg .lab { fill: var(--ink); }
svg .val { fill: var(--ink); font-variant-numeric: tabular-nums; }
svg .whisker { stroke: var(--ink2); stroke-width: 1.5; }
svg .hit { fill: transparent; }
svg .mark:hover .hit { fill: var(--grid); fill-opacity: .5; }
svg .line { fill: none; stroke-width: 2; }
svg .dot { stroke: var(--surface); stroke-width: 2; }
<?php foreach (range(1, 8) as $s): ?>
svg .s<?= $s ?>:not(.line) { fill: var(--s<?= $s ?>); } svg .line.s<?= $s ?> { stroke: var(--s<?= $s ?>); } .key.s<?= $s ?> { background: var(--s<?= $s ?>); }
<?php endforeach; ?>
.legend { list-style: none; padding: 0; margin: 8px 0 12px; display: flex; flex-wrap: wrap; gap: 6px 18px; font-size: 13px; color: var(--ink2); }
.legend .key { display: inline-block; width: 12px; height: 12px; border-radius: 3px; margin-right: 6px; vertical-align: -1px; }
.legend .key.ref { height: 0; border-radius: 0; border-top: 2px dashed var(--axis); width: 18px; vertical-align: 3px; }
details { margin: 10px 0; }
summary { cursor: pointer; color: var(--ink2); font-size: 13px; }
.tablewrap { overflow-x: auto; }
table { border-collapse: collapse; font-size: 13px; margin-top: 8px; }
th, td { padding: 5px 10px; border-bottom: 1px solid var(--grid); text-align: left; vertical-align: top; }
td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
th { color: var(--ink2); font-weight: 600; }
.st { white-space: nowrap; }
.st.yes { color: var(--good); } .st.no { color: var(--ink2); } .st.partial { color: var(--ink); }
.area td { font-weight: 600; padding-top: 14px; }
#tip { position: fixed; pointer-events: none; background: var(--ink); color: var(--surface); font-size: 12px; padding: 6px 9px; border-radius: 6px; max-width: 320px; display: none; z-index: 10; }
</style>
</head>
<body>
<main>
<p class="sub"><a href="https://github.com/mariuz/php-firebird-pure">mariuz/php-firebird-pure</a></p>
<h1>firebird-pure benchmark</h1>
<p class="sub">Release <strong><?= h($latest) ?></strong><?php if (!empty($meta['date'])): ?>, measured <?= h(substr((string) $meta['date'], 0, 10)) ?><?php endif; ?><?php if (!empty($meta['commit'])): ?>, commit <a href="https://github.com/mariuz/php-firebird-pure/commit/<?= h((string) $meta['commit']) ?>"><code><?= h(substr((string) $meta['commit'], 0, 7)) ?></code></a><?php endif; ?>.
<?php if ($anyRun): ?>PHP <?= h((string) $anyRun['php']) ?>, <?= h((string) ($anyRun['machine']['cpu'] ?? '')) ?>, <?= (int) ($anyRun['machine']['cores'] ?? 0) ?> cores<?= !empty($meta['runner']) ? ', ' . h((string) $meta['runner']) : '' ?>.<?php endif; ?>

<?= count($versions) ?> release<?= count($versions) === 1 ? '' : 's' ?> measured.</p>

<div class="tiles">
<?php
$tiles = [];
foreach (['pure-pdo', 'pure-core'] as $d) {
    $r = relative($current['runs'][$defaultServer] ?? [], $d);
    if ($r !== null) {
        $tiles[] = [ratio($r), DRIVERS[$d][0] . ' against pdo_firebird, Firebird ' . $defaultServer . ' (geometric mean over the tests; 1× is equal)'];
    }
}
$tests = [];
foreach ($current['runs'] as $byDriver) {
    foreach ($byDriver as $run) {
        $tests += array_map(static fn ($t) => $t['title'], $run['tests']);
    }
}
$tiles[] = [(string) count($tests), 'tests, each run 5 times after a warm-up; the median is shown'];
$tiles[] = [(string) count($servers), 'Firebird server versions: ' . implode(', ', $servers)];
foreach ($tiles as [$n, $l]): ?>
<div class="card tile"><div class="n"><?= h($n) ?></div><div class="l"><?= h($l) ?></div></div>
<?php endforeach; ?>
</div>

<h2>Release <?= h($latest) ?>, by test</h2>
<p class="note">Median wall time in milliseconds for each driver, from the client's start of the work to its end; the whisker spans the
fastest and the slowest of the five runs. Shorter is better. Each chart has its own scale. "(C)" marks the C extensions, which use the
Firebird 5 client library.</p>
<div class="tabs" role="tablist">
<?php foreach ($servers as $s): ?>
<button role="tab" data-server="<?= $s ?>" aria-selected="<?= $s === $defaultServer ? 'true' : 'false' ?>">Firebird <?= $s ?></button>
<?php endforeach; ?>
</div>
<?php foreach ($current['runs'] as $s => $runs):
    $present = array_values(array_filter(array_keys(DRIVERS), static fn ($d) => isset($runs[$d])));
    $first = reset($runs);
    $testTitles = [];
    foreach ($runs as $run) {
        $testTitles += array_map(static fn ($t) => $t['title'], $run['tests']);
    }
?>
<section class="server" data-server="<?= $s ?>"<?= $s === $defaultServer ? '' : ' hidden' ?>>
<p class="note">Server <?= h((string) $first['server']) ?>. Connection of each driver:
<?php $parts = [];
foreach ($present as $d) {
    $c = $runs[$d]['connection'] ?? [];
    $parts[] = h(DRIVERS[$d][0]) . ': ' . h(implode(', ', array_filter([(string) ($c['protocol'] ?? ''), (string) ($c['crypt'] ?? ''), !empty($c['compressed']) ? 'compressed' : ''])));
}
echo implode('; ', $parts); ?>.</p>
<?= legend($present) ?>
<div class="grid2">
<?php foreach ($testTitles as $test => $title): ?>
<div class="card"><h3><?= h($title) ?></h3><?= barChart($runs, $test, $title) ?></div>
<?php endforeach; ?>
</div>
<details><summary>Table: median, fastest and slowest run, and time relative to pdo_firebird</summary>
<div class="tablewrap"><table>
<tr><th>Test</th><?php foreach ($present as $d): ?><th class="num"><?= h(DRIVERS[$d][0]) ?></th><?php endforeach; ?></tr>
<?php foreach ($testTitles as $test => $title):
    $ref = wall($runs[REFERENCE] ?? null, $test); ?>
<tr><td><?= h($title) ?></td>
<?php foreach ($present as $d):
    $t = $runs[$d]['tests'][$test] ?? null;
    if (!isset($t['wall']) || !$t['wall']) { echo '<td class="num">', isset($t['error']) ? 'failed' : '—', '</td>'; continue; }
    $m = median($t['wall']); ?>
<td class="num"><?= ms($m) ?> ms<br><span class="note"><?= ms(min($t['wall'])) ?>–<?= ms(max($t['wall'])) ?><?= $ref && $d !== REFERENCE ? ' · ' . ratio($m / $ref) : '' ?></span></td>
<?php endforeach; ?>
</tr>
<?php endforeach; ?>
</table></div></details>
</section>
<?php endforeach; ?>

<h2>Across releases</h2>
<p class="note">Each pure-PHP driver's time divided by the time of pdo_firebird in the same run, as the geometric mean over the tests
(1× is equal, 2× takes twice as long). Dividing by a driver measured on the same machine at the same time makes releases measured on
different GitHub runners comparable; the absolute times are not.</p>
<?php foreach ($servers as $s): ?>
<section class="server" data-server="<?= $s ?>"<?= $s === $defaultServer ? '' : ' hidden' ?>>
<div class="card">
<h3>Firebird <?= $s ?></h3>
<?= str_replace('</ul>', '<li><span class="key ref"></span>pdo_firebird = 1×</li></ul>', legend(array_values(array_filter(array_keys(DRIVERS), static fn ($d) => $d !== REFERENCE && $d !== 'php-firebird' && isset($current['runs'][$s][$d]))))) ?>
<?= trendChart($releases, $s) ?>
</div>
<details><summary>Table: time relative to pdo_firebird by release</summary>
<div class="tablewrap"><table>
<tr><th>Driver</th><?php foreach ($versions as $v): ?><th class="num"><?= h($v) ?></th><?php endforeach; ?></tr>
<?php foreach (DRIVERS as $d => [$label]):
    if ($d === REFERENCE) { continue; } ?>
<tr><td><?= h($label) ?></td><?php foreach ($versions as $v):
    $r = relative($releases[$v]['runs'][$s] ?? [], $d); ?><td class="num"><?= $r === null ? '—' : ratio($r) ?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
</table></div></details>
</section>
<?php endforeach; ?>

<h2>Features</h2>
<p class="note">What each release implements, from <code>benchmark/features.php</code> as it was at that release. The notes are those of
release <?= h($latest) ?>.</p>
<?php
$shown = array_reverse(array_slice($versions, -8));
$rows = [];
foreach (array_reverse($versions) as $v) {
    foreach ($releases[$v]['features'] as $f) {
        $rows[$f['area']][$f['feature']] ??= $f;
    }
}
$status = [];
foreach ($versions as $v) {
    foreach ($releases[$v]['features'] as $f) {
        $status[$f['feature']][$v] = $f;
    }
}
$mark = ['yes' => '✓ yes', 'partial' => '◐ partly', 'no' => '✗ no'];
?>
<div class="card tablewrap"><table>
<tr><th>Feature</th><?php foreach ($shown as $v): ?><th><?= h($v) ?></th><?php endforeach; ?><th>Note</th></tr>
<?php foreach ($rows as $area => $features): ?>
<tr class="area"><td colspan="<?= count($shown) + 2 ?>"><?= h($area) ?></td></tr>
<?php foreach ($features as $name => $f): ?>
<tr><td><?= h($name) ?></td>
<?php foreach ($shown as $v):
    $st = $status[$name][$v]['status'] ?? null; ?>
<td class="st <?= h((string) $st) ?>"><?= $st === null ? '<span class="note">—</span>' : h($mark[$st] ?? $st) ?></td>
<?php endforeach; ?>
<td class="note"><?= h((string) ($status[$name][$latest]['note'] ?? '')) ?></td></tr>
<?php endforeach; endforeach; ?>
</table></div>

<h2>How this is measured</h2>
<p class="note">A GitHub Actions workflow runs <code>benchmark/run.sh</code> when a release is tagged: Firebird 3, 4, 5 and a 6
snapshot in Docker containers, PHP <?= $anyRun ? h(strtok((string) $anyRun['php'], ' ')) : '' ?> in another container on the same
Docker network, every driver one after the other. The runners are shared machines, so single numbers can be off by a fair margin; look
at the whiskers and at the ratios rather than at small differences. The code is in
<a href="https://github.com/mariuz/php-firebird-pure/tree/main/benchmark">benchmark/</a>, the raw results of each release in
<a href="https://github.com/mariuz/php-firebird-pure/tree/gh-pages/data">data/ on the gh-pages branch</a>.</p>
</main>
<div id="tip" role="tooltip"></div>
<script>
document.querySelectorAll('.tabs button').forEach(b => b.addEventListener('click', () => {
  const s = b.dataset.server;
  document.querySelectorAll('.tabs button').forEach(x => x.setAttribute('aria-selected', x.dataset.server === s ? 'true' : 'false'));
  document.querySelectorAll('section.server').forEach(x => { x.hidden = x.dataset.server !== s; });
}));
const tip = document.getElementById('tip');
document.querySelectorAll('[data-tip]').forEach(el => {
  el.addEventListener('mousemove', e => {
    tip.textContent = el.dataset.tip; tip.style.display = 'block';
    const x = Math.min(e.clientX + 14, innerWidth - tip.offsetWidth - 8);
    tip.style.left = x + 'px'; tip.style.top = (e.clientY + 14) + 'px';
  });
  el.addEventListener('mouseleave', () => { tip.style.display = 'none'; });
});
</script>
</body>
</html>
<?php
file_put_contents($outFile, ob_get_clean());
fwrite(STDERR, "Wrote $outFile: " . count($versions) . " release(s), latest $latest\n");
