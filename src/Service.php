<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * The services API: backup, restore, users, statistics, maintenance and information about the server.
 *
 *   $s = new Service(['host' => 'db1', 'user' => 'SYSDBA', 'password' => '...']);
 *   $s->backup('/data/shop.fdb', '/backup/shop.fbk');      // both files on the server
 *   $s->backupTo('/data/shop.fdb', '/home/me/shop.fbk');   // the backup file on this computer
 *
 * Paths and names are sent as UTF-8. One action runs at a time on a connection. Each method that starts one
 * waits until it has finished, except start(), and throws when it fails.
 */
final class Service
{
    // options of backup()
    public const BKP_IGNORE_CHECKSUMS = 0x01;
    public const BKP_IGNORE_LIMBO = 0x02;
    public const BKP_METADATA_ONLY = 0x04;
    public const BKP_NO_GARBAGE_COLLECT = 0x08;
    public const BKP_NON_TRANSPORTABLE = 0x20;
    public const BKP_CONVERT = 0x40;
    // options of restore()
    public const RES_DEACTIVATE_IDX = 0x0100;
    public const RES_NO_SHADOW = 0x0200;
    public const RES_NO_VALIDITY = 0x0400;
    public const RES_ONE_AT_A_TIME = 0x0800;
    public const RES_REPLACE = 0x1000;
    public const RES_CREATE = 0x2000;
    public const RES_USE_ALL_SPACE = 0x4000;
    // options of statistics()
    public const STS_DATA_PAGES = 0x01;
    public const STS_HEADER = 0x04;
    public const STS_INDEX_PAGES = 0x08;
    public const STS_SYSTEM_RELATIONS = 0x10;
    public const STS_RECORD_VERSIONS = 0x20;
    // options of repair(); it needs exclusive access to the database
    public const RPR_VALIDATE = 0x01;
    public const RPR_SWEEP = 0x02;
    public const RPR_MEND = 0x04;
    public const RPR_CHECK_ONLY = 0x10;
    public const RPR_IGNORE_CHECKSUM = 0x20;
    public const RPR_KILL_SHADOWS = 0x40;
    public const RPR_FULL = 0x80;
    // modes of shutdown() and online()
    public const MODE_NORMAL = 0;
    public const MODE_MULTI = 1;
    public const MODE_SINGLE = 2;
    public const MODE_FULL = 3;

    /** nbackup(): do not run the database triggers on the connection nbackup makes */
    public const NBK_NO_TRIGGERS = 0x01;
    /** nrestore(), Firebird 4 and later: apply the files to the database itself, which must exist */
    public const NBK_IN_PLACE = 0x02;

    // isc_action_svc_*
    private const ACTION_BACKUP = 1;
    private const ACTION_RESTORE = 2;
    private const ACTION_REPAIR = 3;
    private const ACTION_ADD_USER = 4;
    private const ACTION_DELETE_USER = 5;
    private const ACTION_MODIFY_USER = 6;
    private const ACTION_PROPERTIES = 8;
    private const ACTION_STATISTICS = 11;
    private const ACTION_LOG = 12;
    private const ACTION_DISPLAY_USERS = 29;
    private const ACTION_VALIDATE = 30;
    private const ACTION_NBAK = 20;
    private const ACTION_NREST = 21;
    private const ACTION_TRACE_START = 22;
    private const ACTION_TRACE_STOP = 23;
    private const ACTION_TRACE_SUSPEND = 24;
    private const ACTION_TRACE_RESUME = 25;
    private const ACTION_TRACE_LIST = 26;
    private const ACTION_SET_MAPPING = 27;
    private const ACTION_DROP_MAPPING = 28;
    private const ACTION_NFIX = 31;
    // isc_info_svc_*
    private const INFO_DATABASES = 50;
    private const INFO_SERVER_VERSION = 55;
    private const INFO_IMPLEMENTATION = 56;
    private const INFO_SECURITY_DATABASE = 58;
    private const INFO_LINE = 62;
    private const INFO_TO_EOF = 63;
    private const INFO_TIMEOUT = 64;
    private const INFO_USERS = 68;
    private const INFO_STDIN = 78;
    // isc_spb_*
    private const SPB_FILE = 5;
    private const SPB_DBNAME = 106;
    private const SPB_VERBOSE = 107;
    private const SPB_OPTIONS = 108;

    private const BUFFER = 60000;

    private const SVC_IN_USE = 335544716;

    private Connection $conn;
    /** The last action failed; see start() and query() */
    private bool $failed = false;
    /** Output already read that output() hands out first; see traceStart() */
    private string $pending = '';

    /** @param array<string,mixed> $options host, port, user, password, role and the wire options of Connection */
    public function __construct(array $options)
    {
        $this->conn = new Connection(['service' => true, 'database' => 'service_mgr'] + $options);
    }

    public function getConnection(): Connection
    {
        return $this->conn;
    }

    public function isOpen(): bool
    {
        return $this->conn->isOpen();
    }

    public function close(): void
    {
        $this->conn->close();
    }

    // ------------------------------------------------------------------ the calls all others are made of

    /** A text argument of an action. */
    public static function text(int $tag, string $value): string
    {
        if (\strlen($value) > 65535) {
            throw new \InvalidArgumentException('A service argument is longer than 65535 bytes');
        }
        return \chr($tag) . pack('v', \strlen($value)) . $value;
    }

    /** A 4-byte integer argument of an action. */
    public static function int(int $tag, int $value): string
    {
        return \chr($tag) . pack('V', $value);
    }

    /**
     * Start an action and return at once: isc_service_start(). $arguments is the parameter block after the
     * action code, see text() and int(). Read what it prints, and wait for it to end, with output().
     */
    public function start(int $action, string $arguments = ''): void
    {
        // The server reports the error of an action a moment before it marks the action as finished
        for ($try = $this->failed ? 250 : 0; ; $try--) {
            try {
                $this->conn->serviceStart(\chr($action) . $arguments);
                $this->failed = false;
                return;
            } catch (FirebirdException $e) {
                $busy = \in_array(self::SVC_IN_USE, $e->gdsCodes, true);
                if ($try <= 0 || !$busy) {
                    $this->failed = $this->failed || !$busy;
                    throw $e;
                }
                usleep(20000);
            }
        }
    }

    /** isc_service_query(): the raw answer. */
    public function query(string $items, string $send = '', int $bufferLength = self::BUFFER): string
    {
        if ($this->failed) {
            // the server repeats the error of a failed action to every query until the next action starts
            $this->rawUsers(self::ACTION_DISPLAY_USERS);
        }
        return $this->conn->serviceInfo($send, $items, $bufferLength);
    }

    /**
     * What the running action prints, in pieces as they arrive, until it has ended.
     *
     * @return \Generator<int,string>
     */
    public function output(): \Generator
    {
        if ($this->pending !== '') {
            $part = $this->pending;
            $this->pending = '';
            yield $part;
        }
        foreach ($this->read(self::INFO_TO_EOF, null) as $part) {
            yield $part;
        }
    }

    /**
     * @param resource|null $input what a restore from this side reads
     * @return \Generator<int,string>
     */
    private function read(int $item, $input): \Generator
    {
        // the server answers after a second at the latest, also when the action has printed nothing
        $timeout = \chr(self::INFO_TIMEOUT) . pack('vV', 4, 1);
        $items = \chr($item) . ($input !== null ? \chr(self::INFO_STDIN) : '');
        $wanted = 0;
        while (true) {
            $send = $timeout;
            if ($wanted > 0) {
                // an empty block means the end of the file
                $send .= self::text(self::INFO_LINE, self::readBlock($input, min($wanted, 65000)));
                $wanted = 0;
            }
            try {
                $r = $this->conn->serviceInfo($send . "\x01", $items, self::BUFFER);
            } catch (FirebirdException $e) {
                $this->failed = true;
                throw $e;
            }
            $data = '';
            $more = false;
            for ($p = 0, $n = \strlen($r); $p < $n && $r[$p] !== "\x01";) {
                $tag = \ord($r[$p++]);
                if ($tag === $item) {
                    $len = unpack('v', $r, $p)[1];
                    $data = substr($r, $p + 2, $len);
                    $p += 2 + $len;
                } elseif ($tag === self::INFO_STDIN) {
                    $wanted = unpack('V', $r, $p)[1];
                    $p += 4;
                } else {
                    // truncated (2), not ready (4) or timeout (64): it has not ended
                    $more = true;
                }
            }
            if ($data !== '') {
                yield $data;
            } elseif (!$more && $wanted === 0) {
                return;
            }
        }
    }

    /** @param resource $input */
    private static function readBlock($input, int $length): string
    {
        $data = '';
        while (\strlen($data) < $length && !feof($input)) {
            $part = fread($input, $length - \strlen($data));
            if ($part === false) {
                throw new \RuntimeException('Cannot read the backup file');
            }
            $data .= $part;
        }
        return $data;
    }

    /** Run an action to its end; the text goes to $onOutput in pieces, or is returned when that is null. */
    private function run(int $action, string $arguments, ?callable $onOutput = null): string
    {
        $this->start($action, $arguments);
        $text = '';
        foreach ($this->output() as $part) {
            if ($onOutput !== null) {
                $onOutput($part);
            } else {
                $text .= $part;
            }
        }
        return $text;
    }

    // ------------------------------------------------------------------ backup and restore

    /**
     * Back up a database to a file on the server (gbak). With $onOutput, gbak reports each step to it.
     *
     * @param int $options BKP_* constants
     */
    public function backup(string $database, string $file, int $options = 0, ?callable $onOutput = null): void
    {
        $this->run(self::ACTION_BACKUP, self::text(self::SPB_DBNAME, $database) . self::text(self::SPB_FILE, $file)
            . self::int(self::SPB_OPTIONS, $options) . ($onOutput !== null ? \chr(self::SPB_VERBOSE) : ''), $onOutput);
    }

    /**
     * Back up a database to a file on this computer, or to an open stream. Returns the number of bytes.
     *
     * @param string|resource $target
     */
    public function backupTo(string $database, $target, int $options = 0): int
    {
        $out = \is_resource($target) ? $target : self::open($target, 'wb');
        try {
            $this->start(self::ACTION_BACKUP, self::text(self::SPB_DBNAME, $database) . self::text(self::SPB_FILE, 'stdout')
                . self::int(self::SPB_OPTIONS, $options));
            $bytes = 0;
            foreach ($this->output() as $part) {
                for ($done = 0, $n = \strlen($part); $done < $n; $done += $w) {
                    $w = fwrite($out, $done === 0 ? $part : substr($part, $done));
                    if ($w === false || $w === 0) {
                        throw new \RuntimeException('Cannot write the backup file');
                    }
                }
                $bytes += $n;
            }
            return $bytes;
        } finally {
            if ($out !== $target) {
                fclose($out);
            }
        }
    }

    /**
     * Restore a backup file on the server to a database.
     *
     * @param int $options RES_* constants; RES_CREATE (default) fails when the database exists, RES_REPLACE overwrites it
     * @param int $pageSize 0: as in the backup
     */
    public function restore(string $file, string $database, int $options = self::RES_CREATE, int $pageSize = 0, ?callable $onOutput = null): void
    {
        $this->run(self::ACTION_RESTORE, self::restoreArguments($file, $database, $options, $pageSize)
            . ($onOutput !== null ? \chr(self::SPB_VERBOSE) : ''), $onOutput);
    }

    /**
     * Restore a backup file on this computer, or an open stream, to a database on the server.
     *
     * @param string|resource $source
     */
    public function restoreFrom($source, string $database, int $options = self::RES_CREATE, int $pageSize = 0): void
    {
        $in = \is_resource($source) ? $source : self::open($source, 'rb');
        try {
            $this->start(self::ACTION_RESTORE, self::restoreArguments('stdin', $database, $options, $pageSize));
            foreach ($this->read(self::INFO_TO_EOF, $in) as $part) {
                // nothing is printed without the verbose option
            }
        } finally {
            if ($in !== $source) {
                fclose($in);
            }
        }
    }

    private static function restoreArguments(string $file, string $database, int $options, int $pageSize): string
    {
        return self::text(self::SPB_FILE, $file) . self::text(self::SPB_DBNAME, $database)
            . ($pageSize > 0 ? self::int(10, $pageSize) : '') . self::int(self::SPB_OPTIONS, $options);
    }

    /** @return resource */
    private static function open(string $file, string $mode)
    {
        $f = @fopen($file, $mode);
        if ($f === false) {
            throw new \RuntimeException("Cannot open '$file'");
        }
        return $f;
    }

    // ------------------------------------------------------------------ nbackup

    /**
     * An nbackup of a database to a file on the server: level 0 copies all pages, level N the pages changed since
     * the last backup of level N-1. With $guid (Firebird 4 and later), the pages changed since the backup with
     * that GUID in RDB$BACKUP_HISTORY, and $level is not sent.
     *
     * With $keepDays or $keepRows (one of them; Firebird 4 and later), the backup then deletes the older rows of
     * RDB$BACKUP_HISTORY: those of more than $keepDays days ago, or all but the newest $keepRows
     * (-clean_history -keep N days|rows). The backup files themselves stay.
     *
     * @param int       $options NBK_NO_TRIGGERS
     * @param bool|null $direct  true or false: whether nbackup bypasses the operating system's cache (-direct on|off)
     */
    public function nbackup(string $database, string $file, int $level = 0, int $options = 0, ?bool $direct = null, ?string $guid = null, ?int $keepDays = null, ?int $keepRows = null): void
    {
        if ($keepDays !== null && $keepRows !== null) {
            throw new \InvalidArgumentException('Give $keepDays or $keepRows, not both');
        }
        $keep = $keepDays ?? $keepRows;
        if ($keep !== null && $keep < 1) {
            throw new \InvalidArgumentException('$keepDays and $keepRows must be 1 or more');
        }
        $this->run(self::ACTION_NBAK, self::text(self::SPB_DBNAME, $database) . self::text(6, $file)
            . ($guid !== null ? self::text(8, $guid) : self::int(5, $level))
            . ($direct !== null ? self::text(7, $direct ? 'ON' : 'OFF') : '')
            . ($options !== 0 ? self::int(self::SPB_OPTIONS, $options) : '')
            . ($keep !== null ? \chr(9) . self::int($keepDays !== null ? 10 : 11, $keep) : ''));
    }

    /**
     * Restore a database from nbackup files on the server: the level 0 file first, then the others in order.
     * With NBK_IN_PLACE (Firebird 4 and later), $files are only the increments, applied to the existing database.
     *
     * @param string|list<string> $files
     * @param int                 $options NBK_IN_PLACE
     */
    public function nrestore(string $database, string|array $files, int $options = 0): void
    {
        $args = self::text(self::SPB_DBNAME, $database);
        foreach ((array) $files as $file) {
            $args .= self::text(6, $file);
        }
        $this->run(self::ACTION_NREST, $args . ($options !== 0 ? self::int(self::SPB_OPTIONS, $options) : ''));
    }

    /**
     * nbackup -fixup (Firebird 4 and later): make a copy of a database that was taken while it was locked
     * with ALTER DATABASE BEGIN BACKUP usable on its own.
     */
    public function nfix(string $database): void
    {
        $this->run(self::ACTION_NFIX, self::text(self::SPB_DBNAME, $database));
    }

    // ------------------------------------------------------------------ auto admin mapping

    /**
     * ALTER ROLE RDB$ADMIN SET AUTO ADMIN MAPPING: Windows administrators who log in with trusted authentication
     * get the RDB$ADMIN role, in the security database, or with $database in that database.
     */
    public function setMapping(?string $database = null): void
    {
        $this->run(self::ACTION_SET_MAPPING, $database !== null ? self::text(self::SPB_DBNAME, $database) : '');
    }

    /** ALTER ROLE RDB$ADMIN DROP AUTO ADMIN MAPPING, in the security database or in $database */
    public function dropMapping(?string $database = null): void
    {
        $this->run(self::ACTION_DROP_MAPPING, $database !== null ? self::text(self::SPB_DBNAME, $database) : '');
    }

    // ------------------------------------------------------------------ trace

    /**
     * Start a user trace session and return its ID. The session runs until traceStop() is called on another
     * service connection, or this one is closed; read what it logs with output(), which waits for more until then.
     *
     * $config is the text of a trace configuration, as in fbtrace.conf; for Firebird 3 and later, for example
     * "database { enabled = true\n log_statement_finish = true }".
     */
    public function traceStart(string $config, ?string $name = null): int
    {
        $this->start(self::ACTION_TRACE_START, ($name !== null ? self::text(2, $name) : '') . self::text(3, $config));
        $text = '';
        foreach ($this->read(self::INFO_TO_EOF, null) as $part) {
            $text .= $part;
            if (preg_match('/Trace session ID (\d+) started\r?\n?/', $text, $m, PREG_OFFSET_CAPTURE)) {
                $this->pending = substr($text, $m[0][1] + \strlen($m[0][0]));
                return (int) $m[1][0];
            }
        }
        // the server reports a bad configuration, or that no trace plugin is loaded, as output
        throw new FirebirdException('The trace session did not start' . (trim($text) !== '' ? ': ' . trim($text) : ''));
    }

    public function traceStop(int $id): void
    {
        $this->traceAction(self::ACTION_TRACE_STOP, $id, 'stopped');
    }

    /** Stop logging, keeping the session. */
    public function traceSuspend(int $id): void
    {
        $this->traceAction(self::ACTION_TRACE_SUSPEND, $id, 'paused');
    }

    public function traceResume(int $id): void
    {
        $this->traceAction(self::ACTION_TRACE_RESUME, $id, 'resumed');
    }

    private function traceAction(int $action, int $id, string $done): void
    {
        $text = $this->run($action, self::int(1, $id));
        if (!preg_match("/Trace session ID $id $done/", $text)) {
            // the server reports an unknown session, or one of another user, as output
            throw new FirebirdException(trim($text) !== '' ? trim($text) : "Trace session ID $id was not $done");
        }
    }

    /**
     * The trace sessions this user may see (all of them for an administrator), with what the server tells of
     * each: id, name, user, date, flags (such as "active", "trace", "log full") and more on some versions.
     *
     * @return list<array<string,mixed>>
     */
    public function traceList(): array
    {
        $sessions = [];
        $i = -1;
        foreach (preg_split('/\r?\n/', $this->run(self::ACTION_TRACE_LIST, '')) as $line) {
            if (preg_match('/^\s*Session ID:\s*(\d+)/', $line, $m)) {
                $sessions[++$i] = ['id' => (int) $m[1]];
            } elseif ($i >= 0 && preg_match('/^\s+([\w ]+?):\s*(.*?)\s*$/', $line, $m)) {
                $key = strtolower($m[1]);
                $sessions[$i][$key] = $key === 'flags' ? preg_split('/\s*,\s*/', $m[2], -1, PREG_SPLIT_NO_EMPTY) : $m[2];
            }
        }
        return $sessions;
    }

    // ------------------------------------------------------------------ users

    /**
     * The users in the security database.
     *
     * @return list<array{user:string,first:string,middle:string,last:string,uid:int,gid:int,admin:bool}>
     */
    public function users(): array
    {
        $users = [];
        foreach ($this->rawUsers(self::ACTION_DISPLAY_USERS) as $u) {
            $users[] = ['user' => $u[7] ?? '', 'first' => $u[10] ?? '', 'middle' => $u[11] ?? '', 'last' => $u[12] ?? '',
                'uid' => $u[5] ?? 0, 'gid' => $u[6] ?? 0, 'admin' => ($u[13] ?? 0) !== 0];
        }
        return $users;
    }

    /**
     * @internal
     * @return list<array<int,int|string>> per user: isc_spb_sec_* => value, in the server's order
     */
    public function rawUsers(int $action): array
    {
        $this->start($action);
        $b = implode('', iterator_to_array($this->read(self::INFO_USERS, null), false));
        $users = [];
        for ($p = 0, $n = \strlen($b); $p < $n;) {
            $tag = \ord($b[$p++]);
            if ($tag === 5 || $tag === 6 || $tag === 13) { // user id, group id, admin
                $v = unpack('V', $b, $p)[1];
                $p += 4;
            } else {
                $len = unpack('v', $b, $p)[1];
                $v = substr($b, $p + 2, $len);
                $p += 2 + $len;
            }
            if ($tag === 7) { // the name comes first
                $users[] = [];
            }
            $users[\count($users) - 1][$tag] = $v;
        }
        return $users;
    }

    public function addUser(string $user, #[\SensitiveParameter] string $password, ?string $first = null, ?string $middle = null, ?string $last = null, ?bool $admin = null): void
    {
        $this->run(self::ACTION_ADD_USER, self::userArguments($user, $password, $first, $middle, $last, $admin));
    }

    /** What is null stays as it is. */
    public function modifyUser(string $user, #[\SensitiveParameter] ?string $password = null, ?string $first = null, ?string $middle = null, ?string $last = null, ?bool $admin = null): void
    {
        $this->run(self::ACTION_MODIFY_USER, self::userArguments($user, $password, $first, $middle, $last, $admin));
    }

    public function deleteUser(string $user): void
    {
        $this->run(self::ACTION_DELETE_USER, self::text(7, $user));
    }

    /** @internal */
    public static function userArguments(string $user, #[\SensitiveParameter] ?string $password, ?string $first, ?string $middle, ?string $last, ?bool $admin = null): string
    {
        $b = self::text(7, $user);
        foreach ([8 => $password, 10 => $first, 11 => $middle, 12 => $last] as $tag => $v) {
            if ($v !== null) {
                $b .= self::text($tag, $v);
            }
        }
        return $b . ($admin !== null ? self::int(13, (int) $admin) : '');
    }

    // ------------------------------------------------------------------ maintenance

    /** The text gstat prints. @param int $options STS_* constants */
    public function statistics(string $database, int $options = self::STS_HEADER): string
    {
        return $this->run(self::ACTION_STATISTICS, self::text(self::SPB_DBNAME, $database) . self::int(self::SPB_OPTIONS, $options));
    }

    /** Remove old record versions, like gfix -sweep. */
    public function sweep(string $database): void
    {
        $this->repair($database, self::RPR_SWEEP);
    }

    /** gfix -validate, -mend and the like. @param int $options RPR_* constants */
    public function repair(string $database, int $options): string
    {
        return $this->run(self::ACTION_REPAIR, self::text(self::SPB_DBNAME, $database) . self::int(self::SPB_OPTIONS, $options));
    }

    /** gfix -commit: commit a transaction in limbo (see Connection::limboTransactions()). */
    public function commitLimbo(string $database, int $id): void
    {
        $this->limbo($database, 15, 49, $id); // isc_spb_rpr_commit_trans(_64)
    }

    /** gfix -rollback: roll back a transaction in limbo. */
    public function rollbackLimbo(string $database, int $id): void
    {
        $this->limbo($database, 34, 50, $id); // isc_spb_rpr_rollback_trans(_64)
    }

    /**
     * gfix -two_phase: finish a transaction in limbo the way the other parts of its two-phase commit went;
     * the server reads the description stored with it to find them. Commits when every part is in limbo.
     */
    public function recoverLimbo(string $database, int $id): void
    {
        $this->limbo($database, 17, 51, $id); // isc_spb_rpr_recover_two_phase(_64)
    }

    private function limbo(string $database, int $tag, int $tag64, int $id): void
    {
        $this->run(self::ACTION_REPAIR, self::text(self::SPB_DBNAME, $database)
            . ($id > 0x7FFFFFFF ? \chr($tag64) . pack('P', $id) : self::int($tag, $id)));
    }

    /** Check a database while others use it; returns the report. */
    public function validateOnline(string $database): string
    {
        return $this->run(self::ACTION_VALIDATE, self::text(self::SPB_DBNAME, $database));
    }

    /**
     * Shut a database down, throwing the other connections out after $seconds.
     *
     * @param int $mode MODE_FULL: nobody can connect; MODE_SINGLE: one administrator; MODE_MULTI: administrators
     */
    public function shutdown(string $database, int $mode = self::MODE_FULL, int $seconds = 0): void
    {
        $this->properties($database, \chr(44) . \chr($mode) . self::int(41, $seconds));
    }

    public function online(string $database, int $mode = self::MODE_NORMAL): void
    {
        $this->properties($database, \chr(45) . \chr($mode));
    }

    /** Transactions between automatic sweeps; 0 switches them off. */
    public function setSweepInterval(string $database, int $transactions): void
    {
        $this->properties($database, self::int(6, $transactions));
    }

    /** Page cache of the database; 0: the server's default. */
    public function setPageBuffers(string $database, int $pages): void
    {
        $this->properties($database, self::int(5, $pages));
    }

    public function setForcedWrites(string $database, bool $on): void
    {
        $this->properties($database, \chr(12) . \chr($on ? 38 : 37));
    }

    public function setReadOnly(string $database, bool $on): void
    {
        $this->properties($database, \chr(13) . \chr($on ? 39 : 40));
    }

    private function properties(string $database, string $arguments): void
    {
        $this->run(self::ACTION_PROPERTIES, self::text(self::SPB_DBNAME, $database) . $arguments);
    }

    // ------------------------------------------------------------------ information

    /** firebird.log of the server. */
    public function log(?callable $onOutput = null): string
    {
        return $this->run(self::ACTION_LOG, '', $onOutput);
    }

    public function serverVersion(): string
    {
        return $this->infoText(self::INFO_SERVER_VERSION);
    }

    public function implementation(): string
    {
        return $this->infoText(self::INFO_IMPLEMENTATION);
    }

    public function securityDatabase(): string
    {
        return $this->infoText(self::INFO_SECURITY_DATABASE);
    }

    /** @internal */
    public function infoText(int $item): string
    {
        $r = $this->query(\chr($item));
        if (\strlen($r) < 3 || \ord($r[0]) !== $item) {
            throw new FirebirdException("The server gave no answer to service item $item");
        }
        return substr($r, 3, unpack('v', $r, 1)[1]);
    }

    /**
     * How many connections and databases are open, and which databases.
     *
     * @return array{attachments:int,databases:int,names:list<string>}
     */
    public function databases(): array
    {
        $out = ['attachments' => 0, 'databases' => 0, 'names' => []];
        $r = $this->query(\chr(self::INFO_DATABASES));
        for ($p = 1, $n = \strlen($r); $p < $n;) {
            $tag = \ord($r[$p++]);
            if ($tag === 5 || $tag === 6) {
                $out[$tag === 5 ? 'attachments' : 'databases'] = unpack('V', $r, $p)[1];
                $p += 4;
            } elseif ($tag === self::SPB_DBNAME) {
                $len = unpack('v', $r, $p)[1];
                $out['names'][] = substr($r, $p + 2, $len);
                $p += 2 + $len;
            } else {
                break; // isc_info_flag_end
            }
        }
        return $out;
    }
}
