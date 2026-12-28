<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * A PDO-style connection on top of the pure PHP protocol code, modelled on pdo_firebird.
 *
 * It extends \PDO, so it passes `instanceof \PDO` and PDO type hints, but nothing of
 * PDO's own C code is used: every method is implemented here.
 *
 *     $db = new FirebirdPure\PDO('firebird:dbname=localhost:/data/app.fdb;charset=UTF8', 'SYSDBA', 'masterkey');
 */
class PDO extends \PDO
{
    public const VERSION = '0.9.0';

    // The attributes and values of Pdo\Firebird, with the same numbers
    public const ATTR_DATE_FORMAT = 1000;
    public const ATTR_TIME_FORMAT = 1001;
    public const ATTR_TIMESTAMP_FORMAT = 1002;
    public const TRANSACTION_ISOLATION_LEVEL = 1003;
    public const READ_COMMITTED = 1004;
    public const REPEATABLE_READ = 1005;
    public const SERIALIZABLE = 1006;
    public const WRITABLE_TRANSACTION = 1007;
    /**
     * What a transaction does on a lock conflict: -1 waits (the default), 0 fails at once (NO WAIT),
     * 1 to 32767 waits that many seconds (LOCK TIMEOUT). The number is the one php/php-src#26359 gives
     * Pdo\Firebird::LOCK_TIMEOUT; that pull request was not merged when this was written.
     */
    public const LOCK_TIMEOUT = 1008;

    private ?Connection $conn = null;
    /** Current transaction handle, 0 when none is active */
    private int $tr = 0;
    /** Whether the connection comes from Pool (ATTR_PERSISTENT) */
    private bool $persistent = false;
    private bool $manualTx = false;
    private bool $autoCommit = true;
    private int $errMode = \PDO::ERRMODE_EXCEPTION;
    private int $case = \PDO::CASE_NATURAL;
    private int $defaultFetchMode = \PDO::FETCH_BOTH;
    private bool $stringify = false;
    private int $oracleNulls = \PDO::NULL_NATURAL;
    private bool $fetchTableNames = false;
    private int $isolation = self::REPEATABLE_READ;
    private bool $writable = true;
    private int $lockTimeout = -1;
    private ?string $dateFormat = null;
    private ?string $timeFormat = null;
    private ?string $timestampFormat = null;
    /** @var array{0:string,1:?int,2:?string} */
    private array $error = ['00000', null, null];
    /** @var array{0:class-string,1:array}|null */
    private ?array $statementClass = null;

    /**
     * The factory of PHP 8.4. \PDO::connect() itself would hand a "firebird:" DSN to pdo_firebird and return its
     * Pdo\Firebird; this one returns an object of this class (or of the subclass it is called on).
     */
    public static function connect(string $dsn, ?string $username = null, #[\SensitiveParameter] ?string $password = null, ?array $options = null): static
    {
        return new static($dsn, $username, $password, $options);
    }

    /**
     * @param string     $dsn      "firebird:dbname=host/port:path;charset=UTF8;role=NAME"
     * @param array|null $options  PDO attributes; also "wireCrypt", "timeout", "cryptPlugin", "authPlugin" by name
     */
    public function __construct(string $dsn, ?string $username = null, #[\SensitiveParameter] ?string $password = null, ?array $options = null)
    {
        $options ??= [];
        try {
            $parts = Dsn::parsePdo($dsn);
        } catch (\InvalidArgumentException $e) {
            throw new PDOException('could not find driver', 'HY000', 0);
        }
        if (!isset($parts['dbname']) || $parts['dbname'] === '') {
            throw new PDOException('SQLSTATE[HY000]: the DSN has no dbname', 'HY000', 0);
        }
        $target = Dsn::parseDatabase($parts['dbname']);
        $connOptions = $target + [
            'user' => $username ?? ($parts['user'] ?? ''),
            'password' => $password ?? ($parts['password'] ?? ''),
            'charset' => $parts['charset'] ?? 'NONE',
            'role' => $parts['role'] ?? '',
        ];
        foreach (['wireCrypt', 'timeout', 'cryptPlugin', 'authPlugin', 'timeZone', 'wireCompression', 'inlineBlobSize', 'maxProtocol', 'statementTimeout', 'idleTimeout', 'cryptKey', 'searchPath'] as $k) {
            if (\array_key_exists($k, $options)) {
                $connOptions[$k] = $options[$k];
                unset($options[$k]);
            }
        }
        if (isset($options[\PDO::ATTR_TIMEOUT])) {
            $connOptions['timeout'] = (float) $options[\PDO::ATTR_TIMEOUT];
        }
        if (isset($options[\PDO::ATTR_ERRMODE])) {
            $this->errMode = (int) $options[\PDO::ATTR_ERRMODE];
        }
        $level = $options[self::TRANSACTION_ISOLATION_LEVEL] ?? self::REPEATABLE_READ;
        if (!\in_array($level, [self::READ_COMMITTED, self::REPEATABLE_READ, self::SERIALIZABLE], true)) {
            throw new \ValueError('Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL must be a valid transaction isolation level '
                . '(Pdo\Firebird::READ_COMMITTED, Pdo\Firebird::REPEATABLE_READ, or Pdo\Firebird::SERIALIZABLE)');
        }
        if (\array_key_exists(self::LOCK_TIMEOUT, $options)) {
            $this->lockTimeout = self::lockTimeout($options[self::LOCK_TIMEOUT]);
        }
        $persistent = $options[\PDO::ATTR_PERSISTENT] ?? false;
        try {
            // as in PDO, a string that is not a number names a separate set of persistent connections;
            // any other value is read as an integer
            $id = \is_string($persistent) && $persistent !== '' && !is_numeric($persistent) ? $persistent : '';
            if ($id !== '' || (\is_scalar($persistent) || \is_array($persistent) ? (int) $persistent : 0) !== 0) {
                $this->conn = Pool::get('pdo', $connOptions + ['persistent id' => $id], static fn (): Connection => new Connection($connOptions));
                $this->persistent = true;
            } else {
                $this->conn = new Connection($connOptions);
            }
        } catch (FirebirdException $e) {
            // like PDO, the constructor always throws
            throw PDOException::fromFirebird($e);
        }
        foreach ($options as $attr => $value) {
            if (\is_int($attr) && $attr !== \PDO::ATTR_TIMEOUT && $attr !== \PDO::ATTR_PERSISTENT) {
                $this->setAttribute($attr, $value);
            }
        }
    }

    /** A persistent connection stays open: what this object left open is rolled back, as PDO does. */
    public function __destruct()
    {
        if ($this->persistent && $this->tr !== 0 && $this->conn !== null && $this->conn->isOpen()) {
            $tr = $this->tr;
            $this->tr = 0;
            try {
                $this->conn->rollback($tr);
            } catch (\Throwable $e) {
            }
        }
    }

    /** The low-level connection, for what PDO has no method for. */
    public function getConnection(): Connection
    {
        if ($this->conn === null) {
            throw new PDOException('SQLSTATE[08003]: the connection is closed', '08003', 0);
        }
        return $this->conn;
    }

    /** The same as Pdo\Firebird::getApiVersion(); there is no client library here, so this is the protocol version times 10. */
    public static function getApiVersion(): int
    {
        return 40;
    }

    // ------------------------------------------------------------------ transactions

    /**
     * The transaction statements run in; started when needed.
     *
     * @internal
     */
    public function tr(): int
    {
        if ($this->tr === 0) {
            $this->tr = $this->getConnection()->startTransaction($this->tpb(!$this->manualTx));
        }
        return $this->tr;
    }

    private function tpb(bool $forAutoCommit): string
    {
        $tpb = \chr(Connection::TPB_VERSION3) . \chr($this->writable ? Connection::TPB_WRITE : Connection::TPB_READ);
        if ($forAutoCommit || $this->isolation === self::READ_COMMITTED) {
            $tpb .= \chr(Connection::TPB_READ_COMMITTED) . \chr(Connection::TPB_REC_VERSION);
        } else {
            $tpb .= \chr($this->isolation === self::SERIALIZABLE ? Connection::TPB_CONSISTENCY : Connection::TPB_CONCURRENCY);
        }
        // lock resolution, as in php/php-src#26359; the server refuses a lock timeout together with NO WAIT
        if ($this->lockTimeout === 0) {
            return $tpb . \chr(Connection::TPB_NOWAIT);
        }
        $tpb .= \chr(Connection::TPB_WAIT);
        if ($this->lockTimeout > 0) {
            $tpb .= \chr(Connection::TPB_LOCK_TIMEOUT) . \chr(4) . pack('V', $this->lockTimeout);
        }
        return $tpb;
    }

    /** Checks a value of LOCK_TIMEOUT: an integer as PDO's own integer attributes take it, from -1 to 32767. */
    private static function lockTimeout(mixed $value): int
    {
        if (\is_bool($value)) {
            $value = (int) $value;
        } elseif (\is_string($value) && is_numeric($value) && (string) (int) $value === trim($value)) {
            $value = (int) $value;
        }
        if (!\is_int($value)) {
            throw new \TypeError('Attribute value must be of type int for selected attribute, ' . get_debug_type($value) . ' given');
        }
        if ($value < -1 || $value > 32767) {
            throw new \ValueError('Pdo\Firebird::LOCK_TIMEOUT must be -1 (wait), 0 (no wait) or between 1 and 32767 seconds');
        }
        return $value;
    }

    /**
     * Called after each statement execution: in auto-commit mode the work is committed,
     * keeping the transaction (and open cursors) alive, as pdo_firebird does.
     *
     * @internal
     */
    public function afterExecute(): void
    {
        if ($this->autoCommit && !$this->manualTx && $this->tr !== 0) {
            $this->conn->commitRetaining($this->tr);
        }
    }

    public function beginTransaction(): bool
    {
        if ($this->manualTx) {
            throw PDOException::plain('There is already an active transaction');
        }
        try {
            if ($this->tr !== 0) {
                $tr = $this->tr;
                $this->tr = 0;
                $this->getConnection()->commit($tr);
            }
            $this->manualTx = true;
            $this->tr = $this->getConnection()->startTransaction($this->tpb(false));
        } catch (FirebirdException $e) {
            $this->manualTx = false;
            return $this->raise($e);
        }
        return true;
    }

    public function commit(): bool
    {
        if (!$this->manualTx) {
            throw PDOException::plain('There is no active transaction');
        }
        return $this->end(true);
    }

    public function rollBack(): bool
    {
        if (!$this->manualTx) {
            throw PDOException::plain('There is no active transaction');
        }
        return $this->end(false);
    }

    private function end(bool $commit): bool
    {
        $tr = $this->tr;
        $this->tr = 0;
        $this->manualTx = false;
        try {
            if ($tr !== 0) {
                $commit ? $this->getConnection()->commit($tr) : $this->getConnection()->rollback($tr);
            }
        } catch (FirebirdException $e) {
            return $this->raise($e);
        }
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->manualTx;
    }

    // ------------------------------------------------------------------ statements

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->error = ['00000', null, null];
        try {
            [$sql, $names] = Dsn::rewriteNamed($query);
            $conn = $this->getConnection();
            $scroll = ($options[\PDO::ATTR_CURSOR] ?? \PDO::CURSOR_FWDONLY) === \PDO::CURSOR_SCROLL;
            if ($scroll && $conn->protocol < 18) {
                throw new FirebirdException('Scrollable cursors over the network need Firebird 5 or later', [335544378], -901, '0A000');
            }
            $st = $conn->prepare($this->tr(), $sql);
            $st->scrollable = $scroll;
        } catch (FirebirdException $e) {
            return $this->raise($e);
        }
        [$class, $args] = \array_key_exists(\PDO::ATTR_STATEMENT_CLASS, $options)
            ? self::statementClass($options[\PDO::ATTR_STATEMENT_CLASS]) ?? [PDOStatement::class, []]
            : $this->statementClass ?? [PDOStatement::class, []];
        $ref = new \ReflectionClass($class);
        /** @var PDOStatement $stmt */
        $stmt = $ref->newInstanceWithoutConstructor();
        $stmt->init($this, $st, $query, $names);
        $ctor = $ref->getConstructor();
        if ($ctor !== null && $ctor->getDeclaringClass()->getName() !== PDOStatement::class) {
            $ctor->invokeArgs($stmt, $args ?? []);
        }
        return $stmt;
    }

    /**
     * Checks a value of PDO::ATTR_STATEMENT_CLASS as PDO does, with the same messages.
     * [\PDOStatement::class] or [PDOStatement::class] means the default class (returns null).
     *
     * @return array{0:class-string<PDOStatement>,1:?array}|null
     */
    private static function statementClass(mixed $value): ?array
    {
        // PHP 8.5 and later put the method and argument in front of the messages
        $arg = PHP_VERSION_ID >= 80500 ? 'PDO::setAttribute(): Argument #2 ($value) ' : '';
        $what = $arg . 'PDO::ATTR_STATEMENT_CLASS ';
        if (!\is_array($value)) {
            throw new \TypeError($what . 'value must be of type array, ' . get_debug_type($value) . ' given');
        }
        $class = $value[0] ?? null;
        if (!\is_string($class) || !class_exists($class)) {
            throw new \TypeError($what . 'class must be a valid class');
        }
        $class = ltrim($class, '\\');
        if (strcasecmp($class, \PDOStatement::class) === 0 || strcasecmp($class, PDOStatement::class) === 0) {
            return null;
        }
        if (!is_subclass_of($class, PDOStatement::class)) {
            // a class written for PDO's own drivers extends \PDOStatement; here it has to extend this library's
            throw new \TypeError($what . 'class must be derived from ' . PDOStatement::class);
        }
        $ctor = (new \ReflectionClass($class))->getConstructor();
        if ($ctor !== null && $ctor->isPublic()) {
            throw new \TypeError($arg . 'User-supplied statement class cannot have a public constructor');
        }
        $args = $value[1] ?? null;
        if ($args !== null && !\is_array($args)) {
            throw new \TypeError($what . 'constructor_args must be of type ?array, ' . get_debug_type($args) . ' given');
        }
        return [$class, $args];
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $stmt = $this->prepare($query);
        if ($stmt === false) {
            return false;
        }
        if ($fetchMode !== null) {
            $stmt->setFetchMode($fetchMode, ...$fetchModeArgs);
        }
        try {
            if (!$stmt->execute()) {
                $this->error = $stmt->errorInfo();
                return false;
            }
        } catch (\PDOException $e) {
            $this->error = $stmt->errorInfo();
            throw $e;
        }
        return $stmt;
    }

    public function exec(string $statement): int|false
    {
        $this->error = ['00000', null, null];
        try {
            $conn = $this->getConnection();
            $tr = $this->tr();
            $st = $conn->prepare($tr, $statement);
            try {
                $isDml = \in_array($st->type, [Statement::TYPE_INSERT, Statement::TYPE_UPDATE, Statement::TYPE_DELETE, Statement::TYPE_EXEC_PROCEDURE], true);
                $st->execute($tr, [], $isDml);
                $count = $isDml ? $st->affectedRows() : 0;
            } finally {
                $st->free();
            }
            $this->afterExecute();
            return $count;
        } catch (FirebirdException $e) {
            return $this->raise($e);
        }
    }

    public function lastInsertId(?string $name = null): string|false
    {
        // pdo_firebird has no lastInsertId() either; use INSERT ... RETURNING
        $this->error = ['IM001', null, null];
        if ($this->errMode === \PDO::ERRMODE_EXCEPTION) {
            throw new PDOException('SQLSTATE[IM001]: Driver does not support this function: driver does not support lastInsertId()', 'IM001', 0);
        }
        if ($this->errMode === \PDO::ERRMODE_WARNING) {
            trigger_error('PDO::lastInsertId(): SQLSTATE[IM001]: Driver does not support this function: driver does not support lastInsertId()', E_USER_WARNING);
        }
        return false;
    }

    public function quote(string $string, int $type = \PDO::PARAM_STR): string|false
    {
        return "'" . str_replace("'", "''", $string) . "'";
    }

    // ------------------------------------------------------------------ errors

    public function errorCode(): ?string
    {
        return $this->error[0] === '' ? null : $this->error[0];
    }

    public function errorInfo(): array
    {
        return $this->error;
    }

    /**
     * Record an error and report it the way the error mode asks for.
     *
     * @internal
     * @return false
     */
    public function raise(FirebirdException $e, ?PDOStatement $stmt = null): bool
    {
        $ex = PDOException::fromFirebird($e);
        $this->error = $ex->errorInfo;
        if ($stmt !== null) {
            $stmt->setError($ex->errorInfo);
        }
        if ($this->errMode === \PDO::ERRMODE_EXCEPTION) {
            throw $ex;
        }
        if ($this->errMode === \PDO::ERRMODE_WARNING) {
            trigger_error($ex->getMessage(), E_USER_WARNING);
        }
        return false;
    }

    // ------------------------------------------------------------------ attributes

    public function setAttribute(int $attribute, mixed $value): bool
    {
        switch ($attribute) {
            case \PDO::ATTR_ERRMODE:
                if (!\in_array($value, [\PDO::ERRMODE_SILENT, \PDO::ERRMODE_WARNING, \PDO::ERRMODE_EXCEPTION], true)) {
                    throw new \ValueError('Error mode must be one of the PDO::ERRMODE_* constants');
                }
                $this->errMode = $value;
                return true;
            case \PDO::ATTR_CASE:
                $this->case = (int) $value;
                return true;
            case \PDO::ATTR_DEFAULT_FETCH_MODE:
                $this->defaultFetchMode = (int) $value;
                return true;
            case \PDO::ATTR_STRINGIFY_FETCHES:
                $this->stringify = (bool) $value;
                return true;
            case \PDO::ATTR_ORACLE_NULLS:
                $this->oracleNulls = (int) $value;
                return true;
            case \PDO::ATTR_FETCH_TABLE_NAMES:
                $this->fetchTableNames = (bool) $value;
                return true;
            case \PDO::ATTR_STATEMENT_CLASS:
                $this->statementClass = self::statementClass($value);
                return true;
            case \PDO::ATTR_AUTOCOMMIT:
                $value = (bool) $value;
                if ($this->manualTx) {
                    throw PDOException::plain('Cannot change autocommit mode while a transaction is already open');
                }
                if ($value !== $this->autoCommit) {
                    try {
                        if ($this->tr !== 0) {
                            // leaving either mode ends the current transaction
                            $tr = $this->tr;
                            $this->tr = 0;
                            $this->autoCommit ? $this->conn->commit($tr) : $this->conn->rollback($tr);
                        }
                    } catch (FirebirdException $e) {
                        return $this->raise($e);
                    }
                    $this->autoCommit = $value;
                }
                return true;
            case self::ATTR_DATE_FORMAT:
                $this->dateFormat = $value === null ? null : (string) $value;
                return true;
            case self::ATTR_TIME_FORMAT:
                $this->timeFormat = $value === null ? null : (string) $value;
                return true;
            case self::ATTR_TIMESTAMP_FORMAT:
                $this->timestampFormat = $value === null ? null : (string) $value;
                return true;
            case self::TRANSACTION_ISOLATION_LEVEL:
                if (!\in_array($value, [self::READ_COMMITTED, self::REPEATABLE_READ, self::SERIALIZABLE], true)) {
                    throw new \ValueError('Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL must be a valid transaction isolation level '
                        . '(Pdo\Firebird::READ_COMMITTED, Pdo\Firebird::REPEATABLE_READ, or Pdo\Firebird::SERIALIZABLE)');
                }
                $this->isolation = $value;
                return true;
            case self::WRITABLE_TRANSACTION:
                $value = (bool) $value;
                if ($value !== $this->writable) {
                    if ($this->manualTx) {
                        throw PDOException::plain('Cannot change access mode while a transaction is already open');
                    }
                    try {
                        if ($this->tr !== 0) {
                            $tr = $this->tr;
                            $this->tr = 0;
                            $this->conn->commit($tr);
                        }
                    } catch (FirebirdException $e) {
                        return $this->raise($e);
                    }
                    $this->writable = $value;
                }
                return true;
            case self::LOCK_TIMEOUT:
                $value = self::lockTimeout($value);
                if ($this->manualTx) {
                    throw PDOException::plain('Cannot change lock timeout while a transaction is already open');
                }
                if ($value !== $this->lockTimeout) {
                    try {
                        if ($this->tr !== 0) {
                            // as for WRITABLE_TRANSACTION: the next statement starts a transaction with the new setting
                            $tr = $this->tr;
                            $this->tr = 0;
                            $this->conn->commit($tr);
                        }
                    } catch (FirebirdException $e) {
                        return $this->raise($e);
                    }
                    $this->lockTimeout = $value;
                }
                return true;
        }
        return false;
    }

    public function getAttribute(int $attribute): mixed
    {
        switch ($attribute) {
            case \PDO::ATTR_DRIVER_NAME:
                return 'firebird';
            case \PDO::ATTR_ERRMODE:
                return $this->errMode;
            case \PDO::ATTR_CASE:
                return $this->case;
            case \PDO::ATTR_DEFAULT_FETCH_MODE:
                return $this->defaultFetchMode;
            case \PDO::ATTR_STRINGIFY_FETCHES:
                return $this->stringify;
            case \PDO::ATTR_ORACLE_NULLS:
                return $this->oracleNulls;
            case \PDO::ATTR_FETCH_TABLE_NAMES:
                return $this->fetchTableNames;
            case \PDO::ATTR_AUTOCOMMIT:
                return $this->autoCommit;
            case \PDO::ATTR_PERSISTENT:
                return $this->persistent;
            case \PDO::ATTR_STATEMENT_CLASS:
                return $this->statementClass === null ? [PDOStatement::class]
                    : ($this->statementClass[1] === null ? [$this->statementClass[0]] : $this->statementClass);
            case \PDO::ATTR_CONNECTION_STATUS:
                return $this->conn !== null && $this->conn->isOpen() && $this->conn->ping();
            case \PDO::ATTR_CLIENT_VERSION:
                return 'firebird-pure ' . self::VERSION . ' (wire protocol ' . $this->getConnection()->protocol . ')';
            case \PDO::ATTR_SERVER_VERSION:
            case \PDO::ATTR_SERVER_INFO:
                return $this->getConnection()->serverVersion();
            case self::ATTR_DATE_FORMAT:
                return $this->dateFormat ?? '%Y-%m-%d';
            case self::ATTR_TIME_FORMAT:
                return $this->timeFormat ?? '%H:%M:%S';
            case self::ATTR_TIMESTAMP_FORMAT:
                return $this->timestampFormat ?? '%Y-%m-%d %H:%M:%S';
            case self::TRANSACTION_ISOLATION_LEVEL:
                return $this->isolation;
            case self::WRITABLE_TRANSACTION:
                return $this->writable;
            case self::LOCK_TIMEOUT:
                return $this->lockTimeout;
        }
        $this->error = ['IM001', null, null];
        if ($this->errMode === \PDO::ERRMODE_EXCEPTION) {
            throw new PDOException('SQLSTATE[IM001]: Driver does not support this function: driver does not support that attribute', 'IM001', 0);
        }
        return false;
    }

    /**
     * What a statement needs to know about the connection's settings.
     *
     * @internal
     * @return array{case:int,fetchMode:int,stringify:bool,nulls:int,tableNames:bool,date:?string,time:?string,timestamp:?string}
     */
    public function fetchSettings(): array
    {
        return [
            'case' => $this->case,
            'fetchMode' => $this->defaultFetchMode,
            'stringify' => $this->stringify,
            'nulls' => $this->oracleNulls,
            'tableNames' => $this->fetchTableNames,
            'date' => $this->dateFormat === null ? null : Dsn::strftimeToDate($this->dateFormat),
            'time' => $this->timeFormat === null ? null : Dsn::strftimeToDate($this->timeFormat),
            'timestamp' => $this->timestampFormat === null ? null : Dsn::strftimeToDate($this->timestampFormat),
        ];
    }
}
