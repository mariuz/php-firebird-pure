# Benchmark

The same operations through three drivers, against the same Firebird server:

| Driver | What it is |
|---|---|
| `pdo_firebird` | The PDO driver that comes with PHP (C, uses `fbclient`) |
| `php-firebird` | The `interbase` extension, [FirebirdSQL/php-firebird](https://github.com/FirebirdSQL/php-firebird) (C, uses `fbclient`) |
| `pure-pdo`, `pure-ibase`, `pure-core` | This library through its PDO-style API, its `ibase_*` functions, and with no wrapper |

`pure-pdo+jit` is `pure-pdo` again with the opcache JIT switched on, to show what the JIT is worth for a driver written in PHP.
`pure-pdo+zlib` is `pure-pdo` with wire compression. `pure-pdo+noinline` (not in the default list) is `pure-pdo` with BLOBs never sent along with the rows.

The results are in [RESULTS.md](RESULTS.md); the raw numbers of every run are in [results/](results/).

## Tests

| Key | Test |
|---|---|
| `connect` | Connect, attach to the database, detach |
| `select1` | `SELECT 1 FROM RDB$DATABASE` 1,000 times, a new statement each time (prepare, execute, fetch, free) |
| `prepared` | One prepared `SELECT` with a parameter, executed and fetched 1,000 times |
| `insert` | 5,000 rows with 9 parameters through one prepared statement, then commit |
| `fetch10k`, `fetch100k` | Fetch 10,000 and 100,000 rows of `INTEGER`, `BIGINT`, `VARCHAR(50)` (UTF8, not only ASCII), `NUMERIC(18,4)`, `DOUBLE PRECISION`, `TIMESTAMP`, `DATE`, `BOOLEAN`, row by row |
| `smallblobs` | Fetch 2,000 rows, each with a text BLOB of 500 characters, and read every BLOB |
| `blobw1`, `blobw10` | Insert a row with a 1 MB or 10 MB binary BLOB, then commit |
| `blobr1`, `blobr10` | Select a 1 MB or 10 MB BLOB and read all of it |
| `fetchfb4` | Firebird 4 and later: fetch 10,000 rows of `INT128`, `DECFLOAT(34)`, `TIMESTAMP WITH TIME ZONE` |

Each adapter in [adapters.php](adapters.php) uses the calls a program written for that API would use. Every operation
returns something that is checked (row counts, sums, the MD5 of the BLOB), so all drivers are known to have done the same work.

## Method

- One process per driver and server. It creates its own database, fills it, runs the tests and drops it.
  Creating and filling are not measured.
- Every test runs once as a warm-up and then 5 times, or 3 times if the warm-up took more than 5 seconds.
  The report shows the median, the fastest and the slowest run.
- Wall time is measured with `hrtime()`. Client CPU time is user + system time of the PHP process from `getrusage()`.
- All tests except `connect` run inside one transaction that is committed at the end; the commit is part of the time.
- The server reports the protocol version, wire encryption and authentication plugin of each driver's
  connection (`MON$ATTACHMENTS`); they are printed in the report. Wire compression is off for all drivers except `pure-pdo+zlib`.

What the numbers do not say: the drivers return different PHP types for some columns (`pdo_firebird` gives
`DOUBLE PRECISION` as a string, php-firebird as a float), which is part of each API. A test that fails with a
driver is reported as failed with the error; it is not left out.

## Run it

With the servers of [docker/up.sh](../docker/up.sh) and the PHP image of [docker/Dockerfile](../docker/Dockerfile):

```sh
benchmark/run.sh             # Firebird 3, 4, 5 and 6, all drivers, then RESULTS.md
benchmark/run.sh 5           # one server
DRIVERS="pure-pdo pdo_firebird" benchmark/run.sh 5
```

Against any server, one driver at a time:

```sh
php benchmark/bench.php --driver=pure-pdo --host=dbhost --dir=/var/lib/firebird/data --out=benchmark/results/x.json
php -n -d extension=gmp benchmark/bench.php --driver=pure-ibase --host=dbhost    # without the interbase extension
php benchmark/report.php
```

## Results page for each release

[.github/workflows/benchmark.yml](../.github/workflows/benchmark.yml) runs when a tag `v*` is pushed (for example
`v0.2.0`), or by hand for an existing tag. It builds the PHP image, starts Firebird 3, 4, 5 and a 6 snapshot, runs
`run.sh`, and commits the results to the `gh-pages` branch:

```
data/<version>/fb5-pure-pdo.json ...   what bench.php wrote, one file per server and driver
data/<version>/features.json           php benchmark/features.php at that release
data/<version>/meta.json               tag, commit, date, runner
index.html                             php benchmark/site.php data index.html
.nojekyll
```

`site.php` builds one static page from all releases. It shows, for the latest release, a small bar chart per test
(median, fastest and slowest run of each driver, one tab per Firebird version, a table under the charts). Across releases
it shows each pure driver's time divided by the time of `pdo_firebird` in the same run, which keeps releases measured on
different runners comparable. It also shows the features table, one column per release, from
[features.php](features.php); keep that list in step with the README.

GitHub Pages has to serve the `gh-pages` branch (Settings > Pages > Deploy from a branch > `gh-pages`, `/ (root)`).
To try the page locally, put result files in `somewhere/data/0.1.0/` and run
`php benchmark/site.php somewhere/data somewhere/index.html`.

