<?php

declare(strict_types=1);

namespace FirebirdPure\Ibase;

use FirebirdPure\BlobId;
use FirebirdPure\Column;
use FirebirdPure\Connection;
use FirebirdPure\DistributedTransaction;
use FirebirdPure\Dsn;
use FirebirdPure\FirebirdException;
use FirebirdPure\Pool;
use FirebirdPure\Service;
use FirebirdPure\Statement;

/**
 * What the ibase_* functions of this library do. The functions themselves (src/ibase.php)
 * only forward here. Handles are objects (Link, Trans, Query, Result, Blob), not resources.
 */
final class Runtime
{
    public const VERSION = '0.5.0';

    /**
     * PHP date() patterns, as the ibase.dateformat / timeformat / timestampformat settings of php-firebird 6.1.1: for
     * columns read and for string parameters written. Their starting values come from those php.ini settings, if set.
     */
    public static string $dateFormat = 'Y-m-d';
    public static string $timeFormat = 'H:i:s';
    public static string $timestampFormat = 'Y-m-d H:i:s';
    /** The same for TIME WITH TIME ZONE and TIMESTAMP WITH TIME ZONE (ibase.timeformat_tz, ibase.timestampformat_tz) */
    public static string $timeTzFormat = 'H:i:s e';
    public static string $timestampTzFormat = 'Y-m-d H:i:s e';
    /** Used when ibase_connect() is called without them; null means the php.ini setting ibase.default_*, then ISC_USER / ISC_PASSWORD */
    public static ?string $defaultUser = null;
    public static ?string $defaultPassword = null;
    public static ?string $defaultCharset = null;
    public static ?string $defaultDatabase = null;
    /** Extra options for every new connection (wireCrypt, timeout, ...) */
    public static array $connectionOptions = [];

    /** @var array<string,Link> */
    private static array $links = [];
    /** @var \WeakMap<Link,true>|null every link opened without persistence, for ibase.max_links */
    private static ?\WeakMap $normalLinks = null;
    private static ?Link $default = null;
    private static string|false $errmsg = false;
    private static int|false $errcode = false;
    /** @var array<int,EventHandler> */
    private static array $handlers = [];
    private static bool $dispatching = false;
    private static bool $iniRead = false;
    private static ?\DateTimeZone $systemZone = null;
    /** The prefix of the function being called, ibase or firebird, for the messages */
    private static string $api = 'ibase';

    // ------------------------------------------------------------------ errors

    private static function reset(): void
    {
        if (!self::$iniRead) {
            self::readIni();
        }
        self::$errmsg = false;
        self::$errcode = false;
        if (self::$handlers !== [] && !self::$dispatching) {
            self::dispatchEvents();
        }
    }

    /**
     * An ibase.* setting from php.ini or -d. PHP keeps settings of extensions it has not loaded out of ini_get(), so
     * without php-firebird they are read with get_cfg_var(). Null when not set.
     */
    public static function ini(string $name): ?string
    {
        $v = \extension_loaded('interbase') ? ini_get($name) : get_cfg_var($name);
        return \is_string($v) ? $v : null;
    }

    /** The date formats start from php.ini; a property already changed by the program keeps its value. */
    private static function readIni(): void
    {
        self::$iniRead = true;
        foreach (['dateFormat' => ['ibase.dateformat', 'Y-m-d'], 'timeFormat' => ['ibase.timeformat', 'H:i:s'],
            'timestampFormat' => ['ibase.timestampformat', 'Y-m-d H:i:s'], 'timeTzFormat' => ['ibase.timeformat_tz', 'H:i:s e'],
            'timestampTzFormat' => ['ibase.timestampformat_tz', 'Y-m-d H:i:s e']] as $prop => [$name, $default]) {
            $v = self::ini($name);
            if ($v !== null && self::$$prop === $default) {
                self::$$prop = $v;
            }
        }
    }

    /** An integer ibase.* setting, or its default when it is not set */
    private static function iniInt(string $name, int $default): int
    {
        $v = self::ini($name);
        return $v === null ? $default : (int) $v;
    }

    /**
     * ibase.legacy_flags of php-firebird 6.1.1: which old behaviours to keep, all by default (-1).
     * 1: IBASE_UNIXTIME in the system's time zone, TIME too; 2: the query functions return the number of changed rows.
     */
    private static function legacy(int $flag): bool
    {
        return (self::iniInt('ibase.legacy_flags', -1) & $flag) !== 0;
    }

    /**
     * The time zone of the system, which the C library's mktime() uses and php-firebird's legacy IBASE_UNIXTIME with
     * it: TZ, else /etc/localtime or /etc/timezone, else (on Windows, for one) PHP's default zone.
     */
    private static function systemZone(): \DateTimeZone
    {
        if (self::$systemZone !== null) {
            return self::$systemZone;
        }
        $name = null;
        $tz = getenv('TZ');
        if (\is_string($tz) && $tz !== '') {
            $name = ltrim($tz, ':');
        } elseif (PHP_OS_FAMILY !== 'Windows') {
            $link = @readlink('/etc/localtime');
            if (\is_string($link) && ($at = strpos($link, 'zoneinfo/')) !== false) {
                $name = substr($link, $at + 9);
            } elseif (is_file('/etc/timezone')) {
                $name = trim((string) file_get_contents('/etc/timezone'));
            }
        }
        try {
            return self::$systemZone = new \DateTimeZone($name ?? date_default_timezone_get());
        } catch (\Exception) {
            return self::$systemZone = new \DateTimeZone('UTC');
        }
    }

    /** The ibase_* (or fbird_*, firebird_*) function the program called, for warnings that php-firebird gives in its name */
    private static function caller(): string
    {
        $name = 'ibase_trans';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (!isset($frame['class']) && preg_match('/^(ibase|fbird|firebird)_/', $frame['function'])) {
                $name = $frame['function'];
            }
        }
        return $name;
    }

    /** php-firebird reads ibase.default_user / default_password for ibase_connect() only; elsewhere fbclient reads ISC_USER / ISC_PASSWORD */
    private static function defaultUser(bool $ini = false): string
    {
        return self::$defaultUser ?? (($ini ? self::ini('ibase.default_user') ?? '' : '') ?: (getenv('ISC_USER') ?: ''));
    }

    private static function defaultPassword(bool $ini = false): string
    {
        return self::$defaultPassword ?? (($ini ? self::ini('ibase.default_password') ?? '' : '') ?: (getenv('ISC_PASSWORD') ?: ''));
    }

    /** Called by the firebird_* functions around their work, so that messages name them; returns the prefix to restore. */
    public static function enter(string $api): string
    {
        $previous = self::$api;
        self::$api = $api;
        return $previous;
    }

    public static function leave(string $previous): void
    {
        self::$api = $previous;
    }

    /** A message that names an ibase_* function, with the name of the function actually called */
    private static function named(string $message): string
    {
        return self::$api === 'ibase' ? $message : (string) preg_replace('/^ibase(?=[_:])/', self::$api, $message);
    }

    /** @return false */
    private static function fail(string $fn, \Throwable $e): bool
    {
        if ($e instanceof FirebirdException) {
            self::$errmsg = str_replace("\n", ' ', $e->getMessage()) . ' ';
            self::$errcode = $e->sqlCode;
        } else {
            self::$errmsg = $e->getMessage();
            self::$errcode = -999;
        }
        trigger_error(self::named($fn . '(): ' . self::$errmsg), E_USER_WARNING);
        return false;
    }

    public static function errmsg(): string|false
    {
        return self::$errmsg;
    }

    public static function errcode(): int|false
    {
        return self::$errcode;
    }

    // ------------------------------------------------------------------ links

    public static function connect(string $fn, ?string $database, ?string $username, ?string $password, ?string $charset, mixed $buffers, mixed $dialect, ?string $role): Link|false
    {
        self::reset();
        // as in php-firebird, an empty argument means the default too
        if ($database === null || $database === '') {
            $database = self::$defaultDatabase ?? self::ini('ibase.default_db');
        }
        if ($username === null || $username === '') {
            $username = self::defaultUser(true);
        }
        if ($password === null || $password === '') {
            $password = self::defaultPassword(true);
        }
        if ($charset === null || $charset === '') {
            $charset = self::$defaultCharset ?? ((self::ini('ibase.default_charset') ?? '') ?: 'NONE');
        }
        if ($database === null || $database === '') {
            return self::fail($fn, new \InvalidArgumentException('No database given'));
        }
        $key = implode("\0", [$database, $username, $password, strtoupper($charset), (string) $role]);
        // ibase.reuse_connections=0: every call opens a new connection, and none is kept;
        // ibase.allow_persistent=0: ibase_pconnect() is ibase_connect()
        $reuse = self::iniInt('ibase.reuse_connections', 1) !== 0;
        $persistent = $reuse && $fn === 'ibase_pconnect' && self::iniInt('ibase.allow_persistent', 1) !== 0;
        $link = $reuse ? self::$links[$key] ?? null : null;
        // as in php-firebird, ibase_pconnect() takes an open link with the same arguments only if it is persistent
        if ($link !== null && $link->isOpen() && ($link->persistent || !$persistent)) {
            return self::$default = $link;
        }
        $options = Dsn::parseDatabase($database) + [
            'user' => $username,
            'password' => $password,
            'charset' => $charset,
            'role' => (string) $role,
        ] + self::$connectionOptions;
        try {
            // as in php-firebird, ibase_connect() too takes a persistent connection that ibase_close() left open
            $conn = $reuse ? Pool::find('ibase', $options) : null;
            if ($conn !== null) {
                $persistent = true;
            } else {
                // as in php-firebird, kept connections count as links, closed or not
                $max = self::iniInt('ibase.max_links', -1);
                $open = self::openLinks() + Pool::count('ibase');
                if ($max !== -1 && $open >= $max) {
                    return self::fail($fn, new \RuntimeException("Too many open links ($open)"));
                }
                // past ibase.max_persistent, ibase_pconnect() opens a link that is not kept
                $maxKept = self::iniInt('ibase.max_persistent', -1);
                if ($persistent && $maxKept !== -1 && Pool::count('ibase') >= $maxKept) {
                    $persistent = false;
                }
                $conn = $persistent
                    ? Pool::get('ibase', $options, static fn (): Connection => new Connection($options))
                    : new Connection($options);
            }
        } catch (\Throwable $e) {
            return self::fail($fn, $e);
        }
        $link = new Link($conn, $key, $persistent);
        if (!$persistent) {
            self::$normalLinks ??= new \WeakMap();
            self::$normalLinks[$link] = true;
        }
        if ($reuse) {
            self::$links[$key] = $link;
        }
        return self::$default = $link;
    }

    /** Drop a closed link from the links that later calls with the same arguments take. */
    private static function forgetLink(Link $link): void
    {
        if ((self::$links[$link->key] ?? null) === $link) {
            unset(self::$links[$link->key]);
        }
    }

    /** How many links opened without persistence are still open. */
    private static function openLinks(): int
    {
        $n = 0;
        foreach (self::$normalLinks ?? [] as $link => $_) {
            if ($link->isOpen()) {
                ++$n;
            }
        }
        return $n;
    }

    private static function link(mixed $link = null): Link
    {
        if ($link === null) {
            $link = self::$default;
            if ($link === null) {
                throw new \TypeError(self::caller() . '(): A link to the server could not be established');
            }
        }
        if (!$link instanceof Link) {
            throw new \TypeError(self::caller() . '(): supplied argument is not a valid Firebird/InterBase link');
        }
        if (!$link->isOpen()) {
            throw new \TypeError(self::caller() . '(): supplied resource is not a valid Firebird/InterBase link resource');
        }
        return $link;
    }

    /** The transaction a call works in: the given one, or the default transaction of the given (or default) link. */
    private static function trans(mixed $linkOrTrans = null): Trans
    {
        if ($linkOrTrans instanceof Trans) {
            if ($linkOrTrans->handle === 0) {
                throw new \TypeError(self::caller() . '(): supplied resource is not a valid Firebird/InterBase transaction resource');
            }
            if (\count($linkOrTrans->members) > 1) {
                throw new FirebirdException('Link id is ambiguous: transaction spans multiple connections.');
            }
            return $linkOrTrans;
        }
        $link = self::link($linkOrTrans);
        if ($link->default === null) {
            // ibase.default_trans_params and ibase.default_lock_timeout, as php-firebird builds them
            $params = self::iniInt('ibase.default_trans_params', 0);
            $tpb = $params === 0 ? null : self::tpb($params, self::iniInt('ibase.default_lock_timeout', 0), self::caller());
            $link->default = new Trans($link, $link->conn->startTransaction($tpb), true);
        }
        return $link->default;
    }

    public static function close(mixed $link = null): bool
    {
        self::reset();
        $link = self::link($link);
        try {
            $link->close();
        } catch (\Throwable $e) {
            return self::fail('ibase_close', $e);
        } finally {
            self::forgetLink($link);
        }
        return true;
    }

    public static function dropDb(mixed $link = null): bool
    {
        self::reset();
        $link = self::link($link);
        try {
            $link->endAll();
            Pool::forget($link->conn);
            $link->conn->dropDatabase();
        } catch (\Throwable $e) {
            return self::fail('ibase_drop_db', $e);
        } finally {
            self::forgetLink($link);
        }
        return true;
    }

    // ------------------------------------------------------------------ transactions

    public static function startTrans(array $args): Trans|false
    {
        self::reset();
        // like the extension: each link gets the flags of the last integer before it
        $flags = $timeout = 0;
        $parts = [];
        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ($a instanceof Link) {
                $parts[spl_object_id($a)] ??= [self::link($a), self::tpb($flags, $timeout)];
            } elseif (\is_int($a)) {
                $flags = $a;
                if (($flags & IBASE_WAIT) && !($flags & IBASE_NOWAIT) && ($flags & IBASE_LOCK_TIMEOUT)) {
                    if (\is_int($args[$i + 1] ?? null)) {
                        $timeout = $args[++$i];
                    } else {
                        trigger_error(self::named('ibase_trans(): IBASE_LOCK_TIMEOUT expects next argument to be timeout value'), E_USER_WARNING);
                    }
                }
            }
        }
        if (!$parts) {
            $parts[] = [self::link(null), self::tpb($flags, $timeout)];
        }
        try {
            if (\count($parts) === 1) {
                [[$link, $tpb]] = array_values($parts);
                $tr = new Trans($link, $link->conn->startTransaction($tpb), false);
                $link->trans[spl_object_id($tr)] = $tr;
                return $tr;
            }
            $dtc = new DistributedTransaction(array_values(array_map(static fn (array $p): array => [$p[0]->conn, $p[1]], $parts)));
            $members = [];
            foreach ($parts as $id => [$link]) {
                $members[$id] = $m = new Trans($link, $dtc->handle($link->conn), false);
                $link->trans[spl_object_id($m)] = $m;
            }
            $first = reset($members);
            $first->members = $members;
            $first->dtc = $dtc;
            return $first;
        } catch (FirebirdException $e) {
            return self::fail('ibase_trans', $e);
        }
    }

    /** The parameter buffer for the flags of ibase_trans(), item for item as php-firebird builds it. */
    private static function tpb(int $flags, int $timeout, string $fn = 'ibase_trans'): string
    {
        if ($flags === IBASE_DEFAULT) {
            return ''; // the server's defaults
        }
        $tpb = \chr(Connection::TPB_VERSION3);
        if ($flags & IBASE_READ) {
            $tpb .= \chr(Connection::TPB_READ);
        } elseif ($flags & IBASE_WRITE) {
            $tpb .= \chr(Connection::TPB_WRITE);
        }
        if ($flags & IBASE_COMMITTED) {
            $tpb .= \chr(Connection::TPB_READ_COMMITTED);
            if ($flags & IBASE_REC_VERSION) {
                $tpb .= \chr(Connection::TPB_REC_VERSION);
            } elseif ($flags & IBASE_REC_NO_VERSION) {
                $tpb .= \chr(Connection::TPB_NO_REC_VERSION);
            }
        } elseif ($flags & IBASE_CONSISTENCY) {
            $tpb .= \chr(Connection::TPB_CONSISTENCY);
        } elseif ($flags & IBASE_CONCURRENCY) {
            $tpb .= \chr(Connection::TPB_CONCURRENCY);
        }
        if ($flags & IBASE_NOWAIT) {
            $tpb .= \chr(Connection::TPB_NOWAIT);
        } elseif ($flags & IBASE_WAIT) {
            $tpb .= \chr(Connection::TPB_WAIT);
            if ($flags & IBASE_LOCK_TIMEOUT) {
                if ($timeout <= 0 || $timeout > 0x7FFF) {
                    trigger_error(self::named($fn . '(): Invalid timeout parameter'), E_USER_WARNING);
                } else {
                    $tpb .= \chr(Connection::TPB_LOCK_TIMEOUT) . "\x02" . pack('v', $timeout);
                }
            }
        }
        return $tpb;
    }

    /** @param string $how commit, rollback, commit_ret or rollback_ret */
    public static function endTrans(string $how, mixed $linkOrTrans): bool
    {
        self::reset();
        if ($linkOrTrans instanceof Trans) {
            $tr = $linkOrTrans;
            if ($tr->handle === 0) {
                throw new \TypeError(self::caller() . '(): supplied resource is not a valid Firebird/InterBase transaction resource');
            }
        } else {
            $link = self::link($linkOrTrans);
            $tr = $link->default;
            if ($tr === null) {
                return true; // nothing was done in the default transaction
            }
        }
        if ($tr->dtc !== null) {
            // over several links: on failure the transaction stays, so that it can be rolled back
            try {
                match ($how) {
                    'commit' => $tr->dtc->commit(),
                    'rollback' => $tr->dtc->rollback(),
                    'commit_ret' => $tr->dtc->commitRetaining(),
                    'rollback_ret' => $tr->dtc->rollbackRetaining(),
                };
            } catch (FirebirdException $e) {
                return self::fail('ibase_' . $how, $e);
            }
            if (!$tr->dtc->isActive()) {
                foreach ($tr->members as $m) {
                    $m->finish();
                }
                $tr->members = [];
                $tr->dtc = null;
            }
            return true;
        }
        try {
            $conn = $tr->link->conn;
            switch ($how) {
                case 'commit':
                    $h = $tr->handle;
                    $tr->finish();
                    $conn->commit($h);
                    break;
                case 'rollback':
                    $h = $tr->handle;
                    $tr->finish();
                    $conn->rollback($h);
                    break;
                case 'commit_ret':
                    $conn->commitRetaining($tr->handle);
                    break;
                case 'rollback_ret':
                    $conn->rollbackRetaining($tr->handle);
                    break;
            }
        } catch (FirebirdException $e) {
            return self::fail('ibase_' . $how, $e);
        }
        return true;
    }

    // ------------------------------------------------------------------ queries

    /**
     * Split the leading arguments of ibase_query() / ibase_prepare(): [link], [transaction], query.
     *
     * @return array{0:Trans,1:string,2:array}
     */
    private static function queryArgs(array $args): array
    {
        $ctx = $link = null;
        while ($args && !\is_string($args[0])) {
            $a = array_shift($args);
            if ($a instanceof Trans) {
                $ctx = $a;
            } elseif ($a instanceof Link) {
                $link ??= $a;
            } elseif ($a !== null) {
                throw new \TypeError(self::named('ibase: the first arguments must be a link, a transaction or the query'));
            }
        }
        if (!$args) {
            throw new \ArgumentCountError(self::named('ibase: no query given'));
        }
        $sql = array_shift($args);
        if ($ctx !== null && $link !== null && ($ctx->members || $ctx->link !== $link)) {
            // a transaction over several links: its part on the given link
            $part = $ctx->members[spl_object_id($link)]
                ?? throw new FirebirdException('The link takes no part in this transaction', [335544332], -901);
            if ($part->handle === 0) {
                throw new \TypeError(self::caller() . '(): supplied resource is not a valid Firebird/InterBase transaction resource');
            }
            return [$part, $sql, $args];
        }
        return [self::trans($ctx ?? $link), $sql, $args];
    }

    public static function query(array $args): Result|Link|int|bool
    {
        self::reset();
        if (\count($args) === 2 && $args[0] === IBASE_CREATE && \is_string($args[1])) {
            return self::createDatabase($args[1]);
        }
        try {
            [$tr, $sql, $bind] = self::queryArgs($args);
            $st = $tr->link->conn->prepare($tr->handle, $sql);
            $st->fetchBlobs = $st->fetchArrays = false;
            return self::run('ibase_query', $st, $tr, $bind, true);
        } catch (FirebirdException $e) {
            return self::fail('ibase_query', $e);
        }
    }

    public static function prepare(array $args): Query|false
    {
        self::reset();
        try {
            [$tr, $sql] = self::queryArgs($args);
            $st = $tr->link->conn->prepare($tr->handle, $sql);
            $st->fetchBlobs = $st->fetchArrays = false;
            return new Query($st, $tr);
        } catch (FirebirdException $e) {
            return self::fail('ibase_prepare', $e);
        }
    }

    public static function execute(mixed $query, array $bind): Result|int|bool
    {
        self::reset();
        if (!$query instanceof Query || $query->st === null) {
            throw new \TypeError(self::named('ibase_execute(): supplied resource is not a valid Firebird/InterBase query resource'));
        }
        $tr = $query->trans;
        if ($tr->handle === 0) {
            // the default transaction it was prepared in has ended: carry on in the current one
            $tr = $query->trans = self::trans($tr->link);
        }
        if ((self::iniInt('ibase.warnings', 0) & 1) && $query->st->hasCursor() && $query->st->type !== Statement::TYPE_EXEC_PROCEDURE) {
            trigger_error(self::named('ibase_execute(): Implicitly closing an open cursor'), E_USER_NOTICE);
        }
        try {
            return self::run('ibase_execute', $query->st, $tr, $bind, false);
        } catch (FirebirdException $e) {
            return self::fail('ibase_execute', $e);
        }
    }

    /**
     * A string for a date or time parameter read with the configured format, as php-firebird 6.1.1 does: zone-less types
     * in UTC (no daylight saving gap), zoned ones in PHP's default zone unless the string has one. A string that does not match, or with a year outside 1..9999, goes to Firebird as text.
     */
    private static function parseDate(string $v, int $type): string|\DateTimeImmutable
    {
        $format = match ($type) {
            Column::SQL_DATE => self::$dateFormat,
            Column::SQL_TIME => self::$timeFormat,
            Column::SQL_TIMESTAMP => self::$timestampFormat,
            Column::SQL_TIME_TZ, Column::SQL_TIME_TZ_EX => self::$timeTzFormat,
            default => self::$timestampTzFormat,
        };
        if ($format === '') {
            return $v;
        }
        // zoned types take PHP's default zone for a string without one
        $zoned = !\in_array($type, [Column::SQL_DATE, Column::SQL_TIME, Column::SQL_TIMESTAMP], true);
        $d = \DateTimeImmutable::createFromFormat($format, $v, $zoned ? null : new \DateTimeZone('UTC'));
        if ($d === false) {
            return $v;
        }
        $year = (int) $d->format('Y');
        $dated = $type !== Column::SQL_TIME && $type !== Column::SQL_TIME_TZ && $type !== Column::SQL_TIME_TZ_EX;
        if ($dated && ($year < 1 || $year > 9999)) {
            return $v;
        }
        return $d;
    }

    private static function run(string $fn, Statement $st, Trans $tr, array $bind, bool $owned): Result|int|bool
    {
        $n = \count($st->params);
        if (\count($bind) < $n) {
            if ($owned) {
                $st->free();
            }
            trigger_error(self::named("$fn(): Statement expects $n arguments, " . \count($bind) . ' given'), E_USER_WARNING);
            return false;
        }
        $values = [];
        foreach ($st->params as $i => $p) {
            $v = $bind[$i];
            if (($p->type === Column::SQL_BLOB || $p->type === Column::SQL_ARRAY) && \is_string($v) && \strlen($v) === 18 && preg_match('/^0x[0-9a-fA-F]{16}$/', $v)) {
                $v = BlobId::fromString($v);
            } elseif (\is_string($v) && \in_array($p->type, [Column::SQL_DATE, Column::SQL_TIME, Column::SQL_TIMESTAMP, Column::SQL_TIME_TZ,
                Column::SQL_TIMESTAMP_TZ, Column::SQL_TIME_TZ_EX, Column::SQL_TIMESTAMP_TZ_EX], true)) {
                $v = self::parseDate($v, $p->type);
            }
            $values[] = $v;
        }
        $hasRows = (bool) $st->columns;
        $count = !$hasRows && self::legacy(2);
        try {
            $st->execute($tr->handle, $values, $count);
        } catch (FirebirdException $e) {
            if ($owned) {
                $st->free();
            }
            throw $e;
        }
        if ($hasRows) {
            if ($st->hasCursor()) {
                $tr->cursors[$st] = true;
            }
            return new Result($st, $tr, $owned);
        }
        if (!$count) {
            // without the legacy flag, a handle for every statement; ibase_query_affected_rows() asks for the count
            $tr->affected = 0;
            return new Result($st, $tr, $owned);
        }
        $affected = \in_array($st->type, [Statement::TYPE_INSERT, Statement::TYPE_UPDATE, Statement::TYPE_DELETE], true) ? $st->affectedRows() : 0;
        $tr->affected = $affected;
        if ($owned) {
            $st->free();
        }
        return $affected > 0 ? $affected : true;
    }

    public static function freeQuery(mixed $query): bool
    {
        self::reset();
        if (!$query instanceof Query) {
            throw new \TypeError(self::named('ibase_free_query(): supplied resource is not a valid Firebird/InterBase query resource'));
        }
        if ($query->st !== null) {
            $query->st->free();
            $query->st = null;
        }
        return true;
    }

    public static function freeResult(mixed $result): bool
    {
        self::reset();
        self::result($result)->free();
        return true;
    }

    private static function result(mixed $result): Result
    {
        if (!$result instanceof Result) {
            throw new \TypeError(self::caller() . '(): supplied resource is not a valid Firebird/InterBase result resource');
        }
        return $result;
    }

    /**
     * ibase_query(IBASE_CREATE, 'CREATE DATABASE ...'): read the statement the way fbclient does, create the database
     * with what it understood (USER, PASSWORD, ROLE, PAGE_SIZE, SET NAMES), then run the whole statement in the new
     * database if something is left that it did not understand (DEFAULT CHARACTER SET, for one).
     */
    private static function createDatabase(string $sql): Link|false
    {
        try {
            preg_match_all("/'(?:[^']|'')*'|\"(?:[^\"]|\"\")*\"|=|[^\\s'\"=]+/", $sql, $m);
            $tk = $m[0];
            $str = static function (?string $t): ?string {
                return $t !== null && $t !== '' && ($t[0] === "'" || $t[0] === '"') ? str_replace($t[0] . $t[0], $t[0], substr($t, 1, -1)) : null;
            };
            $file = $str($tk[2] ?? null);
            if (strtoupper($tk[0] ?? '') !== 'CREATE' || !\in_array(strtoupper($tk[1] ?? ''), ['DATABASE', 'SCHEMA'], true) || $file === null) {
                throw new FirebirdException('invalid database handle (no active connection)', [335544324], -904, '08003');
            }
            $options = [
                'user' => self::defaultUser(),
                'password' => self::defaultPassword(),
                'charset' => 'NONE',
                'databaseCharset' => '',
            ] + self::$connectionOptions;
            $value = static function (int &$p) use ($tk): string {
                $p++;
                if (($tk[$p] ?? '') === '=') {
                    $p++;
                }
                return $tk[$p++] ?? '';
            };
            $eaten = true;
            for ($p = 3, $n = \count($tk); $p < $n;) {
                switch (strtoupper($tk[$p])) {
                    case 'PAGE_SIZE':
                    case 'PAGESIZE':
                        $options['pageSize'] = (int) $value($p);
                        break;
                    case 'USER':
                        $options['user'] = $str($tk[$p + 1] ?? null) ?? ($tk[$p + 1] ?? '');
                        $p += 2;
                        break;
                    case 'PASSWORD':
                        $options['password'] = $str($tk[$p + 1] ?? null) ?? ($tk[$p + 1] ?? '');
                        $p += 2;
                        break;
                    case 'ROLE':
                        $options['role'] = $tk[$p + 1] ?? '';
                        $p += 2;
                        break;
                    case 'SET':
                        if (strtoupper($tk[$p + 1] ?? '') !== 'NAMES' || $str($tk[$p + 2] ?? null) === null) {
                            throw new FirebirdException('Dynamic SQL Error Token unknown - ' . ($tk[$p + 1] ?? ''), [335544569], -104, '42000');
                        }
                        $options['charset'] = $str($tk[$p + 2]);
                        $p += 3;
                        break;
                    case 'LENGTH':
                        $value($p);
                        break;
                    case 'PAGE':
                    case 'PAGES':
                        $p++;
                        break;
                    default:
                        $eaten = false;
                        break 2;
                }
            }
            $conn = new Connection(Dsn::parseDatabase($file) + ['create' => true] + $options);
            if (!$eaten) {
                $tr = $conn->startTransaction();
                try {
                    $conn->executeImmediateDirect($tr, $sql);
                    $conn->commit($tr);
                } catch (FirebirdException $e) {
                    $conn->rollback($tr);
                    $conn->dropDatabase();
                    throw $e;
                }
            }
        } catch (FirebirdException $e) {
            return self::fail('ibase_query', $e);
        }
        // like php-firebird: the new link becomes the default one, but ibase_connect() does not find it
        $link = new Link($conn, "\0create\0" . spl_object_id($conn));
        return self::$default = $link;
    }

    /** ibase_name_result(): name the cursor of a result, for UPDATE ... WHERE CURRENT OF name. */
    public static function nameResult(mixed $result, string $name): bool
    {
        self::reset();
        $st = self::queryStatement($result);
        try {
            $st?->setCursorName($name);
        } catch (FirebirdException $e) {
            return self::fail('ibase_name_result', $e);
        }
        return true;
    }

    /** ibase_query_affected_rows(): the rows changed by the last run of a query or result. */
    public static function queryAffectedRows(mixed $query): int|false
    {
        self::reset();
        $st = self::queryStatement($query);
        try {
            if ($st === null || $st->type === Statement::TYPE_SELECT || $st->type === Statement::TYPE_SELECT_FOR_UPD) {
                return 0; // php-firebird counts changed rows only; Statement::affectedRows() gives a select's fetched rows
            }
            return $st->affectedRows();
        } catch (FirebirdException $e) {
            return self::fail('ibase_query_affected_rows', $e);
        }
    }

    private static function queryStatement(mixed $q): ?Statement
    {
        if ($q instanceof Result || $q instanceof Query) {
            return $q->st;
        }
        throw new \TypeError(self::caller() . '(): supplied resource is not a valid Firebird/InterBase query resource');
    }

    public static function affectedRows(mixed $linkOrTrans = null): int|false
    {
        self::reset();
        if (!self::legacy(2)) {
            return false; // php-firebird does not read the count then
        }
        if ($linkOrTrans instanceof Trans) {
            return $linkOrTrans->affected;
        }
        $link = self::link($linkOrTrans);
        return $link->default ? $link->default->affected : 0;
    }

    // ------------------------------------------------------------------ fetching

    /** A moment as a Unix timestamp; on 32-bit PHP -1 where it does not fit, as php-firebird gives there (mktime()). */
    private static function unixTime(\DateTimeImmutable $d): int
    {
        if (PHP_INT_SIZE === 8) {
            return $d->getTimestamp();
        }
        $s = $d->format('U');
        return $s === (string) (int) $s ? (int) $s : -1;
    }

    /**
     * A date or time column as php-firebird 6.1.1 returns it: a string in the configured format, or with IBASE_UNIXTIME
     * a timestamp. The legacy IBASE_UNIXTIME (ibase.legacy_flags 1, the default) reads zone-less values in the system's
     * time zone and a TIME on 1899-12-31; without it they are read in UTC and a TIME stays a string. A zoned
     * TIMESTAMP gives its own moment either way.
     */
    private static function dateOut(string $how, string $v, int $flags): string|int
    {
        if ($flags & IBASE_UNIXTIME) {
            if ($how === 'S') {
                return self::unixTime(new \DateTimeImmutable($v));
            }
            $legacy = self::legacy(1);
            if ($how === 'd' || $how === 's') {
                return self::unixTime(new \DateTimeImmutable($v, $legacy ? self::systemZone() : new \DateTimeZone('UTC')));
            }
            if ($legacy) {
                $local = $how === 'T' ? (string) preg_replace('/ \S+$/', '', $v) : $v;
                return self::unixTime(new \DateTimeImmutable('1899-12-31 ' . $local, self::systemZone()));
            }
        }
        [$format, $default] = match ($how) {
            'd' => [self::$dateFormat, 'Y-m-d'],
            't' => [self::$timeFormat, 'H:i:s'],
            's' => [self::$timestampFormat, 'Y-m-d H:i:s'],
            'T' => [self::$timeTzFormat, 'H:i:s e'],
            default => [self::$timestampTzFormat, 'Y-m-d H:i:s e'],
        };
        if ($format === $default) {
            return $v; // the driver's own text is this format
        }
        $d = match ($how) {
            't' => new \DateTimeImmutable('1970-01-01 ' . $v),
            'T' => new \DateTimeImmutable('2020-01-01 ' . $v),
            default => new \DateTimeImmutable($v),
        };
        return $d->format($format);
    }

    /** @return array<int,mixed>|false */
    public static function fetchRow(string $fn, mixed $result, int $flags): array|false
    {
        self::reset();
        $result = self::result($result);
        if ($result->st === null || $result->st->columns === []) {
            return false;
        }
        try {
            $row = $result->st->fetch();
            if ($row === null) {
                return false;
            }
            if ($result->convert === null) {
                $result->convert = self::conversions($result->st);
            }
            foreach ($result->convert as $i => $how) {
                $v = $row[$i];
                if ($v === null) {
                    continue;
                }
                switch ($how) {
                    case 'b':
                        $row[$i] = ($flags & IBASE_FETCH_BLOBS)
                            ? ($v->data ?? $result->trans->link->conn->readBlob($result->trans->handle, $v->id))
                            : (string) $v;
                        break;
                    case 'a':
                        $row[$i] = ($flags & IBASE_FETCH_ARRAYS) ? $result->st->readArray($i, $v) : (string) $v;
                        break;
                    case 's':
                    case 'd':
                    case 't':
                    case 'S':
                    case 'T':
                        $row[$i] = self::dateOut($how, $v, $flags);
                        break;
                }
            }
            return $row;
        } catch (FirebirdException $e) {
            return self::fail($fn, $e);
        }
    }

    /** @return array<int,string> column index => 'b' BLOB, 's' timestamp, 'd' date, 't' time */
    private static function conversions(Statement $st): array
    {
        $out = [];
        foreach ($st->columns as $i => $c) {
            switch ($c->type) {
                case Column::SQL_BLOB:
                    $out[$i] = 'b';
                    break;
                case Column::SQL_ARRAY:
                    $out[$i] = 'a';
                    break;
                case Column::SQL_TIMESTAMP:
                    $out[$i] = 's';
                    break;
                case Column::SQL_DATE:
                    $out[$i] = 'd';
                    break;
                case Column::SQL_TIME:
                    $out[$i] = 't';
                    break;
                case Column::SQL_TIMESTAMP_TZ:
                case Column::SQL_TIMESTAMP_TZ_EX:
                    $out[$i] = 'S';
                    break;
                case Column::SQL_TIME_TZ:
                case Column::SQL_TIME_TZ_EX:
                    $out[$i] = 'T';
                    break;
            }
        }
        return $out;
    }

    public static function fetchAssoc(string $fn, mixed $result, int $flags): array|false
    {
        $row = self::fetchRow($fn, $result, $flags);
        if ($row === false) {
            return false;
        }
        $result->names ??= array_map(static fn (Column $c): string => $c->alias !== '' ? $c->alias : $c->name, $result->st->columns);
        return array_combine($result->names, $row);
    }

    public static function numFields(mixed $result): int
    {
        self::reset();
        if ($result instanceof Query) {
            return $result->st ? \count($result->st->columns) : 0;
        }
        $result = self::result($result);
        return $result->st ? \count($result->st->columns) : 0;
    }

    public static function numParams(mixed $query): int
    {
        self::reset();
        if (!$query instanceof Query || $query->st === null) {
            throw new \TypeError(self::named('ibase_num_params(): supplied resource is not a valid Firebird/InterBase query resource'));
        }
        return \count($query->st->params);
    }

    /** @return array<int|string,string>|false */
    public static function fieldInfo(mixed $handle, int $index, bool $params): array|false
    {
        self::reset();
        $st = $handle instanceof Query || $handle instanceof Result ? $handle->st : null;
        if ($st === null) {
            throw new \TypeError(self::caller() . '(): supplied resource is not a valid Firebird/InterBase ' . ($params ? 'query' : 'result') . ' resource');
        }
        $c = ($params ? $st->params : $st->columns)[$index] ?? null;
        if ($c === null) {
            return false;
        }
        $type = $c->typeName();
        if ($type === 'NUMERIC' || $type === 'DECIMAL') {
            $precision = [Column::SQL_SHORT => 4, Column::SQL_LONG => 9, Column::SQL_INT64 => 18, Column::SQL_INT128 => 38][$c->type] ?? 18;
            $type = "NUMERIC($precision," . (-$c->scale) . ')';
        }
        $info = [$c->name, $c->alias, $c->relation, (string) $c->length, $type];
        return [
            0 => $info[0], 'name' => $info[0],
            1 => $info[1], 'alias' => $info[1],
            2 => $info[2], 'relation' => $info[2],
            3 => $info[3], 'length' => $info[3],
            4 => $info[4], 'type' => $info[4],
        ];
    }

    public static function genId(string $generator, int $increment, mixed $link): int|false
    {
        self::reset();
        if (!preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$|^"(?:[^"]|"")+"$/', $generator)) {
            return self::fail('ibase_gen_id', new \InvalidArgumentException('Invalid generator name'));
        }
        try {
            $tr = self::trans($link);
            $st = $tr->link->conn->prepare($tr->handle, "SELECT GEN_ID($generator, $increment) FROM RDB\$DATABASE");
            try {
                $st->execute($tr->handle);
                $row = $st->fetch();
            } finally {
                $st->free();
            }
            return (int) $row[0];
        } catch (FirebirdException $e) {
            return self::fail('ibase_gen_id', $e);
        }
    }

    // ------------------------------------------------------------------ BLOBs

    /** @return array{0:Trans,1:mixed} the transaction and the remaining argument */
    private static function blobArgs(array $args): array
    {
        if (\count($args) >= 2) {
            return [self::trans($args[0]), $args[1]];
        }
        return [self::trans(null), $args[0] ?? null];
    }

    private static function blobId(mixed $id): BlobId
    {
        if (!\is_string($id)) {
            throw new \TypeError(self::caller() . '(): String is not a BLOB ID');
        }
        try {
            return BlobId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new \TypeError(self::caller() . '(): String is not a BLOB ID');
        }
    }

    public static function blobCreate(mixed $link = null): Blob|false
    {
        self::reset();
        try {
            $tr = self::trans($link);
            $handle = $tr->link->conn->createBlob($tr->handle, $id);
            return new Blob($tr, $handle, $id, true);
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_create', $e);
        }
    }

    public static function blobOpen(array $args): Blob|false
    {
        self::reset();
        try {
            [$tr, $id] = self::blobArgs($args);
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_open', $e);
        }
        $id = self::blobId($id);
        try {
            return new Blob($tr, $tr->link->conn->openBlob($tr->handle, $id->id), $id->id, false);
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_open', $e);
        }
    }

    private static function blob(mixed $blob, string $fn): Blob
    {
        if (!$blob instanceof Blob || $blob->handle === -1) {
            throw new \TypeError("$fn(): supplied resource is not a valid Firebird/InterBase blob resource");
        }
        return $blob;
    }

    public static function blobAdd(mixed $blob, string $data): void
    {
        self::reset();
        $blob = self::blob($blob, 'ibase_blob_add');
        if (!$blob->writing) {
            self::fail('ibase_blob_add', new \RuntimeException('BLOB handle not opened for output'));
            return;
        }
        try {
            $blob->trans->link->conn->putBlob($blob->handle, $data);
        } catch (FirebirdException $e) {
            self::fail('ibase_blob_add', $e);
        }
    }

    public static function blobGet(mixed $blob, int $length): string|false
    {
        self::reset();
        $blob = self::blob($blob, 'ibase_blob_get');
        if ($blob->writing) {
            return self::fail('ibase_blob_get', new \RuntimeException('BLOB handle not opened for input'));
        }
        try {
            $conn = $blob->trans->link->conn;
            while (\strlen($blob->buffer) < $length && !$blob->eof) {
                $blob->buffer .= $conn->getBlob($blob->handle, 65533, $blob->eof);
            }
            $out = substr($blob->buffer, 0, $length);
            $blob->buffer = (string) substr($blob->buffer, \strlen($out));
            return $out;
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_get', $e);
        }
    }

    public static function blobClose(mixed $blob, bool $cancel): string|bool
    {
        self::reset();
        $fn = $cancel ? 'ibase_blob_cancel' : 'ibase_blob_close';
        $blob = self::blob($blob, $fn);
        $handle = $blob->handle;
        $blob->handle = -1;
        try {
            if ($cancel) {
                $blob->trans->link->conn->cancelBlob($handle);
                return true;
            }
            $blob->trans->link->conn->closeBlob($handle);
            return (string) new BlobId($blob->id);
        } catch (FirebirdException $e) {
            return self::fail($fn, $e);
        }
    }

    /** @return array<int|string,int|bool>|false */
    public static function blobInfo(array $args): array|false
    {
        self::reset();
        try {
            [$tr, $id] = self::blobArgs($args);
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_info', $e);
        }
        $id = self::blobId($id);
        $info = ['length' => 0, 'segments' => 0, 'maxSegment' => 0, 'stream' => false];
        $isNull = $id->id === "\0\0\0\0\0\0\0\0";
        if (!$isNull) {
            try {
                $conn = $tr->link->conn;
                $h = $conn->openBlob($tr->handle, $id->id);
                $info = $conn->blobInfo($h);
                $conn->closeBlob($h);
            } catch (FirebirdException $e) {
                return self::fail('ibase_blob_info', $e);
            }
        }
        return [
            0 => $info['length'], 'length' => $info['length'],
            1 => $info['segments'], 'numseg' => $info['segments'],
            2 => $info['maxSegment'], 'maxseg' => $info['maxSegment'],
            3 => $info['stream'], 'stream' => $info['stream'],
            4 => $isNull, 'isnull' => $isNull,
        ];
    }

    public static function blobEcho(array $args): bool
    {
        self::reset();
        try {
            [$tr, $id] = self::blobArgs($args);
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_echo', $e);
        }
        $id = self::blobId($id);
        try {
            echo $tr->link->conn->readBlob($tr->handle, $id->id);
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_echo', $e);
        }
        return true;
    }

    public static function blobImport(array $args): string|false
    {
        self::reset();
        try {
            [$tr, $file] = self::blobArgs($args);
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_import', $e);
        }
        if (!\is_resource($file)) {
            throw new \TypeError(self::named('ibase_blob_import(): the file handle must be a stream'));
        }
        try {
            $conn = $tr->link->conn;
            $handle = $conn->createBlob($tr->handle, $id);
            while (!feof($file)) {
                $chunk = fread($file, 1048576);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $conn->putBlob($handle, $chunk);
            }
            $conn->closeBlob($handle);
            return (string) new BlobId($id);
        } catch (FirebirdException $e) {
            return self::fail('ibase_blob_import', $e);
        }
    }

    // ------------------------------------------------------------------ events

    /** Split [link,] [callback,] names... */
    private static function eventArgs(array $args, bool $callback): array
    {
        $link = null;
        if (($args[0] ?? null) instanceof Link) {
            $link = array_shift($args);
        }
        $fn = null;
        if ($callback) {
            $fn = array_shift($args);
            if (!\is_callable($fn)) {
                throw new \TypeError(self::named('ibase_set_event_handler(): Argument #' . ($link ? 2 : 1) . ' must be a valid callback'));
            }
        }
        if ($args === []) {
            throw new \ArgumentCountError('At least one event name is needed');
        }
        if (\count($args) > 15) {
            throw new \ArgumentCountError('At most 15 events can be given');
        }
        return [self::link($link), $fn, array_map('strval', $args)];
    }

    public static function waitEvent(array $args): string|false
    {
        self::reset();
        try {
            [$link, , $names] = self::eventArgs($args, false);
            $ev = $link->conn->listen($names);
            try {
                do {
                    $posted = $ev->wait(null);
                    // a signal handler ended the wait; carry on unless it closed the link
                } while ($posted === null && $link->conn->isOpen());
            } finally {
                if ($link->conn->isOpen()) {
                    $ev->close();
                }
            }
            if ($posted === null) {
                return false;
            }
            self::dispatchEvents();
            return (string) array_key_first($posted);
        } catch (FirebirdException $e) {
            return self::fail('ibase_wait_event', $e);
        }
    }

    public static function setEventHandler(array $args): EventHandler|false
    {
        self::reset();
        try {
            [$link, $fn, $names] = self::eventArgs($args, true);
            $h = new EventHandler($link, $link->conn->listen($names), $fn);
        } catch (FirebirdException $e) {
            return self::fail('ibase_set_event_handler', $e);
        }
        self::$handlers[spl_object_id($h)] = $h;
        return $h;
    }

    public static function freeEventHandler(mixed $h): bool
    {
        if (!$h instanceof EventHandler) {
            throw new \TypeError(self::named('ibase_free_event_handler(): supplied argument is not a valid Firebird/InterBase event resource'));
        }
        unset(self::$handlers[spl_object_id($h)]);
        try {
            if ($h->link->conn->isOpen()) {
                $h->events->close();
            }
        } catch (FirebirdException $e) {
            return self::fail('ibase_free_event_handler', $e);
        }
        return true;
    }

    /** Run the handlers of the events that have been posted. */
    private static function dispatchEvents(): void
    {
        self::$dispatching = true;
        try {
            foreach (self::$handlers as $key => $h) {
                if (!$h->link->conn->isOpen() || !$h->events->isOpen()) {
                    unset(self::$handlers[$key]);
                    continue;
                }
                try {
                    $posted = $h->events->poll();
                } catch (FirebirdException $e) {
                    unset(self::$handlers[$key]);
                    continue;
                }
                foreach (array_keys($posted) as $name) {
                    if (($h->callback)((string) $name, $h->link) === false) {
                        unset(self::$handlers[$key]);
                        $h->events->close();
                        break;
                    }
                }
            }
        } finally {
            self::$dispatching = false;
        }
    }

    // ------------------------------------------------------------------ services

    public static function serviceAttach(?string $host, ?string $user, #[\SensitiveParameter] ?string $password): Service|false
    {
        self::reset();
        $user ??= self::defaultUser();
        $password ??= self::defaultPassword();
        try {
            return new Service(['user' => $user, 'password' => $password]
                + Dsn::parseDatabase(($host ?? '') === '' ? 'service_mgr' : $host . ':service_mgr') + self::$connectionOptions);
        } catch (\Throwable $e) {
            return self::fail('ibase_service_attach', $e);
        }
    }

    private static function service(string $fn, mixed $service): Service
    {
        if (!$service instanceof Service || !$service->isOpen()) {
            throw new \TypeError("$fn(): supplied resource is not a valid Interbase service manager handle resource");
        }
        return $service;
    }

    public static function serviceDetach(mixed $service): bool
    {
        self::reset();
        self::service('ibase_service_detach', $service)->close();
        return true;
    }

    /** Run $do with the service; like php-firebird, close the service when it fails. */
    private static function withService(string $fn, mixed $service, callable $do): mixed
    {
        self::reset();
        $s = self::service($fn, $service);
        try {
            return $do($s);
        } catch (FirebirdException $e) {
            $s->close();
            return self::fail($fn, $e);
        }
    }

    /** The output of the running action; php-firebird ends each line with a space. Without output: true. */
    private static function serviceOutput(Service $s): string|bool
    {
        $text = '';
        foreach ($s->output() as $part) {
            $text .= $part;
        }
        return $text === '' ? true : str_replace("\n", " \n", $text);
    }

    public static function user(string $fn, int $action, mixed $service, string $user, #[\SensitiveParameter] ?string $password = null, ?string $first = null, ?string $middle = null, ?string $last = null): bool
    {
        return self::withService($fn, $service, static function (Service $s) use ($action, $user, $password, $first, $middle, $last): bool {
            $s->start($action, Service::userArguments($user, $password, $first, $middle, $last));
            return true;
        });
    }

    public static function backupRestore(string $fn, int $action, mixed $service, string $source, string $target, int $options, bool $verbose): string|bool
    {
        // php-firebird 6.1.1 mixes the two up for a restore, and then cannot find the backup file
        [$db, $file] = $action === 1 ? [$source, $target] : [$target, $source];
        return self::withService($fn, $service, static function (Service $s) use ($action, $db, $file, $options, $verbose): string|bool {
            $s->start($action, Service::text(106, $db) . Service::text(5, $file) . Service::int(108, $options) . ($verbose ? "\x6b" : ''));
            return $verbose ? self::serviceOutput($s) : true;
        });
    }

    public static function maintainDb(mixed $service, string $db, int $action, int $argument): bool
    {
        $svc = 8; // properties
        if (\in_array($action, [1, 2, 4, 16, 32, 64], true)) { // IBASE_RPR_*
            $svc = 3; // repair
            $arg = Service::int(108, $argument | $action);
        } elseif ($action === 256 || $action === 512) { // IBASE_PRP_ACTIVATE, IBASE_PRP_DB_ONLINE
            $arg = Service::int(108, $argument | $action);
        } elseif (\in_array($action, [5, 6, 7, 9, 10, 14], true)) {
            // page buffers, sweep interval, shutdown, deny attachments, deny transactions, dialect
            $arg = Service::int($action, $argument);
        } elseif (\in_array($action, [11, 12, 13], true)) { // reserve space, write mode, access mode
            $arg = \chr($action) . \chr($argument & 0xFF);
        } else {
            return self::unknownOption('ibase_maintain_db', $service, $action);
        }
        return self::withService('ibase_maintain_db', $service, static function (Service $s) use ($svc, $db, $arg): bool {
            $s->start($svc, Service::text(106, $db) . $arg);
            return true;
        });
    }

    public static function dbInfo(mixed $service, string $db, int $action, int $argument): string|bool
    {
        if (!\in_array($action, [1, 2, 4, 8, 16], true)) {
            return self::unknownOption('ibase_db_info', $service, $action);
        }
        return self::withService('ibase_db_info', $service, static function (Service $s) use ($db, $action, $argument): string|bool {
            $s->start(11, Service::text(106, $db) . Service::int(108, $argument | $action));
            return self::serviceOutput($s);
        });
    }

    /** @return false */
    private static function unknownOption(string $fn, mixed $service, int $action): bool
    {
        self::reset();
        self::service($fn, $service);
        self::$errmsg = "Unrecognised option ($action)";
        self::$errcode = -999;
        trigger_error(self::named($fn . '(): ' . self::$errmsg), E_USER_WARNING);
        return false;
    }

    public static function serverInfo(mixed $service, int $action): string|array|bool
    {
        return self::withService('ibase_server_info', $service, static function (Service $s) use ($action): string|array|bool {
            // IBASE_SVC_SERVER_VERSION, _IMPLEMENTATION, _USER_DBPATH, _GET_ENV, _GET_ENV_LOCK, _GET_ENV_MSG
            if (\in_array($action, [55, 56, 58, 59, 60, 61], true)) {
                return $s->infoText($action);
            }
            if ($action === 50) { // IBASE_SVC_SVR_DB_INFO
                $d = $s->databases();
                return array_merge(['attachments' => $d['attachments'], 'databases' => $d['databases']], $d['names']);
            }
            if ($action === 68) { // IBASE_SVC_GET_USERS
                $names = [7 => 'user_name', 10 => 'first_name', 11 => 'middle_name', 12 => 'last_name', 5 => 'user_id', 6 => 'group_id'];
                $out = [];
                foreach ($s->rawUsers(7) as $u) {
                    $row = [];
                    foreach ($u as $tag => $v) {
                        if (isset($names[$tag])) {
                            $row[$names[$tag]] = $v;
                        }
                    }
                    $out[] = $row;
                }
                return $out;
            }
            return false;
        });
    }

    // ------------------------------------------------------------------ not implemented

    /** @return false */
}
