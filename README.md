# firebird-pure

A driver for the [Firebird](https://firebirdsql.org) database written in PHP only. It speaks the
Firebird wire protocol over a TCP socket, so it needs neither a C extension (`pdo_firebird`,
`interbase`) nor the Firebird client library (`fbclient`).

It has three faces:

| API | Use it like | Class or functions |
|---|---|---|
| PDO style | `pdo_firebird` | `FirebirdPure\PDO`, a subclass of `\PDO` |
| ibase style | `php-firebird` (the `interbase` extension) | `ibase_*()` and `fbird_*()` functions, defined only when the extension is not loaded |
| Low level | — | `FirebirdPure\Connection`, `FirebirdPure\Statement` |

Status: version 0.1.0, new code. It passes its tests against Firebird 3.0, 4.0, 5.0 and a
6.0 snapshot, and it has not been used in production by anyone. Read
[What is not implemented](#what-is-not-implemented) and [What was not tested](#what-was-not-tested)
before relying on it.

## Requirements

- PHP 8.1 or later, 64-bit. Tested with PHP 8.1 to 8.6 on Linux.
- `ext-gmp` or `ext-bcmath` for the SRP login (gmp is much faster).
- `ext-openssl` with the `chacha20` cipher for ChaCha wire encryption. Without it only Arc4
  (implemented in PHP) or no encryption is possible.
- `ext-pdo` (the PDO core, no driver) for the PDO-style API only.
- A Firebird 3.0 or later server reachable over TCP with Srp or Srp256 authentication.

## Install

The package is not on Packagist. Add the repository to `composer.json`, or load it without Composer:

```php
require 'path/to/firebird-pure/src/autoload.php';
```

## PDO-style API

```php
$db = new FirebirdPure\PDO('firebird:dbname=dbhost/3050:/data/app.fdb;charset=UTF8', 'SYSDBA', 'masterkey', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$st = $db->prepare('select id, name from customer where id > :id');
$st->execute(['id' => 10]);
foreach ($st as $row) { /* ... */ }

$db->beginTransaction();
$db->exec("update customer set name = 'x' where id = 11");
$db->commit();
```

`new \PDO('firebird:...')` and `PDO::connect()` still need the `pdo_firebird` extension: PHP
offers no way to register a PDO driver from PHP code. You have to name `FirebirdPure\PDO`.
The object is a `\PDO`, and its statements are `\PDOStatement`s, so they can be passed to
code that asks for those types.

The same scenario of 111 checks (110 on Firebird 3; [tests/scenarios/pdo.php](tests/scenarios/pdo.php)) is run
through `pdo_firebird` (PHP 8.4, 8.5 and 8.6) and through this class, and the results must be equal,
value for value and type for type. That covers:

- the DSN (`dbname` as `host:path`, `host/port:path` or `inet://host:port/path`, `charset`, `role`);
- `prepare`, `query`, `exec`, `quote`, positional and named parameters, `bindValue`, `bindParam`, `bindColumn`;
- fetch modes `ASSOC`, `NUM`, `BOTH`, `OBJ`, `COLUMN`, `KEY_PAIR`, `NAMED`, `BOUND`, `INTO`, `CLASS`
  (with `PROPS_LATE` and `CLASSTYPE`), `FUNC`, and `GROUP` / `UNIQUE` in `fetchAll`; `fetchColumn`, `fetchObject`, iteration;
- the returned PHP types: integers as `int`, `NUMERIC`/`DECIMAL` as strings, `FLOAT`/`DOUBLE` as strings
  (this is what `pdo_firebird` does), `BOOLEAN` as `bool`, dates and times as strings, BLOBs as strings;
- `rowCount`, `columnCount`, `getColumnMeta`, `closeCursor`;
- autocommit, `beginTransaction`, `commit`, `rollBack`, `inTransaction`;
- the three isolation levels of `Pdo\Firebird` (`TRANSACTION_ISOLATION_LEVEL` with `READ_COMMITTED`,
  `REPEATABLE_READ`, `SERIALIZABLE`) and `WRITABLE_TRANSACTION`;
- `ATTR_DATE_FORMAT`, `ATTR_TIME_FORMAT`, `ATTR_TIMESTAMP_FORMAT`, `ATTR_CASE`, `ATTR_ORACLE_NULLS`,
  `ATTR_STRINGIFY_FETCHES`, `ATTR_DEFAULT_FETCH_MODE`, `ATTR_FETCH_TABLE_NAMES`;
- error modes, `errorCode`, `errorInfo` (SQLSTATE, Firebird SQLCODE, message) and exception codes;
- `INSERT ... RETURNING`, `EXECUTE PROCEDURE`, `EXECUTE BLOCK`, selectable procedures;
- on Firebird 4 and later: `INT128`, `NUMERIC(38)`, `DECFLOAT`, `TIMESTAMP WITH TIME ZONE`, `TIME WITH TIME ZONE`.

### Differences from pdo_firebird

- `ATTR_STATEMENT_CLASS` is implemented but has no test.
- Not implemented: `PDO::FETCH_LAZY`, scrollable cursors, persistent connections (`ATTR_PERSISTENT` is ignored),
  `Pdo\Firebird::getApiVersion()`. `lastInsertId()` fails with `IM001`, as it does in `pdo_firebird`.
- With `ATTR_AUTOCOMMIT` switched off, this class starts a transaction when the first statement needs one.
  `pdo_firebird` has none until `beginTransaction()` is called.
- Exception messages have the form `SQLSTATE[23000] [-803] text`. The numbers and the text are equal to
  those of `pdo_firebird`; the generic sentence PDO adds after the SQLSTATE is not there.
- `getColumnMeta()` returns the keys of `pdo_firebird` plus `native_type`, `table` and `flags`.
- Message texts come from a table built into this library (Firebird 5.0.4 texts, plus codes that are new in
  Firebird 6). A server with newer or translated messages does not change them.
- Extra connection options, given by name in the options array: `wireCrypt`, `cryptPlugin`, `authPlugin`,
  `timeout`, `timeZone`. `$db->getConnection()` returns the low-level connection.
- The `pdo_firebird` of PHP 8.3 and older was not compared: it behaves differently in places, transactions for
  example. This class follows the newer one on every PHP version.

## ibase-style API

```php
require 'vendor/autoload.php';            // defines ibase_*() if the interbase extension is absent

$db = ibase_connect('dbhost/3050:/data/app.fdb', 'SYSDBA', 'masterkey', 'UTF8');
$res = ibase_query($db, 'select id, name from customer where id > ?', 10);
while ($row = ibase_fetch_assoc($res)) { /* ... */ }
ibase_commit($db);
ibase_close($db);
```

If the `interbase` extension is loaded, nothing is defined and the extension's functions are used.

The same scenario of about 100 checks ([tests/scenarios/ibase.php](tests/scenarios/ibase.php)) is run
with php-firebird 6.1.1 and with these functions, and the results must be equal, except for the two
differences listed below. Implemented and compared:

| Functions (each also as `fbird_*`) | |
|---|---|
| `ibase_connect`, `ibase_pconnect`, `ibase_close`, `ibase_drop_db` | The same arguments give the same link. `ibase_pconnect` is `ibase_connect`: there are no persistent links. The `buffers`, `dialect` (always 3) and `sync` arguments are ignored. |
| `ibase_query`, `ibase_prepare`, `ibase_execute`, `ibase_free_query`, `ibase_free_result` | Return values as in the extension: `true` for DDL, the number of rows for DML that changed rows, a result for statements that return rows, `false` and a warning on error. |
| `ibase_fetch_row`, `ibase_fetch_assoc`, `ibase_fetch_object` | Flags `IBASE_TEXT` / `IBASE_FETCH_BLOBS` and `IBASE_UNIXTIME`. |
| `ibase_num_fields`, `ibase_num_params`, `ibase_field_info`, `ibase_param_info`, `ibase_affected_rows` | |
| `ibase_trans`, `ibase_commit`, `ibase_rollback`, `ibase_commit_ret`, `ibase_rollback_ret` | Flags `IBASE_READ`, `IBASE_WRITE`, `IBASE_COMMITTED`, `IBASE_CONSISTENCY`, `IBASE_CONCURRENCY`, `IBASE_REC_VERSION`, `IBASE_REC_NO_VERSION`, `IBASE_WAIT`, `IBASE_NOWAIT`. One database per transaction. |
| `ibase_blob_create`, `ibase_blob_add`, `ibase_blob_close`, `ibase_blob_cancel`, `ibase_blob_open`, `ibase_blob_get`, `ibase_blob_info`, `ibase_blob_echo`, `ibase_blob_import` | BLOB ids are the same `0x…` strings. |
| `ibase_gen_id`, `ibase_errmsg`, `ibase_errcode` | `ibase_errcode` is the SQLCODE. |

### Differences from php-firebird

- **Handles are objects, not resources.** `is_resource($link)` is false. Code that checks handles that way has to change.
- Warnings are raised as `E_USER_WARNING` (PHP code cannot raise `E_WARNING`). The text is the same.
- `ibase_field_info()` names `INT128` and `NUMERIC(38,x)` columns by their type; php-firebird 6.1.1 calls them `VARCHAR`.
- Against a Firebird 6 server, php-firebird with a Firebird 5 client library prints object names in messages
  with doubled quotes (`""T""`); this library prints `"T"`.
- **Not implemented; these warn and return `false`:** `ibase_name_result`, `ibase_query_affected_rows`, the service
  functions (`ibase_service_attach`, `ibase_service_detach`, `ibase_backup`, `ibase_restore`, `ibase_maintain_db`,
  `ibase_db_info`, `ibase_server_info`), user management (`ibase_add_user`, `ibase_modify_user`, `ibase_delete_user`)
  and events (`ibase_wait_event`, `ibase_set_event_handler`, `ibase_free_event_handler`).
- Not implemented: `ibase_query(IBASE_CREATE, 'CREATE DATABASE ...')`, transactions over more than one database, `IBASE_LOCK_TIMEOUT`, array columns (`IBASE_FETCH_ARRAYS`),
  the `ibase.*` php.ini settings other than the defaults for user, password, charset and database. The date formats are
  the static properties `FirebirdPure\Ibase\Runtime::$dateFormat`, `$timeFormat`, `$timestampFormat` (PHP `date()` patterns).
- `ibase_get_client_version()` and its two companions return the version of this library, since there is no client library.

## Low-level API

```php
use FirebirdPure\Connection;

$c = new Connection(['host' => 'dbhost', 'database' => '/data/app.fdb', 'user' => 'SYSDBA', 'password' => 'masterkey']);
$tr = $c->startTransaction();
$st = $c->prepare($tr, 'select id, name from customer where id > ?');
$st->execute($tr, [10]);
while (($row = $st->fetch()) !== null) { /* list of values */ }
$c->commit($tr);
$c->close();
```

Connection options: `host`, `port`, `database`, `user`, `password`, `role`, `charset` (default `UTF8`),
`wireCrypt` (see below), `cryptPlugin` (`ChaCha64`, `ChaCha`, `Arc4`), `authPlugin` (`Srp256`, `Srp`),
`timeout`, `timeZone`, `create`, `pageSize`, `nativeTypes`. Errors are `FirebirdPure\FirebirdException`s with
`sqlState`, `sqlCode` and `gdsCodes`.

**Encryption.** By default the session is encrypted when the server offers it, and is **in clear when the server has
`WireCrypt = Disabled`**, without an error. Use `'wireCrypt' => 'required'` to refuse such a server; naming a
`cryptPlugin` does the same. `'wireCrypt' => false` switches encryption off. `$connection->cryptPlugin` tells what is in use
(`null`: nothing). `ibase_connect()` takes these options from `FirebirdPure\Ibase\Runtime::$connectionOptions`.

## What is implemented in the protocol

- Protocol versions 13 to 17 (Firebird 3.0 uses 15; 4.0, 5.0 and 6.0 use 17 with this driver).
- Authentication: Srp256 and Srp, including the server asking for the other of the two.
- Wire encryption: ChaCha64, ChaCha (through OpenSSL) and Arc4.
- Attach, create and drop a database; ping; database information.
- Transactions with any transaction parameter block; commit and rollback, also retaining.
- Prepare, execute, fetch in batches, row counts, `RETURNING`, procedures. Requests are sent together where the
  protocol allows it (allocate + prepare, execute + fetch), so most calls cost one round trip.
- BLOBs: create, write in segments, read, information; also as parameters and column values.
- Types: `SMALLINT`, `INTEGER`, `BIGINT`, `INT128`, `NUMERIC`/`DECIMAL` of any precision, `FLOAT`, `DOUBLE PRECISION`,
  `CHAR`, `VARCHAR`, `DATE`, `TIME`, `TIMESTAMP`, `BOOLEAN`, `BLOB`, `TIME`/`TIMESTAMP WITH TIME ZONE`.
  `DECFLOAT` is read and written as text (the server is asked to convert it).

## What is not implemented

- Firebird 2.5 and older (protocol below 13), Legacy_Auth, Win_Sspi and other authentication plugins.
- Wire compression. Protocol 18 and 19 features (inline BLOBs, for example).
- Events, the services API (backup, restore, users, statistics), cancelling a running statement.
- `ARRAY` columns. The batch API of Firebird 4. Scrollable cursors. Statement timeouts.
- Transactions over several databases (two-phase commit).
- Embedded and local (non-TCP) connections. Database encryption key callbacks.
- Persistent connections and connection pooling.
- 32-bit PHP.

## What was not tested

- PHP on Windows or macOS as the client. Development was on Windows, but PHP always ran in Linux containers.
- Connection character sets other than `UTF8`, `NONE`, `WIN1250`, `WIN1251`, `WIN1252` and `ISO8859_1`; no multi-byte
  set except UTF8.
- IPv6. Slow or unreliable networks. Connections kept open for hours. Many connections at once.
- Frameworks and libraries built on PDO (Doctrine DBAL, Laravel, ...). No claim is made that they work.
- Real applications written for php-firebird.

## Tests

The tests need a Firebird server. With Docker:

```sh
docker/up.sh 3 4 5 6         # Firebird 3, 4, 5 and a 6 snapshot on a Docker network
docker build -t fbpure-php:8.6 docker
docker/php.sh composer install
FB_HOST=fbpure-fb5 docker/php.sh vendor/bin/phpunit
```

The image has PHP with `pdo_firebird` and php-firebird 6.1.1, so the comparison tests run too. Without the
extensions those tests are skipped and the rest still runs. Against another server set `FB_HOST`, `FB_PORT`,
`FB_USER`, `FB_PASSWORD` and `FB_DIR` (a directory on the server where databases may be created).

Result on 20 December 2026: the 50 tests pass with PHP 8.1.34, 8.2.37, 8.3.38, 8.4.29, 8.5.14 and 8.6.1, each against
Firebird 3.0.14, 4.0.7, 5.0.4 and 6.0.0.2610 (snapshot), all with `WireCrypt = Required`. With PHP 8.6.1 they also pass
against Firebird 5.0.4 with `WireCrypt = Enabled` and `Disabled`, and Firebird 3.0.14 with `Disabled`. Skipped where they
do not apply: ChaCha and the Firebird 4 types on Firebird 3, and the comparison with `pdo_firebird` before PHP 8.4.

## Benchmark

[benchmark/](benchmark/) compares `pdo_firebird` 8.6.1, php-firebird 6.1.1 (both with the Firebird 5.0.4 client
library) and this driver on the same operations against the same server. All numbers, the method and the machine are in
[benchmark/RESULTS.md](benchmark/RESULTS.md). Median wall time in milliseconds against Firebird 5.0.4, PHP 8.6.1
without JIT, client and server in Docker containers on one host:

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API |
|---|---:|---:|---:|---:|
| Connect, attach, detach | 11.7 | 9.11 | 6.50 | 6.57 |
| 1,000 × `SELECT 1`, new statement each time | 310 | 456 | 393 | 403 |
| 1,000 × one prepared `SELECT` | 167 | 163 | 169 | 178 |
| Insert 5,000 rows, 9 parameters, commit | 1,366 | 1,494 | 1,014 | 1,154 |
| Fetch 10,000 rows, 8 mixed columns | 46.0 | 50.0 | 37.9 | 39.6 |
| Fetch 100,000 rows, 8 mixed columns | 358 | 450 | 339 | 354 |
| Write a 1 MB BLOB, commit | 233 | 260 | 214 | 220 |
| Read a 1 MB BLOB | 13.9 | 13.6 | 13.3 | 12.9 |
| Write a 10 MB BLOB, commit | 2,078 | 2,098 | 2,033 | 2,033 |
| Read a 10 MB BLOB | 104 | 99.8 | 125 | 126 |
| Fetch 10,000 rows of `INT128`, `DECFLOAT(34)`, `TIMESTAMP WITH TIME ZONE` | 34.6 | 45.6 | 74.0 | 71.3 |

How to read it:

- Against Firebird 4, 5 and 6 the pure driver is in the same range as the two C extensions for most tests. The
  time is mostly the server and the network round trips, and the encryption is done by OpenSSL.
- It is about twice as slow on the Firebird 4 types (128-bit numbers and time zones are decoded in PHP).
- **Against Firebird 3 it is clearly slower on bulk data:** about 3 times on large fetches and 6 to 9 times on
  BLOB reads. Firebird 3 offers only Arc4 encryption, which this driver computes in PHP. The opcache JIT roughly
  halves that cost.
- The machine was busy with other work during the runs (load average 4.5 to 8.5 on 8 cores), so differences of
  10 to 20 % between drivers are within the noise; the ranges are in RESULTS.md. One run per server, one machine.

## Licence

MIT, see [LICENSE](LICENSE). [NOTICE](NOTICE) lists what comes from other projects.
