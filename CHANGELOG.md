# Changelog

## 0.9.0 (28 December 2026)

- **Fixed: `rowCount()` of `EXECUTE BLOCK` and of DML with `RETURNING`.** `FirebirdPure\PDO` gave 0; like `pdo_firebird` it
  now gives the rows the statement changed, from `exec()` too. For a cursor (`SELECT`, and on Firebird 5 and later DML with
  `RETURNING` that can give several rows) `rowCount()` is, as in `pdo_firebird`, the number of rows fetched so far; it was 0.
  The low-level `Statement::execute(..., wantCount: true)` now counts for these statements as well.
- **Fixed: a lost connection on an `EXECUTE BLOCK` without output** that runs DDL through `EXECUTE STATEMENT`, on a
  statement handle that had an output format before ("Protocol error: expected a response, got operation 0"). Such a
  statement now sends an empty output message, not an empty one of no format, which made the server reuse the old format.
- **Doctrine ORM and Yii 2 scenarios** in `tests/frameworks`, beside Laravel and DBAL: Doctrine ORM 3.8 on both DBAL
  drivers, and Yii 2.0.56 with `edgardmessias/yii2-firebird` 0.10.0 through `yii\db\Connection::$pdoClass`. Each gives the
  same results as on `pdo_firebird`; the README says how to set them up and what fails on both. `run.sh` now reports a
  scenario that did not run to the end instead of comparing two crashes.

- **A Doctrine DBAL 4 driver**, `FirebirdPure\Dbal\Driver`, on the low-level API, with the SQL platforms of
  `satag/doctrine-firebird-driver`. Errors become DBAL's exceptions by their ISC status codes. `tests/dbal/run.sh` runs
  DBAL's functional tests against it: against Firebird 5.0.4 the 67 that fail fail over `pdo_firebird` too, with the same
  platform, which fails 5 more.
- **More services** in `FirebirdPure\Service`: `nbackup()` takes `keepDays:` or `keepRows:` (Firebird 4 and later), so the
  backup then deletes the older rows of `RDB$BACKUP_HISTORY`. `setMapping()` and `dropMapping()` set and drop the auto admin
  mapping, in the security database or in one database. `nfix()` is now also tested on a file copy of a locked database
  (Firebird 4, 5 and the 6 snapshot).
- **Firebird 6 schemas**: the `searchPath` connection option (`isc_dpb_search_path`), in the low-level, PDO and ibase
  styles; older servers ignore it. Against Firebird 6, `getColumnMeta()` gives the `schema` of a table column, which
  `pdo_firebird` does not report; `ibase_field_info()` leaves it out, as php-firebird has no such key. Tested against the 6.0 snapshot.

## 0.8.0 (27 December 2026)

- **`LOCK_TIMEOUT`** in `FirebirdPure\PDO` (1008): `-1` waits on a lock conflict, `0` fails at once (NO WAIT), 1 to
  32767 waits that many seconds. It follows php/php-src#26359, which adds the attribute to `pdo_firebird` and is not
  merged yet: the same number, values and errors. Transactions of this class now say `WAIT` in their parameter block,
  which was the server's default already.
- **nbackup and trace** in `FirebirdPure\Service`: `nbackup()`, `nrestore()`, `nfix()`, and `traceStart()`,
  `traceStop()`, `traceSuspend()`, `traceResume()`, `traceList()`. `output()` hands out the trace log. Tested against
  Firebird 2.5, 3, 4 and 5 (the GUID backups, in-place restores and `nfix()` of Firebird 4 against 4 and 5).
- **PHP on Windows**: the suite passes with the windows.php.net builds of PHP 8.6.1 and 8.1.34 (x64) against Firebird
  5.0.4 in Docker; nothing in the library needed changing. The tests that started PHP with a POSIX shell command line
  (an environment variable before the command, `/dev/null`) now pass an argument list and an environment, and the test of a
  failed event connection no longer assumes that the server is not on `127.0.0.1`. The README says how to run them.
- The Firebird bugs with large arrays (FirebirdSQL/firebird#9490) and stale prepare flags (#9491) are fixed in the
  snapshots 6.0.0.2619 and 5.0.5.2079; the README says so. The `pdo_firebird` refusal of `PDO::PARAM_BOOL` for columns that
  are not `BOOLEAN` is fixed in PHP 8.4.30, 8.5.15 and 8.6.2 (php/php-src#26449), which `PdoTest` now expects.

## 0.7.0 (24 December 2026)

- **Laravel and Doctrine DBAL**: one scenario each (`tests/frameworks`), run on `pdo_firebird` and on
  `FirebirdPure\PDO`, gives the same results on both: Laravel 11 with `harrygulliford/laravel-firebird` 3.3.0, and
  DBAL 4.6 through its PDO layer with the platform of `satag/doctrine-firebird-driver` 4.8.0. The README shows how to
  plug the class in, and what those packages do not do with either driver.
- **Protocols 10 and 11** (Firebird 2.1, 2.0 and older): offered along with the newer ones; `maxProtocol` now goes down
  to 10. Over protocol 10, which has no lazy send, preparing and opening a BLOB take a round trip each. Tested only against
  Firebird 2.5, which still accepts both: the suite passes over each (`FB_MAX_PROTOCOL`).
- `FirebirdPure\PDO::connect()`: PHP 8.4's factory now returns this class; inherited from `\PDO` it returned
  `pdo_firebird`'s `Pdo\Firebird`.
- Found on the way: `pdo_firebird` refuses a `bool` bound with `PDO::PARAM_BOOL` to a column that is not `BOOLEAN`
  ("Binding arrays/objects is not supported"), which is how DBAL binds its boolean type there. This library stores 1 or 0.

## 0.6.0 (24 December 2026)

- **32-bit PHP**: the library runs there, and the whole suite passes with PHP 8.4 for i386 against Firebird 5.0.4, the
  comparisons with `pdo_firebird` and php-firebird included. As in those extensions, `BIGINT` values come back as
  decimal strings there, and `IBASE_UNIXTIME` gives `-1` for a moment outside the 32-bit range. Before, ChaCha wire
  encryption, the first packet of a connection and every `BIGINT` used 64-bit `pack()` codes, which 32-bit PHP
  refuses. A Dockerfile for the 32-bit test image is in `docker/Dockerfile.i386`.
- Found on the way: with `IBASE_REC_VERSION | IBASE_LOCK_TIMEOUT`, php-firebird 6.1.1 writes past its transaction
  parameter buffer; on 32-bit PHP a 2-second lock timeout then waited 43 minutes. The comparison scenario leaves out
  `IBASE_REC_VERSION` there.

## 0.5.0 (24 December 2026)

- **The persistent-link settings** of php-firebird: `ibase.allow_persistent`, `max_persistent` and `reuse_connections`
  are read, and `max_links` counts the kept connections, closed or not, as there. Past `max_persistent`,
  `ibase_pconnect()` opens a link that is not kept; with `reuse_connections=0` every call opens a new connection.
  Compared with php-firebird 6.1.1 under eight combinations: the same server connection at every step, and the same
  warnings. All `ibase.*` settings are now read.
- `FirebirdPure\Pool::count()` takes a kind, `'ibase'` or `'pdo'`.
- **Persistent connections**: PDO with `ATTR_PERSISTENT` and `ibase_pconnect()` keep their connection open in the new
  `FirebirdPure\Pool` for the rest of the PHP process, and hand it to the next caller with the same database, user,
  password and options if it still answers a ping. As in PDO, a transaction a persistent PDO left open is rolled back when
  the object is destroyed, and a string `ATTR_PERSISTENT` names a separate set; as in php-firebird, `ibase_close()` on a
  persistent link commits its default transaction, rolls back the others and keeps the connection, which a later
  `ibase_connect()` takes too. Compared with `pdo_firebird` and php-firebird in one process: the same results, except that
  two persistent PDO objects open at once share the connection but not the transaction. Under php-fpm and mod_php PHP
  clears static data after each request, so connections persist only in worker modes and long-running scripts.
- Fixed: requiring `src/autoload.php` at the top level of a script overwrote and then unset the script's `$name` and
  `$value` variables.
- Fixed: the `TypeError`s for a wrong or closed link, transaction, query or result handle now start with the function's
  name, as php-firebird's do (`ibase_query(): supplied resource is not a valid ...`).
- **The other `ibase.*` settings**: `default_trans_params`, `default_lock_timeout`, `timeformat_tz`,
  `timestampformat_tz`, `legacy_flags` and `warnings` are read, and give the same results as php-firebird in a comparison
  with four sets of settings. Only the persistent-link settings are not read.
- Fixed, found by that comparison: with `IBASE_UNIXTIME`, a zone-less value was read in PHP's time zone and a `TIME` on
  1970-01-01. php-firebird reads it in the system's time zone and a `TIME` on 1899-12-31 (`legacy_flags`, the default), or in
  UTC, with `TIME` left as a string. A `TIMESTAMP WITH TIME ZONE` was returned as text instead of a timestamp.
- Fixed: a `DateTime` bound to a `TIME WITH TIME ZONE` or `TIMESTAMP WITH TIME ZONE` parameter lost its zone, and the
  server took the session's. It now keeps it: a region by its name, an offset or an abbreviation as the offset. This
  holds for statements and batches; php-firebird does the same.
- **`firebird_*` functions**: the ibase functions under a third name, which php-firebird does not use, so they are
  defined even when the extension is loaded. A program can use php-firebird as `ibase_*` and this library as
  `firebird_*` at the same time. Warnings and errors name `firebird_*`. Tested: the ibase scenarios give the same results
  under both names, and a new scenario uses both drivers on one database in one process.
- **php.ini settings** of php-firebird: `ibase.default_db`, `default_user`, `default_password`, `default_charset`,
  `dateformat`, `timeformat`, `timestampformat` and `max_links` are read, and give the same results as php-firebird in a new
  comparison. The date formats now also parse string parameters, as in php-firebird: `'23/12/2026'` for a `DATE` with
  `ibase.dateformat=d/m/Y`. Before, the defaults were read with `ini_get()`, which returns nothing without the extension, so
  they never applied. An empty user, password, database or character set in `ibase_connect()` now means the default, as
  there; `ibase_service_attach()` and `IBASE_CREATE` don't take the php.ini defaults, also as there.
- **`PDO::FETCH_LAZY`**: `fetch()` returns a `FirebirdPure\PDORow`, which behaves as PDO's `PDORow` in the comparison with
  `pdo_firebird`: columns by name (`$row->NAME`, `$row['NAME']`) and by position (`$row[0]`), `queryString`, read-only, one
  object per statement that each fetch refills, refused by `fetchAll()`. It is not an instance of PDO's `PDORow`, which is
  final.
- **`ATTR_STATEMENT_CLASS`** is now tested against `pdo_firebird`, and fixed: a statement class could not declare a
  protected constructor, which PDO requires, because `FirebirdPure\PDOStatement` had a public one. Values are checked as PDO
  checks them, with its messages; the attribute is also taken as an option of `prepare()`.
- On PHP 8.5 and later, `fetch()` refuses `FETCH_PROPS_LATE`, `FETCH_CLASSTYPE` and `FETCH_SERIALIZE` with a mode other
  than `FETCH_CLASS`, as PDO does there.
- Tested: batches and `ARRAY` columns in 26 connection character sets (the multi-byte sets, `WIN1250` to `WIN1258`,
  `ISO8859_*`, `KOI8R`, `DOS850`, `DOS866`, `TIS620`, `NONE`), against Firebird 2.5 to 6. Text written through a batch or as
  array elements comes back through UTF8 as it was stored; `CHAR` elements are padded as `CHAR` columns are. No fix was
  needed.
- Tested over IPv6 (the loopback address `::1`) against Firebird 5.0.4: all tests pass, events included. The tests and the
  comparison scenarios now put an IPv6 host in brackets when they build a database name.
- The README says how to install with Composer (`composer require mariuz/firebird-pure`): the package is on Packagist.

## 0.4.1 (22 December 2026)

Fixed:

- **`CHAR` columns with a multi-byte connection character set other than UTF8** (`SJIS_0208`, `EUCJ_0208`, `CP943C`,
  `KSC_5601`, `BIG_5`, `GB_2312`, `GBK`, `GB18030`). With the double-byte sets a `CHAR(6)` holding 3 characters came back
  with 6 spaces after them instead of 3; with `GB18030` the spaces were missing. Values are now padded to the declared
  number of characters, as in `pdo_firebird` and php-firebird. The same applies to `CHAR` elements of arrays. `UTF8`,
  `UNICODE_FSS` and the single-byte sets were not affected.

Tested: the connection character sets above and 12 more single-byte ones, against Firebird 2.5 to 6, compared with
`pdo_firebird` (`tests/scenarios/charsets.php`).

## 0.4.0 (22 December 2026)

- **Transactions over several databases**, committed in two phases: `FirebirdPure\DistributedTransaction`, and
  `ibase_trans()` with several links. Transactions left in limbo: `Connection::limboTransactions()` and
  `reconnectTransaction()`, and `Service::commitLimbo()`, `rollbackLimbo()`, `recoverLimbo()`. Also
  `Connection::prepareTransaction()`, `transactionInfo()`, `transactionId()` and `$name`.
- `ibase_trans()` gives each link the flags of the last integer before it, as php-firebird does; before, all integers were
  combined. `ibase_query($link, $tr, ...)` with a transaction of another link now fails, as in php-firebird, instead of running
  in the transaction's database.
- The last missing `ibase_*` parts: `IBASE_LOCK_TIMEOUT`, `ibase_query(IBASE_CREATE, 'CREATE DATABASE ...')`,
  `ibase_name_result()` and `ibase_query_affected_rows()`. `ibase_trans()` now builds the transaction parameter buffer item
  for item as php-firebird does: a flag left out leaves that setting to the server (before, `IBASE_COMMITTED` alone meant
  `IBASE_REC_VERSION`, now it means the server's default, as in php-firebird). The results agree with php-firebird 6.1.1.
- Low-level: `Statement::setCursorName()`, and the connection option `databaseCharset` for creating a database.
- **Legacy_Auth** logins, for users of a legacy security database: `'authPlugin' => 'Legacy_Auth'`, or a list such as
  `'Srp256,Srp,Legacy_Auth'` from which the server may choose. Such a connection is not encrypted. It is never offered unless
  named.
- **Keys of encrypted databases**: the option `cryptKey` (a string or a callable) answers the server's database
  encryption plugin when it asks the client for the key, as fbclient's crypt callback does.
- **Firebird 2.5** (protocol 12): name Legacy_Auth among the plugins, for example `'authPlugin' => 'Srp256,Legacy_Auth'`.
  `maxProtocol` now goes down to 12. The tests run against Firebird 2.5 with `FB_AUTH_PLUGIN=Legacy_Auth`, and
  `docker/up.sh 25` starts such a server.

## 0.3.0 (21 December 2026)

- **`ARRAY` columns** are read and written as PHP arrays, in all three APIs (with the flag `IBASE_FETCH_ARRAYS` in the ibase
  functions). Before, the low-level and PDO APIs returned the 8 raw bytes of the array's id; set `Statement::$fetchArrays` to
  false to get the id, now as a `BlobId`. The Firebird 6 snapshot 6.0.0.2610 cannot read arrays with more than 360 bytes of data,
  with any client.
- **Idle timeouts** (`Connection::setIdleTimeout()`, Firebird 4 and later), also as an option of `FirebirdPure\PDO`.

## 0.2.0 (21 December 2026)

New, in the low-level API unless noted:

- **Batches** (`Connection::batch()`, Firebird 4 and later): many rows for one statement in a few round trips.
- **Services API** (`FirebirdPure\Service`): backup and restore, also to and from files on the client, users, statistics,
  validation, shutdown and other maintenance. The `ibase_service_*`, `ibase_backup()` and related functions use it.
- **Events** (`Connection::listen()`), and `ibase_wait_event()`, `ibase_set_event_handler()`, `ibase_free_event_handler()`.
- **Statement timeouts** (Firebird 4 and later), per statement and per connection, also as an option of `FirebirdPure\PDO`.
- **Cancelling** a running statement from a signal handler (`Connection::cancel()`).

Fixed:

- **Firebird 6, text BLOBs in a character set other than the connection's.** Writing one failed with "Malformed string" or,
  without an error, stored the bytes unconverted, so other clients read wrong characters; reading returned them unconverted.
  This affects all APIs of version 0.1.0 with Firebird 6 snapshots. Text written like that needs to be written again.
  Firebird 3, 4 and 5 are not affected.

## 0.1.0 (21 December 2026)

First version: the wire protocol (versions 13 to 20), a PDO-style API, an ibase-style API and a benchmark against
`pdo_firebird` and php-firebird.
