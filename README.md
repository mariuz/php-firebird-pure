# firebird-pure

A driver for the [Firebird](https://firebirdsql.org) database written in PHP only. It speaks the
Firebird wire protocol over a TCP socket, so it needs neither a C extension (`pdo_firebird`,
`interbase`) nor the Firebird client library (`fbclient`).

It has three faces:

| API | Use it like | Class or functions |
|---|---|---|
| PDO style | `pdo_firebird` | `FirebirdPure\PDO`, a subclass of `\PDO` |
| ibase style | `php-firebird` (the `interbase` extension) | `ibase_*()` and `fbird_*()` functions, defined only when the extension is not loaded; the same functions as `firebird_*()`, always defined |
| Low level | — | `FirebirdPure\Connection`, `FirebirdPure\Statement` |

Status: version 0.9.0, new code. It passes its tests against Firebird 2.5, 3.0, 4.0, 5.0 and a
6.0 snapshot, and it has not been used in production by anyone. Read
[What is not implemented](#what-is-not-implemented) and [What was not tested](#what-was-not-tested)
before relying on it.

## Requirements

- PHP 8.1 or later, 64-bit or 32-bit (see [32-bit PHP](#32-bit-php)). Tested with PHP 8.1 to 8.6 on Linux.
- `ext-gmp` or `ext-bcmath` for the SRP login (gmp is much faster).
- `ext-openssl` with the `chacha20` cipher for ChaCha wire encryption. Without it only Arc4
  (implemented in PHP) or no encryption is possible.
- `ext-zlib` for wire compression only.
- `ext-pcntl` only to cancel a running statement from a signal handler (see below).
- `ext-pdo` (the PDO core, no driver) for the PDO-style API only.
- A Firebird 3.0 or later server reachable over TCP with Srp256, Srp or Legacy_Auth authentication, or a Firebird 2.5
  server (see [Firebird 2.5](#firebird-25)).

## Install

```sh
composer require mariuz/firebird-pure
```

Or load it without Composer:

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

The same scenario of 141 checks (140 on Firebird 3; [tests/scenarios/pdo.php](tests/scenarios/pdo.php)) is run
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
  `REPEATABLE_READ`, `SERIALIZABLE`) and `WRITABLE_TRANSACTION`; `LOCK_TIMEOUT` (see below);
- `ATTR_DATE_FORMAT`, `ATTR_TIME_FORMAT`, `ATTR_TIMESTAMP_FORMAT`, `ATTR_CASE`, `ATTR_ORACLE_NULLS`,
  `ATTR_STRINGIFY_FETCHES`, `ATTR_DEFAULT_FETCH_MODE`, `ATTR_FETCH_TABLE_NAMES`;
- error modes, `errorCode`, `errorInfo` (SQLSTATE, Firebird SQLCODE, message) and exception codes;
- `INSERT ... RETURNING`, `EXECUTE PROCEDURE`, `EXECUTE BLOCK`, selectable procedures;
- on Firebird 4 and later: `INT128`, `NUMERIC(38)`, `DECFLOAT`, `TIMESTAMP WITH TIME ZONE`, `TIME WITH TIME ZONE`.

### Differences from pdo_firebird

- `PDO::FETCH_LAZY` returns a `FirebirdPure\PDORow`, which behaves as PDO's `PDORow` (read by name or position,
  read-only, one object per statement that each fetch refills) but is not an instance of it: PHP's class is final.
- A class given in `ATTR_STATEMENT_CLASS` has to extend `FirebirdPure\PDOStatement`, not `\PDOStatement`. As in PDO, its
  constructor must not be public.
- `ATTR_PERSISTENT` keeps the connection open in `FirebirdPure\Pool` for the next PDO with the same DSN, user, password
  and options, as in PDO: a transaction the object left open is rolled back, and a string that is not a number names a
  separate set. Unlike PDO, two persistent objects open at once share the connection but not the transaction:
  `inTransaction()` of one does not see `beginTransaction()` of the other. See [Persistent connections](#persistent-connections).
- `getApiVersion()` returns 40, since there is no
  client library. `lastInsertId()` fails with `IM001`, as it does in `pdo_firebird`.
- With `ATTR_AUTOCOMMIT` switched off, this class starts a transaction when the first statement needs one.
  `pdo_firebird` has none until `beginTransaction()` is called.
- `LOCK_TIMEOUT` (1008) says what a transaction does on a lock conflict: `-1` waits (the default), `0` fails at once
  (NO WAIT), 1 to 32767 waits that many seconds. It takes the values, the number and the error messages of
  php/php-src#26359, which adds it to `pdo_firebird` and was not merged when this was written; until it is, `Pdo\Firebird`
  has no such constant, so use `FirebirdPure\PDO::LOCK_TIMEOUT`. As there, a change applies to the next transaction and is
  refused inside `beginTransaction()`. Tested against Firebird 2.5, 3, 4 and 5.
- `ARRAY` columns are read and written as PHP arrays, see [Arrays](#low-level-api). `pdo_firebird`
  cannot write them ("Cannot bind to array field") and returned `null` for a stored one.
- Scrollable cursors work here with Firebird 5 and later: `prepare($sql, [PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL])`, then
  `fetch($mode, PDO::FETCH_ORI_PRIOR)` and the other `FETCH_ORI_*` constants. With an older server `prepare` fails.
  This was not compared with `pdo_firebird`. Without `CURSOR_SCROLL` the orientation is ignored.
- Exception messages have the form `SQLSTATE[23000] [-803] text`. The numbers and the text are equal to
  those of `pdo_firebird`; the generic sentence PDO adds after the SQLSTATE is not there.
- `getColumnMeta()` returns the keys of `pdo_firebird` plus `native_type`, `table` and `flags`.
- `ATTR_SERVER_VERSION` and `ATTR_SERVER_INFO` give the server's version, `LI-V5.0.4.1812 Firebird 5.0`. The `pdo_firebird`
  of PHP 8.6 gives the three lines of fbclient's version report there, one of them about fbclient itself. Code that reads a
  version number from it, as the DBAL platform of `satag/doctrine-firebird-driver` does, can decide differently.
- A PHP `bool` bound with `PDO::PARAM_BOOL` to a column that is not `BOOLEAN` (a `SMALLINT`, say) is stored as 1 or 0.
  `pdo_firebird` refuses it with "Binding arrays/objects is not supported" up to PHP 8.4.29, 8.5.14 and 8.6.1; the fix
  ([php/php-src#26449](https://github.com/php/php-src/pull/26449)) is in 8.4.30, 8.5.15 and 8.6.2, which were not out on
  25 December 2026, so it was not tested with them.
- `FirebirdPure\PDO::connect()`, the factory of PHP 8.4, returns an object of this class. On `\PDO` it would return
  `pdo_firebird`'s `Pdo\Firebird`.
- Message texts come from a table built into this library (Firebird 5.0.4 texts, plus codes that are new in
  Firebird 6). A server with newer or translated messages does not change them.
- Extra connection options, given by name in the options array: `wireCrypt`, `cryptPlugin`, `authPlugin`,
  `timeout`, `timeZone`, `wireCompression`, `inlineBlobSize`, `maxProtocol`, `statementTimeout`, `idleTimeout`, `cryptKey`,
  `searchPath` (see [Firebird 6 schemas](#firebird-6-schemas)). `$db->getConnection()` returns the low-level connection.
- Against Firebird 6, `getColumnMeta()` also gives the `schema` of a table column. `pdo_firebird` does not report it.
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

If the `interbase` extension is loaded, the `ibase_*` and `fbird_*` names stay the extension's.

### Next to php-firebird: `firebird_*`

The same functions are also defined as `firebird_*()`, a prefix php-firebird does not use, with or without the
extension. A program can use both: php-firebird under `ibase_*`, this library under `firebird_*`, for example to move
code over one part at a time, or to compare the two.

```php
$old = ibase_connect('dbhost:/data/app.fdb', 'SYSDBA', 'masterkey', 'UTF8');      // php-firebird
$new = firebird_connect('dbhost:/data/app.fdb', 'SYSDBA', 'masterkey', 'UTF8');   // firebird-pure
$res = firebird_query($new, 'select id, name from customer where id > ?', 10);
while ($row = firebird_fetch_assoc($res)) { /* ... */ }
```

- Each API keeps its own handles: a `firebird_*` link is an object that the extension's functions refuse, and the
  other way round. Each has its own default link, its own transactions and its own `*_errmsg()` / `*_errcode()`.
- Warnings and errors name the function called: `firebird_query(): ...`.
- The `IBASE_*` constants are shared; where both define one, the values are the same (checked by a test).
- The php.ini settings are the extension's `ibase.*` settings, read by both.
- `src/Ibase/firebird_functions.php` is generated from `src/Ibase/functions.php` by
  `python tools/make_firebird_functions.py`; a unit test fails if it is out of date.

Tested: the ibase scenario and the extras scenario give the same results under `firebird_*` with php-firebird loaded
as under `ibase_*` without it, and [tests/scenarios/side_by_side.php](tests/scenarios/side_by_side.php) writes and
reads one database through both APIs in one process.

The same scenario of about 100 checks ([tests/scenarios/ibase.php](tests/scenarios/ibase.php)) is run
with php-firebird 6.1.1 and with these functions, and the results must be equal, except for the two
differences listed below. Implemented and compared:

| Functions (each also as `fbird_*`) | |
|---|---|
| `ibase_connect`, `ibase_pconnect`, `ibase_close`, `ibase_drop_db` | The same arguments give the same link. `ibase_pconnect` keeps the connection open in `FirebirdPure\Pool`: `ibase_close` commits its default transaction, rolls back the others and leaves it open for the next `ibase_pconnect` or `ibase_connect`, as php-firebird does. See [Persistent connections](#persistent-connections). The `buffers`, `dialect` (always 3) and `sync` arguments are ignored. |
| `ibase_query`, `ibase_prepare`, `ibase_execute`, `ibase_free_query`, `ibase_free_result` | Return values as in the extension: `true` for DDL, the number of rows for DML that changed rows, a result for statements that return rows, `false` and a warning on error. |
| `ibase_fetch_row`, `ibase_fetch_assoc`, `ibase_fetch_object` | Flags `IBASE_TEXT` / `IBASE_FETCH_BLOBS`, `IBASE_UNIXTIME` and (not compared) `IBASE_FETCH_ARRAYS`. |
| `ibase_num_fields`, `ibase_num_params`, `ibase_field_info`, `ibase_param_info`, `ibase_affected_rows` | |
| `ibase_trans`, `ibase_commit`, `ibase_rollback`, `ibase_commit_ret`, `ibase_rollback_ret` | Flags `IBASE_READ`, `IBASE_WRITE`, `IBASE_COMMITTED`, `IBASE_CONSISTENCY`, `IBASE_CONCURRENCY`, `IBASE_REC_VERSION`, `IBASE_REC_NO_VERSION`, `IBASE_WAIT`, `IBASE_NOWAIT`, `IBASE_LOCK_TIMEOUT`. Several links make a transaction over several databases ([tests/scenarios/ibase_twophase.php](tests/scenarios/ibase_twophase.php)). |
| `ibase_blob_create`, `ibase_blob_add`, `ibase_blob_close`, `ibase_blob_cancel`, `ibase_blob_open`, `ibase_blob_get`, `ibase_blob_info`, `ibase_blob_echo`, `ibase_blob_import` | BLOB ids are the same `0x…` strings. |
| `ibase_gen_id`, `ibase_errmsg`, `ibase_errcode` | `ibase_errcode` is the SQLCODE. |
| `ibase_query(IBASE_CREATE, ...)`, `ibase_name_result`, `ibase_query_affected_rows` | Compared in [tests/scenarios/ibase_extras.php](tests/scenarios/ibase_extras.php), with lock timeouts. |

### Differences from php-firebird

- **Handles are objects, not resources.** `is_resource($link)` is false. Code that checks handles that way has to change.
- Warnings are raised as `E_USER_WARNING` (PHP code cannot raise `E_WARNING`). The text is the same.
- `ibase_field_info()` names `INT128` and `NUMERIC(38,x)` columns by their type; php-firebird 6.1.1 calls them `VARCHAR`.
- Against a Firebird 6 server, php-firebird with a Firebird 5 client library prints object names in messages
  with doubled quotes (`""T""`); this library prints `"T"`.
- `ibase_restore()` takes the backup file first and the database second, as documented. php-firebird 6.1.1 mixes the two
  up: there a restore only works with the arguments swapped, so code written that way has to change.
- `ARRAY` columns work here: PHP arrays as parameters, and with the flag `IBASE_FETCH_ARRAYS` as results (without it you get
  the id, a `0x…` string). php-firebird 6.1.1 stops with a fatal error ("SQL_ARRAY type is not supported").
- Handlers set with `ibase_set_event_handler()` run when the script next calls an `ibase_*` function, not in the
  background. A handler that returns `false` is removed. (php-firebird 6.1.1 with PHP 8.6 crashed here when it called a
  handler, so handlers could not be compared.) `ibase_wait_event()` works as in php-firebird.
- `ibase_trans($link1, $link2)` starts one transaction over both databases, committed in two phases (see "Transactions over
  several databases" below). Use it with a link: `ibase_query($link2, $tr, ...)`; with the transaction alone the call fails
  with "Link id is ambiguous", as in php-firebird. Each link gets the flags of the last integer before it.
- `ibase_query(IBASE_CREATE, "CREATE DATABASE 'host/port:path' USER ... PASSWORD ...")` reads the statement as fbclient
  does: `USER`, `PASSWORD`, `ROLE`, `PAGE_SIZE` and `SET NAMES` go into the creation, and anything else (`DEFAULT CHARACTER
  SET`, for one) is run in the new database afterwards. The new link becomes the default link.
- `IBASE_LOCK_TIMEOUT` works as in php-firebird: with `IBASE_WAIT`, followed by the seconds, as in
  `ibase_trans(IBASE_WAIT | IBASE_LOCK_TIMEOUT, 5, $link)`. The flags of `ibase_trans()` make the same parameter buffer as
  there: a flag left out leaves that setting to the server.
- All functions of php-firebird 6.1.1 exist.
- The `ibase.*` php.ini settings work as in php-firebird, compared with it (`tests/scenarios/ibase_ini.php`,
  `ibase_ini_more.php` and `ibase_persistent_ini.php`):
  - `default_db`, `default_user`, `default_password`, `default_charset`: for `ibase_connect()` without them, or with an
    empty string.
  - `dateformat`, `timeformat`, `timestampformat`, `timeformat_tz`, `timestampformat_tz`: PHP `date()` patterns, for
    columns read and for string parameters written. A string that does not match goes to Firebird as text. Zone-less
    strings are read in UTC, zoned ones in PHP's default zone unless they name one.
  - `default_trans_params`, `default_lock_timeout`: the flags of the default transaction, as for `ibase_trans()`.
  - `legacy_flags` (default `-1`, all on): with flag 1, `IBASE_UNIXTIME` reads zone-less values in the system's time zone
    and a `TIME` as 1899-12-31; without it, in UTC, and a `TIME` stays a string. With flag 2, `ibase_query()` and
    `ibase_execute()` return the number of changed rows; without it, a handle for every statement,
    `ibase_affected_rows()` returns `false` and `ibase_query_affected_rows()` reads the count.
  - `warnings`: flag 1 gives the notice "Implicitly closing an open cursor".
  - `max_links`, `max_persistent`, `allow_persistent` and `reuse_connections`, as in php-firebird: see
    [Persistent connections](#persistent-connections).

  PHP hides the settings of an extension it has not loaded from `ini_get()`, so they are read with `get_cfg_var()`: set
  them in php.ini or with `-d`, not with `ini_set()`. The formats can also be changed at run time in
  `FirebirdPure\Ibase\Runtime::$dateFormat`, `$timeFormat`, `$timestampFormat`, `$timeTzFormat` and `$timestampTzFormat`.
  "The system's time zone" is what the C library's `mktime()` would use: `TZ`, else `/etc/localtime` or `/etc/timezone`;
  on Windows, where none of these is read, PHP's default zone is taken instead.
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
`wireCrypt` (see below), `cryptPlugin` (`ChaCha64`, `ChaCha`, `Arc4`), `authPlugin` (`Srp256`, `Srp`, `Legacy_Auth`, or a list, see below),
`wireCompression`, `inlineBlobSize`, `maxProtocol`, `statementTimeout`, `idleTimeout` (see below), `cryptKey` (see below), `timeout`, `timeZone`, `searchPath` (see below), `create`, `pageSize`, `nativeTypes`. Errors are `FirebirdPure\FirebirdException`s with
`sqlState`, `sqlCode` and `gdsCodes`.

**Encryption.** By default the session is encrypted when the server offers it, and is **in clear when the server has
`WireCrypt = Disabled`**, without an error. Use `'wireCrypt' => 'required'` to refuse such a server; naming a
`cryptPlugin` does the same. `'wireCrypt' => false` switches encryption off. `$connection->cryptPlugin` tells what is in use
(`null`: nothing). `ibase_connect()` takes these options from `FirebirdPure\Ibase\Runtime::$connectionOptions`.

**Encrypted databases.** When a database is encrypted with a plugin whose key holder asks the client for the key
(`KeyHolderPlugin` in firebird.conf), give the key with `'cryptKey' => $key`, or a callable `fn (string $data, int
$maxLength): string` that gets what the server's plugin sends and returns the answer. The server asks during the attach,
and may ask again later; without the option the answer is empty and the attach fails. It does what the callback set with
fbclient's `IProvider::setDbCryptCallback()` does. It was tested only with the example plugins of
Firebird (DbCrypt_example and CryptKeyHolder_example), whose key is one byte; commercial plugins may send other data. The
key travels inside the wire connection, so it is protected only when the connection is encrypted.

**Legacy_Auth.** `'authPlugin' => 'Legacy_Auth'` logs in with the password scheme of Firebird 2.5 and older, for users
that exist only in a legacy security database (`AuthServer` must list `Legacy_Auth`). `'authPlugin' =>
'Srp256,Srp,Legacy_Auth'` offers all three: the first is tried first, and the server may go on with another of the list, for
example when the user has no Srp login. Legacy_Auth is never offered unless it is named. It is weak: the server gets a DES
`crypt()` hash of the password, of which only the first 8 characters count, and since it gives no session key **the
connection cannot be encrypted** (`'wireCrypt' => 'required'` then fails). `$connection->authPlugin` tells which plugin
was used.

**Compression.** `'wireCompression' => true` asks for zlib compression of everything after the first handshake packets;
`$connection->compressed` tells whether the server agreed. It is off by default, as in the Firebird client library. It saves network
traffic and costs CPU time on both sides, so it is meant for slow networks; see the benchmark.

**Small BLOBs.** With protocol 19 the server sends BLOBs of up to 65,535 bytes (2 bytes per segment included) along with the
row, which saves the round trips to open and read each one. This is on by default. `'inlineBlobSize' => 10000` lowers the
limit and `0` switches it off, which is better when a program selects BLOB columns and does not read them. The `ibase_*` functions
use it for `IBASE_TEXT` fetches; `ibase_blob_open` and `ibase_blob_info` still ask the server.

**Scrollable cursors** (protocol 18, Firebird 5 and later):

```php
$st = $c->prepare($tr, 'select id, name from customer order by id');
$st->scrollable = true;                   // before execute()
$st->execute($tr);
$st->fetchLast();  $st->fetchPrior();  $st->fetchFirst();  $st->fetch();
$st->fetchAbsolute(10);                   // counted from 1; -1 is the last row
$st->fetchRelative(-3);
$st->recordCount();
```

<a id="firebird-6-schemas"></a>**Firebird 6 schemas.** The `searchPath` connection option is the list of schemas that
unqualified names are looked up in, as `SET SEARCH_PATH TO` sets it later: `'searchPath' => 'OTHER, PUBLIC'`. The server adds
`SYSTEM` at the end. Older servers ignore the option without an error. The same option works in the PDO style and, through
`FirebirdPure\Ibase\Runtime::$connectionOptions`, in the ibase style. A column's schema is in `$column->schema` and in the
`schema` key of `getColumnMeta()`. The key is there only when the server reports a schema, so only for table columns against
Firebird 6; `pdo_firebird` does not report it. `ibase_field_info()` leaves it out, to give the same arrays as php-firebird,
which has no such key. Arrays in other schemas work too. Tested against the 6.0 snapshot.

**Scripts without SET TERM** (protocol 20, Firebird 6 and later). `executeScript()` splits a script the way isql does with
`SET AUTOTERM ON`: at each semicolon outside strings and comments it asks the server whether the statement is complete, so
PSQL bodies need no `SET TERM`. Each statement runs before the next one is looked at; result sets are not read.

```php
$c->executeScript($tr, <<<'SQL'
    create table t (i integer);
    create procedure double_it (a integer) returns (b integer) as
    begin
      b = a * 2;
      suspend;
    end;
    insert into t select b from double_it(21);
    SQL);
$c->commit($tr);
```

isql commands (`SET TERM`, `SHOW`, `INPUT`, ...) are not understood, and `COMMIT` or `ROLLBACK` in the script would end `$tr`
on the server; commit it yourself. Under it is the prepare flag that protocol 20 adds:
`$c->prepare($tr, $sql, Statement::PREPARE_REQUIRE_SEMICOLON)` keeps a trailing semicolon as the end of the statement, and
text cut short inside a statement fails with GDS code 335544851 ("Unexpected end of command").

**Statement timeouts** (Firebird 4 and later). The server stops a statement that runs too long; the statement fails with
SQLSTATE `HY008` and GDS codes 335544794 and 335545129 (one statement) or 335545128 (the connection's limit). The connection
stays usable.

```php
$st = $c->prepare($tr, $sql);
$st->timeout = 5000;                      // milliseconds, this statement only
$c->setStatementTimeout(30000);           // every statement of the connection (SET STATEMENT TIMEOUT); 0 switches it off
new Connection([... , 'statementTimeout' => 30000]);   // the same as an option; FirebirdPure\PDO takes it too
```

**Idle timeouts** (Firebird 4 and later). `$c->setIdleTimeout(600)`, or the option `'idleTimeout' => 600`, lets the server end the
connection after that many seconds without a request; `0` switches it off. An open transaction is rolled back. The next request
fails with GDS codes 335544856 and 335545131 ("Idle timeout expired"), and a new connection is needed.

**Cancel.** `$c->cancel()` stops what the server is doing for the connection; the statement fails with GDS code 335544794
("operation was cancelled"), and the connection and its transaction stay usable. PHP runs one thing at a time, so call it from
a signal handler:

```php
pcntl_async_signals(true);
pcntl_signal(SIGINT, fn () => $c->cancel());       // Ctrl+C stops the query, not the script
pcntl_signal(SIGALRM, fn () => $c->cancel());
pcntl_alarm(10);                                   // or a time limit kept by the client
```

With async signals on, the driver waits for the server's answer with `stream_select()`, which a signal interrupts; a
plain blocking read would not let the handler run until the server answered. `Connection::CANCEL_DISABLE` and
`CANCEL_ENABLE` make the server refuse and accept cancel requests; `CANCEL_ABORT` closes the socket at once. Cancel works
on every supported server, with each encryption and with compression.

**Events.** `listen()` registers event names (1 to 15 in a set, several sets per connection) for `POST_EVENT` in PSQL:

```php
$ev = $c->listen(['order_added', 'stock_low']);
while (($posted = $ev->wait(30.0)) !== null) {     // seconds; without an argument, as long as it takes
    // e.g. ['order_added' => 2]: committed posts since the last report
}
$ev->poll();                                       // the same without waiting; [] when there is nothing
$ev->close();
```

Posts committed before `listen()` returns are not reported; later ones are counted even while the script does something
else. `wait()` returns `null` when the time is up or a signal handler ran. The server sends the notifications over a
second TCP connection to a port it picks, so behind a firewall or in Docker set `RemoteAuxPort` in `firebird.conf` and
open that port. As with the Firebird client library, this second connection is not encrypted: event names and counts travel in
clear text. When that connection fails, `listen()` throws and the main connection stays usable; on a heavily loaded server it
can, rarely, hang until the server gives up waiting (3 of about 2,500 failures in a stress test), so set `timeout`.

**Services.** `FirebirdPure\Service` is the services API, for administrators mostly:

```php
$s = new FirebirdPure\Service(['host' => 'db1', 'user' => 'SYSDBA', 'password' => '...']);
$s->backup('/data/shop.fdb', '/backup/shop.fbk');              // both files on the server
$s->restore('/backup/shop.fbk', '/data/copy.fdb');             // Service::RES_REPLACE overwrites a database
$s->backupTo('/data/shop.fdb', '/home/me/shop.fbk');           // the backup file on this computer,
$s->restoreFrom('/home/me/shop.fbk', '/data/copy.fdb');        // or an open PHP stream
$s->addUser('ANN', $password, 'Ann');  $s->modifyUser(...);  $s->deleteUser('ANN');  $s->users();
$s->statistics('/data/shop.fdb');                              // gstat; also validateOnline(), repair(), sweep()
$s->shutdown('/data/shop.fdb');  $s->online('/data/shop.fdb'); // also sweep interval, page buffers, read-only, ...
$s->serverVersion();  $s->databases();  $s->log();
$s->nbackup('/data/shop.fdb', '/backup/shop.nbk0', 0);         // nbackup: level 0, then 1, 2, ...
$s->nrestore('/data/copy.fdb', ['/backup/shop.nbk0', '/backup/shop.nbk1']);
```

Each method waits for the end and throws when the server reports an error. `backup()`, `restore()` and `log()` take a callback
that gets the output while the work goes on.

`nbackup()` also takes `Service::NBK_NO_TRIGGERS`, `-direct on|off`, and on Firebird 4 and later the GUID of an earlier backup
(from `RDB$BACKUP_HISTORY`) in place of the level. On Firebird 4 and later `nrestore()` with `Service::NBK_IN_PLACE` applies
increments to an existing database, and `nfix()` (`nbackup -fixup`) makes a file copy of a database taken while it was locked
by `ALTER DATABASE BEGIN BACKUP` usable on its own. Before that, the server cannot open the copy, because it looks for the
copy's `.delta` file. On Firebird 4 and later, `keepDays: N` or `keepRows: N` makes the backup then delete the older rows of
`RDB$BACKUP_HISTORY` (`-clean_history -keep N days|rows`). `keepRows` counts the new backup too, and the backup files stay.
Firebird 3 refuses both. Tested against Firebird 2.5, 3, 4, 5 and the 6.0 snapshot; the newer options against 4, 5 and 6.
`nfix()` was tested on a copy made with `cp` while the database was locked: the copy has the rows written before the lock.

`setMapping()` and `dropMapping()` do what `ALTER ROLE RDB$ADMIN SET | DROP AUTO ADMIN MAPPING` does. Windows administrators
who log in with trusted authentication (`Win_Sspi`) then get the `RDB$ADMIN` role, in the security database, or with a database
argument in that database. Tested against Firebird 3, 4, 5 and the 6.0 snapshot on Linux, where the mapping is stored but
nobody logs in with `Win_Sspi`. No login through it was tested.

A trace session reports what the server does, as `fbtracemgr` does:

```php
$id = $s->traceStart("database\n{\n enabled = true\n log_statement_finish = true\n time_threshold = 0\n}", 'mine');
foreach ($s->output() as $text) { echo $text; }     // waits for more until the session stops
// on another Service connection:
$admin->traceList();  $admin->traceSuspend($id);  $admin->traceResume($id);  $admin->traceStop($id);
```

The configuration is the text of a section of `fbtrace.conf` (Firebird 2.5 has its own syntax, `<database> ... </database>`).
Closing the connection that started a session ends it. Tested against Firebird 2.5, 3, 4 and 5. `start()` and `output()`
run the actions that have no method of their own.

**Transactions over several databases.** `FirebirdPure\DistributedTransaction` starts a transaction on each connection and
commits them in two phases, as `isc_start_multiple()` of fbclient does:

```php
$t = new DistributedTransaction([$c1, $c2]);        // or [$c1, [$c2, $tpb]], and a TPB for all as second argument
$c1->executeImmediate($t->handle($c1), 'update account set balance = balance - 10 where id = 1');
$c2->executeImmediate($t->handle($c2), 'insert into ledger values (1, -10)');
$t->commit();                                       // prepares every part, then commits each; or $t->rollback()
```

- With `prepare()` every part is stored in the database with a description of the whole transaction: the client's host name,
  and each database as the client named it (`Connection::$name`, "host/port:path") with its transaction id. The format is
  fbclient's; gfix reads it (checked with `gfix -list` of Firebird 5). `$c->prepareTransaction($tr, $message)` runs the first
  phase on a single transaction, with a message of your own.
- A client lost after the first phase leaves its parts **in limbo**: their rows can be neither read nor changed by others.
  `$c->limboTransactions()` lists them, and `$c->commit($c->reconnectTransaction($id))` (or `rollback`) finishes one.
  `Service::commitLimbo()`, `rollbackLimbo()` and `recoverLimbo()` are gfix `-commit`, `-rollback` and `-two_phase`. For a
  part with a description, gfix first attaches to every database named there through the client's host, as with fbclient;
  that fails when the client ran on another machine than the server, and then `reconnectTransaction()` is the way.
- Firebird 3 answers `limboTransactions()` only after the connection that prepared the transaction has gone; while it is
  there, the call waits. Firebird 4 and later answer at once, without that transaction.
- `commitRetaining()` and `rollbackRetaining()` work on each part in one phase, as in fbclient.

**Arrays.** `ARRAY` columns are read and written as PHP arrays, in all three APIs:

```php
$c->executeImmediate($tr, 'create table stock (id integer, month_qty integer[12], grid numeric(9,2)[0:1, 3])');  // then commit
$st = $c->prepare($tr, 'insert into stock values (?, ?, ?)');
$st->execute($tr, [1, [5, 0, 3, 1, 1, 0, 0, 2, 4, 4, 6, 9], [['1.50', 2, 3], [4, 5, 6]]]);
// reading gives the subscripts of Firebird as keys: $row[1] is [1 => 5, 2 => 0, ...], $row[2] is [0 => [1 => '1.50', ...], 1 => [...]]
```

- An array to be written needs all its elements, as lists or with Firebird's subscripts as keys. Firebird has no `NULL` inside
  arrays; a whole array can be `NULL`. To change one element, read the array, change it and write it back.
- Elements have the PHP types of plain columns with the same element type. Binary strings (`VARCHAR ... CHARACTER SET OCTETS`)
  lose zero bytes at their end, and ones containing zero bytes can be stored only when all elements have the same length;
  text with zero bytes is refused. The protocol has no better form for these.
- Each array takes a round trip, and the first one of a prepared statement another to look up its type in the system tables. With
  `$st->fetchArrays = false` you get `BlobId` objects, which `$st->readArray($column, $id)` reads.
- Arrays work through views and derived tables. Firebird itself refuses them in `UNION` and `COALESCE`. Batches refuse arrays.
- **Some snapshots of Firebird 6 and 5.0.5 (6.0.0.2611, 5.0.5.2064) cannot read arrays with more than 360 bytes of
  data** (90 integers; a little less with several dimensions): they store them, and then answer "null or invalid array"
  to every client, the C library included. It was a server regression from November 2026, also on Firebird's 4.0 branch;
  the released 5.0.4 and older are fine. Reported as [FirebirdSQL/firebird#9490](https://github.com/FirebirdSQL/firebird/issues/9490)
  and fixed: the snapshots 6.0.0.2619 and 5.0.5.2079 read them (25 December 2026). No release has the fix yet.

**Batches** (Firebird 4 and later). One statement for many rows, sent together and run in one go:

```php
$b = $c->batch($tr, 'insert into t (id, name, photo) values (?, ?, ?)');
foreach ($rows as $row) {
    $b->add($row);                                 // collected, and sent in chunks of about 256 KB
}
$r = $b->execute($tr);                             // runs them all; then the batch can be filled again
$r->affectedRows();  $r->counts;                   // records changed: in total, by each row
$b->close();
```

It takes `INSERT`, `UPDATE`, `DELETE`, `MERGE`, `EXECUTE PROCEDURE` and, from Firebird 5, `EXECUTE BLOCK`, with at least one
parameter. Statements that return values (`RETURNING`, output parameters) are refused.
Inserting 5,000 rows with 9 parameters was 3 to 6 times as fast as one execute per row, see [Benchmark](#benchmark). Things to know:

- At the first row that fails, the server stops and `execute()` throws a `BatchException`, with the row number in `->row`. The
  rows before it stay done in the transaction: roll back if you want none of them.
- With `['multiError' => true]` as the third argument of `batch()` the other rows are run too, nothing is thrown for them, and
  `$r->errors` has the error of each failed row. **Check it.** Messages are kept for the first 64 (`detailedErrors`, up to 256).
- On Firebird 4 and 5 a value the server cannot convert (`'abc'` for an integer, 31 February) is not reported by row: with or
  without `multiError`, `execute()` throws a plain `FirebirdException` without the row number, and no later row is run.
- `add()` refuses text that is too long and invalid UTF-8. It has to: after the first row of a batch, Firebird 4 and 5 store
  both without an error (a `VARCHAR(5)` then holds 7 characters), and Firebird 6 stores invalid UTF-8 in text BLOBs. For the
  other multi-byte character sets (`SJIS_0208`, `GB18030`, ...) and BLOBs passed as a `BlobId` the driver cannot check this.
- The server keeps at most 256 MB of rows until `execute()`, counting each text parameter with its full declared length,
  and as much again for BLOBs. Beyond that you get GDS code 335545198; execute in portions.

There is no batch method in the PDO and ibase APIs.

The protocol version is the highest one both sides know; `maxProtocol` (10 to 20) limits it.

### Firebird 2.5

Firebird 2.5 speaks protocol 12, and the driver speaks it too. Its only login is the password hash of Legacy_Auth, and
Legacy_Auth is never offered unless named, so name it: `'authPlugin' => 'Srp256,Legacy_Auth'` logs in with Srp256 to newer
servers and with Legacy_Auth to Firebird 2.5. Without it the connection fails with a message that says so. The same option
works in `FirebirdPure\PDO` and, through `Runtime::$connectionOptions`, in the `ibase_*` functions. Such a connection is
never encrypted or compressed: Firebird 2.5 cannot do either. Only the first 8 characters of the password count. Anyone who
can answer in the server's place can claim to be Firebird 2.5 and get the hash, so name Legacy_Auth only where it is needed.

What needs a newer server fails as it would with fbclient: `BOOLEAN` and the types of Firebird 4, batches, statement and idle
timeouts, scrollable cursors. Firebird 2.5 waits for the connection that carries events: if the client cannot reach the port
the server names for it, `listen()` fails, and the server answers nothing else on that connection until it gives up waiting.

When gfix cannot reach the other databases of a transaction in limbo, `Service::recoverLimbo()` fails on Firebird 3 and
later; Firebird 2.5 ends without an error and leaves the transaction in limbo.

Firebird 2.5 sends lengths above 32,767 bytes as negative numbers, so with protocol 12 the driver asks for BLOB segments and
information in pieces of at most 32,767 bytes.

### Protocols 10 and 11

Protocol 11 is that of Firebird 2.1, and protocol 10 that of Firebird 2.0, 1.5, 1.0 and InterBase 6. The driver offers
both, with the same Legacy_Auth login as protocol 12. Protocol 10 cannot send a request that names the object the request
before it opens, so preparing a statement and opening a BLOB each cost one more round trip. Neither protocol has cancel:
`cancel()` fails. The process id and name go to the server from protocol 11 on, since older servers do not know them.

These versions are out of support, and no server older than Firebird 2.5 was tested. Firebird 2.5 still accepts both
protocols: the whole suite passes over each against Firebird 2.5.9 (`FB_MAX_PROTOCOL=10` or `11`, see [Tests](#tests)).

## What is implemented in the protocol

- Protocol versions 10 to 20 (Firebird 2.0 uses 10, 2.1 uses 11, 2.5 uses 12, 3.0 uses 15, 4.0 uses 17, 5.0.4 uses 19,
  the 6.0 snapshot uses 20). See [Protocols 10 and 11](#protocols-10-and-11).
- Authentication: Srp256, Srp and Legacy_Auth, including the server going on with another plugin of the list offered.
- Wire encryption: ChaCha64, ChaCha (through OpenSSL) and Arc4.
- Wire compression (zlib), alone and together with each encryption.
- Scrollable cursors (protocol 18), BLOBs sent along with the rows (protocol 19), prepare flags (protocol 20).
- Attach, create and drop a database; ping; database information.
- Event notifications, cancel requests, statement timeouts (protocol 16), idle timeouts (as SQL).
- Batches (protocols 16 and 17), with BLOBs.
- The services API, also with backup data sent to and from the client.
- Transactions with any transaction parameter block; commit and rollback, also retaining.
- Prepare, execute, fetch in batches, row counts, `RETURNING`, procedures. Requests are sent together where the
  protocol allows it (allocate + prepare, execute + fetch), so most calls cost one round trip.
- BLOBs: create, write in segments, read, information; also as parameters and column values.
- Arrays: whole arrays, read and written. Parts of an array (slices) only through SQL, one element at a time.
- Types: `SMALLINT`, `INTEGER`, `BIGINT`, `INT128`, `NUMERIC`/`DECIMAL` of any precision, `FLOAT`, `DOUBLE PRECISION`,
  `CHAR`, `VARCHAR`, `DATE`, `TIME`, `TIMESTAMP`, `BOOLEAN`, `BLOB`, `TIME`/`TIMESTAMP WITH TIME ZONE`.
  `DECFLOAT` is read and written as text (the server is asked to convert it).

## Persistent connections

PDO with `ATTR_PERSISTENT` and `ibase_pconnect()` take their connection from `FirebirdPure\Pool`, which keeps it open
for the rest of the PHP process. A kept connection is handed out again only if it still answers a ping; otherwise a new
one is opened.

The pool is ordinary PHP static data, which PHP clears after every web request under php-fpm and mod_php. There a
persistent connection lasts one request, like any other. It outlives the request only where one process serves many:
worker modes such as FrankenPHP, RoadRunner or Swoole, and long-running scripts. Those were not tested.

- Before a connection is reused, what the last user left open is ended: a PDO rolls back its transaction when the object
  is destroyed, and `ibase_close()` commits the default transaction and rolls back the others.
- The connection's own settings carry over to the next user: statement and idle timeouts, and context variables, for
  example.
- `Pool::count()` tells how many are kept (`Pool::count('ibase')`, `Pool::count('pdo')`), `Pool::closeAll()` closes them
  all.

The php.ini settings of php-firebird apply to `ibase_pconnect()` and `ibase_connect()` as they do there (PDO has none):

- `ibase.allow_persistent=0`: `ibase_pconnect()` is `ibase_connect()`.
- `ibase.max_persistent`: once that many connections are kept, `ibase_pconnect()` opens a link that is not kept, and a
  later `ibase_pconnect()` does not take that link but opens another.
- `ibase.max_links`: the kept connections count as links, whether a link uses them or not, so with `max_links=1` and one
  kept connection no other link can be opened.
- `ibase.reuse_connections=0`: every call opens a new connection, even with the same arguments, and none is kept.

Tested in one process, in `tests/scenarios/persistent.php`: the results equal those of `pdo_firebird` and php-firebird,
except that two persistent PDO objects open at once each keep their own transaction here. The settings are compared with
php-firebird 6.1.1 in `tests/scenarios/ibase_persistent_ini.php`, under eight combinations: the same server connection
at every step, and the same warnings.

## 32-bit PHP

On 32-bit PHP, whose integers have 32 bits, values that need more are handled as `pdo_firebird` and php-firebird handle
them there:

- `BIGINT` columns, `COUNT(*)` and other 64-bit results come back as decimal strings (`'3'`), at every level of the
  library, also when the value would fit in 32 bits; `BIGINT` array elements too. `SMALLINT` and `INTEGER` stay ints.
  To write a value wider than 32 bits, bind it as a string: a PHP float has only 53 bits of precision.
- `IBASE_UNIXTIME` gives `-1` for a moment before 1901-12-13 or after 2038-01-19, as php-firebird does there
  (the C library's `mktime()` fails). This includes the legacy `TIME`, read as a moment on 1899-12-31.
- Not supported there: transaction ids above 2,147,483,647 (`Connection::limboTransactions()`,
  `reconnectTransaction()` and the limbo functions of the service manager), positions past that for scrollable cursors,
  and more than 128 GiB sent over one connection with ChaCha wire encryption.

Tested with PHP 8.4.29 for i386 against Firebird 5.0.4: the whole suite passes, the comparisons with `pdo_firebird` and
php-firebird included (`docker/Dockerfile.i386`).

## Frameworks

`FirebirdPure\PDO` extends `\PDO`, so code that takes a PDO object takes it too. Four were tried on it (Laravel, Doctrine
DBAL, Doctrine ORM and Yii 2), each with one scenario (`tests/frameworks`) that runs once on `pdo_firebird` and once on this
library, with PHP 8.6.1 against Firebird 5.0.4. Each gives the same results on both.

**Laravel** (`illuminate/database` 11.51 with `harrygulliford/laravel-firebird` 3.3.0): schema builder, query builder,
Eloquent models with casts and relations, transactions with savepoints, pagination, `chunk()`, `cursor()`. The package
makes its PDO object in its connector; a subclass that makes this one instead, bound in the container, is all it takes:

```php
final class PureFirebirdConnector extends \HarryGulliford\Firebird\FirebirdConnector
{
    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        return new \FirebirdPure\PDO($dsn, $username, $password, $options);
    }
}

$app->bind('db.connector.firebird', PureFirebirdConnector::class);
```

What fails, fails with both drivers: that package has no auto-increment columns, and `insertGetId()` and saving a
new model ask PDO for `lastInsertId()`, which Firebird does not have; several rows in one `insert()` become
`values (...), (...)`, which Firebird refuses; `DEFAULT` comes after `NOT NULL`, which Firebird refuses too; no `upsert()`.

**Doctrine DBAL** (4.6.0, with the platform of `satag/doctrine-firebird-driver` 4.8.0): schema creation, introspection
and changes, inserts and updates with types (dates, BLOBs, JSON), query builder with limits, array parameters,
constraint violations turned into DBAL's exceptions, transactions with savepoints. That package's own driver needs
another extension (`fbird_*` functions that php-firebird does not have), so the scenario uses DBAL's PDO layer and the
package's platform, in a driver class of a few lines:

```php
final class PureFirebirdDriver extends \Satag\DoctrineFirebirdDriver\Driver\FirebirdDriver
{
    public function connect(array $params): \Doctrine\DBAL\Driver\Connection
    {
        return new \Doctrine\DBAL\Driver\PDO\Connection(new \FirebirdPure\PDO(
            "firebird:dbname={$params['host']}:{$params['dbname']};charset=UTF8", $params['user'], $params['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]));
    }
}

$conn = \Doctrine\DBAL\DriverManager::getConnection(['driverClass' => PureFirebirdDriver::class, 'serverVersion' => '2.5',
    'host' => 'localhost', 'dbname' => '/data/app.fdb', 'user' => 'SYSDBA', 'password' => 'masterkey']);
```

The package's platforms for Firebird 3 to 5 fail to create tables on both drivers ("conversion error from string
"1""); its generic platform, which `'serverVersion' => '2.5'` selects, works. DBAL binds its boolean type with
`PDO::PARAM_BOOL`, which `pdo_firebird` before PHP 8.4.30, 8.5.15 and 8.6.2 refuses for a column that is not `BOOLEAN` and this library takes (see
[Differences from pdo_firebird](#differences-from-pdo_firebird)). `lastInsertId()` fails on both.

**This library's own DBAL driver.** `FirebirdPure\Dbal\Driver` is a Doctrine DBAL 4 driver on the low-level API, with no
PDO in between. It extends the driver base class of `satag/doctrine-firebird-driver` for that package's SQL platforms and
schema manager, so it needs that package (`composer require satag/doctrine-firebird-driver`) but no PHP extension:

```php
$conn = \Doctrine\DBAL\DriverManager::getConnection(['driverClass' => \FirebirdPure\Dbal\Driver::class,
    'host' => 'db1', 'dbname' => '/data/app.fdb', 'user' => 'SYSDBA', 'password' => '...',
    'driverOptions' => ['wireCrypt' => 'required']]);   // any option of FirebirdPure\Connection
```

DBAL picks the package's platform from the server version, so the Firebird 3, 4 and 5 platforms work here (`pdo_firebird`
reports a version the package does not recognise and gets its generic platform). Outside `beginTransaction()` each
statement is committed when it has run, as in auto-commit mode. Server errors become DBAL's exceptions by their ISC status
codes, not by message text. Binding a value to a parameter the statement does not have is an error. A `FLOAT` or
`DOUBLE PRECISION` column comes back as a PHP float; over PDO it is a string. `lastInsertId()` throws, as Firebird has no
such function: use `INSERT ... RETURNING`. The package's schema manager creates databases with `fbird_create_database()`,
which neither php-firebird nor this library has, so the driver defines it when it is missing.

`tests/dbal/run.sh` runs DBAL's own functional tests (4.6) against the driver without a Firebird extension loaded. On
27 December 2026 with PHP 8.6.1, of the 1153 tests 675 were skipped (mostly those written for other databases), and
against Firebird 5.0.4 67 failed. `DRIVER=pdo_firebird SERVER_VERSION=5.0.4` runs the same tests over `pdo_firebird` with
the same platform: the same 67 failed there, and 5 more (wrong exceptions for a bad host, user or password, persistent
connections, an invalid column index). The 67 come from the package's platform and from Firebird itself: SQL it generates
that Firebird refuses (UNION and CTE queries, date arithmetic with a parameter, changes to primary keys and decimal columns,
the default of a `BOOLEAN`), introspection of unique constraints and of defaults with a line break, `SELECT ?` with no type,
connections without a database, `lastInsertId()`. Against Firebird 3.0.14, 4.0.7 and the 6.0 snapshot 67 or 68 failed. The
DBAL scenario of [Frameworks](#frameworks) gives the same results with this driver as on `pdo_firebird` apart from the
float column.

**Doctrine ORM** (3.8.0, on DBAL 4.6.0 and the same platform): schema tool create, update check and drop, entities with
a many-to-one relation and a lazy collection, persist and flush, `find`, DQL joins and aggregates, limits and the
`Paginator`, DQL updates, removals, a rolled back `wrapInTransaction()`, a unique violation. It runs on both DBAL drivers
above, the PDO one and `FirebirdPure\Dbal\Driver`. Ids come from sequences (`#[GeneratedValue(strategy: 'SEQUENCE')]`):
the `IDENTITY` strategy asks for `lastInsertId()`. The platform does not quote reserved words, so a column named `on` fails
on both drivers. A `bool` property fails on `pdo_firebird` before PHP 8.4.30, 8.5.15 and 8.6.2, as in DBAL.

**Yii 2** (2.0.56 with `edgardmessias/yii2-firebird` 0.10.0): `yii\db` query builder, schema reading, `batchInsert()`
(an `EXECUTE BLOCK`), ActiveRecord with `save()` and `delete()`, transactions, a unique violation as `IntegrityException`,
`dropTable()`. `yii\db\Connection::$pdoClass` names the PDO class, so no subclass is needed; the attributes are those
the package's own PDO class sets:

```php
'db' => [
    'class' => \edgardmessias\db\firebird\Connection::class,
    'dsn' => 'firebird:dbname=localhost:/data/app.fdb;charset=UTF8', 'username' => 'SYSDBA', 'password' => '...',
    'pdoClass' => \FirebirdPure\PDO::class,
    'attributes' => [\PDO::ATTR_CASE => \PDO::CASE_LOWER, \PDO::ATTR_FETCH_TABLE_NAMES => false],
],
```

That package's own PDO class runs transactions as `exec('SET TRANSACTION')` and `exec('COMMIT')`, which fail on the
`pdo_firebird` of PHP 8.6 ("invalid transaction handle"); the scenario gives both drivers `PDO`'s own transactions. Yii 2
requires `ezyang/htmlpurifier`, which does not list PHP 8.6 yet, so it installs there only with
`--ignore-platform-req=php`; `yii\db` does not use it. This scenario found two differences from `pdo_firebird`, fixed in
version 0.9.0: `rowCount()` after an `EXECUTE BLOCK` or a DML statement with `RETURNING`, and a lost connection on an
`EXECUTE BLOCK` that runs DDL through `EXECUTE STATEMENT`.

## What is not implemented

- InterBase before 6 (protocols below 10), Win_Sspi and other authentication plugins.
- Embedded and local (non-TCP) connections.
- A connection pool with a size limit, or one shared between PHP processes.

## What was not tested

- PHP on macOS as the client. On Windows only the builds of [PHP on Windows](#php-on-windows) were tried, and not with
  `pdo_firebird` or php-firebird loaded beside this library.
- Connection character sets other than those of the tests: `UTF8`, `NONE`, `UNICODE_FSS`, the multi-byte `SJIS_0208`,
  `EUCJ_0208`, `CP943C`, `KSC_5601`, `BIG_5`, `GB_2312`, `GBK` and `GB18030`, and the single-byte `WIN1250` to `WIN1258`,
  `ISO8859_1`, `ISO8859_2`, `ISO8859_7`, `KOI8R`, `DOS850`, `DOS866` and `TIS620`. For the sets other than UTF8 the tests
  cover text in `VARCHAR`, `CHAR` and text BLOB columns, compared with `pdo_firebird`, not every statement or API. Batches and
  `ARRAY` columns are tested in the same sets plus `WIN1250` to `WIN1252`, `ISO8859_1` and `NONE`, by a round trip only
  (`tests/Server/CharsetsTest.php`): no other driver writes arrays, and `pdo_firebird` has no batches.
- IPv6 other than over the loopback address `::1` (see [Tests](#tests)). Slow or unreliable networks; in particular, what compression gains there was not measured. Connections kept open for hours. Many connections at once.
- Two-phase commits over servers on different machines, and gfix `-two_phase` recovery run where it can reach the client's
  host: the tests have both databases on one server, and the client in another container.
- Keys of encrypted databases with plugins other than Firebird's examples, and on service manager connections (a backup
  of an encrypted database, for example). On Firebird 4 to 6 the example plugins were the builds of the Firebird 3 image.
- Firebird 2.5 other than 2.5.9 SuperServer in Docker (Classic, SuperClassic, other builds); database names with characters
  outside ASCII, which Firebird 2.5 takes in the system's character set. The comparisons with `pdo_firebird` and php-firebird
  ran against it with the client library of Firebird 5, not that of 2.5.
- Frameworks and libraries built on PDO other than those in [Frameworks](#frameworks): Symfony, Yii 3, CakePHP, ...
  No claim is made that they work. Laravel, Doctrine ORM and Yii 2 were tested with one scenario each, not with their own
  test suites; DBAL also with its functional tests.
- Real applications written for php-firebird.

## Tests

The tests need a Firebird server. With Docker:

```sh
docker/up.sh 3 4 5 6         # Firebird 3, 4, 5 and a 6 snapshot on a Docker network
docker build -t fbpure-php:8.6 docker
docker/php.sh composer install
FB_HOST=fbpure-fb5 docker/php.sh vendor/bin/phpunit
```

The image has PHP with `pdo_firebird` and php-firebird 6.1.1, so the comparison tests run too. `docker/Dockerfile.i386`
builds a 32-bit one (`docker build --platform linux/386 -t fbpure-php32:8.4 -f docker/Dockerfile.i386 docker`, then
`PHP_IMAGE=fbpure-php32:8.4 docker/php.sh vendor/bin/phpunit`). Without the
extensions those tests are skipped and the rest still runs. Against another server set `FB_HOST`, `FB_PORT`,
`FB_USER`, `FB_PASSWORD` and `FB_DIR` (a directory on the server where databases may be created).
`FB_MAX_PROTOCOL` makes the tests offer an older protocol, such as `10` or `11` against Firebird 2.5.

### PHP on Windows

The suite also runs with the PHP builds of windows.php.net (non-thread-safe, x64) and `gmp`, `openssl`, `sodium` and
`mbstring` switched on in php.ini, against a Firebird server in Docker published on a port of the host. For events, set the
server's `RemoteAuxPort` and publish that port too (with the `firebirdsql/firebird` image:
`-e FIREBIRD_CONF_RemoteAuxPort=23051 -p 127.0.0.1:23051:23051`); otherwise the event tests fail, as any client would.
On 24 December 2026, version 0.7.0, the 241 tests passed with PHP 8.6.1 and the 223 of PHPUnit 10 with PHP 8.1.34, both for
Windows x64, against Firebird 5.0.4. Skipped there: the cancel and event tests that use a signal handler (Windows PHP
has no `ext-pcntl`), and the comparisons with `pdo_firebird` and php-firebird, which were not installed.

`tests/frameworks/run.sh` runs the [Frameworks](#frameworks) scenarios on `pdo_firebird` and on this library and compares
them; it installs the packages with composer (`docker/php.sh bash tests/frameworks/run.sh` with `FB_HOST` set).

Result on 28 December 2026, version 0.9.0: the 246 tests pass with PHP 8.6.1 against Firebird 2.5.9 (94 skipped), 3.0.14,
4.0.7, 5.0.4 and 6.0.0.2619, and the Laravel, Doctrine DBAL, Doctrine ORM and Yii 2 scenarios give the same results on both
drivers against 5.0.4; the other results in this paragraph are from version 0.7.0.

Result on 24 December 2026, version 0.7.0: the 241 tests pass with PHP 8.6.1 against Firebird 3.0.14, 4.0.7, 5.0.4 and
6.0.0.2611, with PHP 8.3 against Firebird 5.0.4, with PHP 8.1.34 against Firebird 5.0.4 (223 tests there: PHPUnit on PHP
8.1 counts fewer), and with PHP 8.4.29 for i386 (32-bit) against Firebird 5.0.4. Against Firebird 2.5.9 they also pass over
protocols 10 and 11 (`FB_MAX_PROTOCOL`), with 94 skipped. The Laravel and Doctrine DBAL scenarios give the same results on
both drivers. Against Firebird 2.5.9 (`docker/up.sh 25`, then `FB_HOST=fbpure-fb25
FB_DIR=/firebird/data FB_AUTH_PLUGIN=Legacy_Auth`) they pass with PHP 8.6.1, the comparisons with `pdo_firebird` and
php-firebird included; 92 are skipped there, nearly all for what Firebird 2.5 does not have (protocols 13 and later, Srp,
batches, timeouts, compression), and one for the event connection described in [Firebird 2.5](#firebird-25). Two tests
need servers of their own and are skipped without them: `LegacyAuthTest` one with Legacy_Auth switched on, named by
`FB_LEGACY_HOST`, and `CryptKeyTest` one with Firebird's example encryption plugins, named by `FB_CRYPT_HOST`; the tests say
how those servers are set up. Only the Firebird 3 image has the example plugins; for 4 to 6 they were copied from it, with
links to the newer `libtommath` and `libncurses` they need. The cancel tests need `ext-pcntl`
(the test image has it); they stop a running statement from a `SIGALRM` handler, with and without compression.

On 23 December 2026, after `tests/Server/CharsetsTest.php` was added (batches and arrays in 26 connection character
sets), its 52 tests passed with PHP 8.6.1 against Firebird 2.5.9, 3.0.14, 4.0.7, 5.0.4 and 6.0.0.2610 (the batch half is
skipped before Firebird 4), and the 229 tests of the whole suite passed against Firebird 5.0.4.

Over IPv6: Docker switches IPv6 off inside containers, so start the server with it switched on and run PHP in the
server's network namespace, with the host `::1`. On 22 December 2026 the 173 tests passed this way against Firebird 5.0.4,
the comparisons with `pdo_firebird` and php-firebird and the event connection included:

```sh
docker run -d --name fb5v6 --sysctl net.ipv6.conf.all.disable_ipv6=0 -e FIREBIRD_ROOT_PASSWORD=masterkey firebirdsql/firebird:5
docker run --rm --network container:fb5v6 -v "$PWD":/app -w /app -e FB_HOST=::1 -e FB_DIR=/var/lib/firebird/data \
  fbpure-php:8.6 vendor/bin/phpunit
```

An IPv6 address goes in brackets in a database name: `[::1]/3050:/data/app.fdb` or `inet6://[::1]:3050//data/app.fdb`.

Earlier on 21 December 2026, after protocol 20 was added: the 73 tests pass with PHP 8.6.1 against Firebird 3.0.14, 4.0.7,
5.0.4 and 6.0.0.2610 (snapshot), and with PHP 8.1.34 and 8.3.38 against Firebird 6. The wider matrix below is from
20 December, with the 69 tests of that day (before protocol 20).

Firebird 6 snapshots up to 6.0.0.2611 have a server bug that these tests can run into: the server reuses its request blocks without
clearing the new prepare flags, and connections with protocol 19 or lower never send them. So after any client has prepared
with `PREPARE_REQUIRE_SEMICOLON` (isql's `SET AUTOTERM`, or these tests), a prepare from an older client may get that flag. In
a test here, 1,000 of 1,000 prepares of `execute procedure p` over protocol 19 then failed with "Unexpected end of command".
This driver's protocol 20 connections always send the flags and are not affected; with `maxProtocol` below 20 they are. The
tests here were run on a freshly started Firebird 6 server, one suite at a time. The same server also reports nonsense line
and column numbers when a string is left open with that flag.
A reproduction with only Firebird's own isql is in
[upstream/firebird6-stale-prepare-flags](upstream/firebird6-stale-prepare-flags/ISSUE.md). Reported as
[FirebirdSQL/firebird#9491](https://github.com/FirebirdSQL/firebird/issues/9491) and fixed: against the snapshot 6.0.0.2619
none of the 1,400 prepares of isql 5 failed, in 7 runs of 200 (25 December 2026).

Result on 20 December 2026: the 69 tests pass with PHP 8.1.34, 8.2.37, 8.3.38, 8.4.29, 8.5.14 and 8.6.1, each against
Firebird 3.0.14, 4.0.7, 5.0.4 and 6.0.0.2610 (snapshot), all with `WireCrypt = Required`. With PHP 8.6.1 they also pass
against Firebird 5.0.4 with `WireCrypt = Enabled` and `Disabled`, and Firebird 3.0.14 with `Disabled`. Skipped where they
do not apply: ChaCha and the Firebird 4 types on Firebird 3, protocol versions a server does not have, scrollable cursors and
inline BLOBs before Firebird 5, and the comparison with `pdo_firebird` before PHP 8.4. The protocol tests run every protocol
version from 13 to the server's highest, each with and without compression, and compare 2,800 random cursor movements
with the same movements over a PHP array. In one of the 24 runs a login to Firebird 3 failed once with a lost connection
while six test suites ran at the same time; it did not happen again in about 1,700 further logins, and the cause is not known.
The servers ran with the default `WireCompression = false`; in Firebird that setting only decides whether its own client asks
for compression, and every server agreed when this driver asked.

## Benchmark

Each tagged release is benchmarked by a GitHub workflow, and the results of all releases, with charts and the table of
implemented features, are published at <https://mariuz.github.io/php-firebird-pure/> (see
[benchmark/README.md](benchmark/README.md#results-page-for-each-release)). The numbers below were measured by hand.

[benchmark/](benchmark/) compares `pdo_firebird` 8.6.1, php-firebird 6.1.1 (both with the Firebird 5.0.4 client
library) and this driver on the same operations against the same server. All numbers, the method and the machine are in
[benchmark/RESULTS.md](benchmark/RESULTS.md). Median wall time in milliseconds against Firebird 5.0.4 (protocol 19 for all
drivers), PHP 8.6.1 without JIT, client and server in Docker containers on one host:

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|
| Connect, attach, detach | 64.1 | 8.59 | 6.52 | 7.03 | 6.79 |
| 1,000 × `SELECT 1`, new statement each time | 320 | 415 | 375 | 378 | 391 |
| 1,000 × one prepared `SELECT` | 163 | 150 | 169 | 154 | 171 |
| Insert 5,000 rows, 9 parameters, commit | 2,570 | 1,560 | 1,059 | 1,135 | 1,497 |
| Fetch 10,000 rows, 8 mixed columns | 131 | 40.3 | 36.8 | 35.6 | 89.6 |
| Fetch 100,000 rows, 8 mixed columns | 305 | 402 | 339 | 296 | 746 |
| Fetch 2,000 rows with a 500-character text BLOB each | 17.5 | 16.5 | 20.9 | 17.5 | 65.5 |
| Write a 1 MB BLOB, commit | 549 | 317 | 370 | 229 | 833 |
| Read a 1 MB BLOB | 42.7 | 12.3 | 12.8 | 12.7 | 48.2 |
| Write a 10 MB BLOB, commit | 4,571 | 3,106 | 3,186 | 3,132 | 13,825 |
| Read a 10 MB BLOB | 94.3 | 96.4 | 117 | 109 | 350 |
| Fetch 10,000 rows of `INT128`, `DECFLOAT(34)`, `TIMESTAMP WITH TIME ZONE` | 29.8 | 40.2 | 64.5 | 61.9 | 98.2 |

Batches (`Connection::batch()`) are not in that table, since the extensions have no such thing. `benchmark/batch.php` compares
them with one execute per row, for 5,000 rows with 9 parameters and a commit. Median of 7 runs in milliseconds, 21 December 2026,
all with PHP 8.6.1, one server at a time, on the same busy machine. Single runs
differ by up to five times, and in an earlier round the batches were only 3 to 4 times as fast as single executes:

| Server | pure, batch | pure, one execute per row | pdo_firebird, one execute per row |
|---|---:|---:|---:|
| Firebird 4.0.7 | 285 | 1,353 | 2,059 |
| Firebird 5.0.4 | 270 | 1,441 | 2,295 |
| Firebird 6.0.0.2610 | 357 | 2,106 | 2,509 |

How to read it:

- **The machine was busy with other work during these runs** (1-minute load average between 2.6 and 18.2 on 8 cores),
  more than during the earlier run. Single results such as 64 ms for a `pdo_firebird` connect are outliers of that kind;
  the fastest and slowest runs are in RESULTS.md. Differences below a factor of about 1.5 between drivers are not meaningful here.
- The Firebird 6 runs in RESULTS.md are from 20 December, when this driver spoke protocol 19 at most; it now uses 20 there,
  which adds four bytes to each prepare request. They were not run again.
- Against Firebird 4, 5 and 6 the pure driver is in the same range as the two C extensions for most tests. It is about
  twice as slow on the Firebird 4 types (128-bit numbers and time zones are decoded in PHP).
- **Small BLOBs:** with protocol 19 the server sends them along with the rows. Fetching 2,000 rows with a small BLOB each
  takes about 20 ms on Firebird 5 and 6 with every driver, and about 380 ms on Firebird 4, which has no protocol 19.
  The same test on Firebird 5 with `inlineBlobSize => 0` took 382 ms, against 16.9 ms with the default (one run each, `--only=smallblobs`).
- **Compression costs time on a fast network:** client and server compress and decompress everything, and here the
  network is a bridge on the same host. It can only pay off on a slow link, which was not measured.
- **Against Firebird 3 the pure driver is clearly slower on bulk data:** about 1.5 to 2 times on large fetches and 6 to 7
  times on BLOB reads. Firebird 3 offers only Arc4 encryption, which this driver computes in PHP. Firebird 3 has no protocol 19 either.
- One run per server, one machine.

## Licence

MIT, see [LICENSE](LICENSE). [NOTICE](NOTICE) lists what comes from other projects.
