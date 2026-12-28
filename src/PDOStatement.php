<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * The statement class of FirebirdPure\PDO. It extends \PDOStatement for type
 * compatibility; all methods are implemented here.
 *
 * Column values follow pdo_firebird: integers as int, NUMERIC/DECIMAL with decimals and
 * FLOAT/DOUBLE as string, BOOLEAN as bool, dates and times as formatted strings, BLOBs
 * as strings.
 */
class PDOStatement extends \PDOStatement
{
    private PDO $pdo;
    private Statement $st;
    /** @var array<string,int[]> */
    private array $names = [];
    /** @var array<int,array{0:mixed,1:int}> position => [value or reference, PDO::PARAM_*] */
    private array $bound = [];
    /** @var array<int|string,array{0:mixed,1:int}> */
    private array $boundColumns = [];
    private ?int $fetchMode = null;
    private array $fetchArgs = [];
    /** @var array{0:string,1:?int,2:?string} */
    private array $error = ['00000', null, null];
    private bool $executed = false;
    private int $rowCount = 0;
    private bool $cursor = false;
    /** @var string[]|null column names as returned to the caller */
    private ?array $colNames = null;
    /** @var array<int,string> column index => 'f' float, 'd' date, 't' time, 's' timestamp, 'i' int/bool to stringify */
    private array $convert = [];
    private ?array $settings = null;
    /** the one object fetch(PDO::FETCH_LAZY) refills */
    private ?PDORow $lazyRow = null;

    /**
     * Statements are made by PDO::prepare() and PDO::query(). The constructor is private so that a
     * class given in PDO::ATTR_STATEMENT_CLASS can declare its own, non-public, one, as PDO requires.
     */
    private function __construct()
    {
    }

    /** @internal */
    public function init(PDO $pdo, Statement $st, string $query, array $names): void
    {
        $this->pdo = $pdo;
        $this->st = $st;
        $this->names = $names;
        $this->queryString = $query;
    }

    /** The low-level statement. */
    public function getStatement(): Statement
    {
        return $this->st;
    }

    /** @internal */
    public function setError(array $info): void
    {
        $this->error = $info;
    }

    // ------------------------------------------------------------------ parameters

    /** @return int[] 0-based positions */
    private function positions(string|int $param): array
    {
        if (\is_int($param)) {
            if ($param < 1) {
                throw new \ValueError('PDOStatement::bindValue(): Argument #1 ($param) must be greater than or equal to 1');
            }
            return [$param - 1];
        }
        $name = ltrim($param, ':');
        if (!isset($this->names[$name])) {
            $this->error = ['HY093', null, null];
            throw new PDOException('SQLSTATE[HY093]: Invalid parameter number: parameter was not defined', 'HY093', 0);
        }
        return $this->names[$name];
    }

    public function bindValue(string|int $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        foreach ($this->positions($param) as $pos) {
            $this->bound[$pos] = [$value, $type];
        }
        return true;
    }

    public function bindParam(string|int $param, mixed &$var, int $type = \PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        foreach ($this->positions($param) as $pos) {
            $this->bound[$pos] = [&$var, $type];
        }
        return true;
    }

    public function bindColumn(string|int $column, mixed &$var, int $type = \PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        $this->boundColumns[$column] = [&$var, $type];
        return true;
    }

    private static function cast(mixed $value, int $type): mixed
    {
        if ($value === null) {
            return null;
        }
        switch ($type & ~\PDO::PARAM_INPUT_OUTPUT) {
            case \PDO::PARAM_NULL:
                return null;
            case \PDO::PARAM_BOOL:
                return \is_bool($value) ? $value : (\is_string($value) && !is_numeric($value) ? $value : (bool) $value);
            case \PDO::PARAM_INT:
                return \is_int($value) || \is_bool($value) ? $value : (\is_string($value) && preg_match('/^\s*-?\d{1,18}\s*$/', $value) ? (int) $value : $value);
            case \PDO::PARAM_LOB:
                return \is_resource($value) ? stream_get_contents($value) : $value;
        }
        return $value;
    }

    public function execute(?array $params = null): bool
    {
        $this->error = ['00000', null, null];
        $values = [];
        $count = \count($this->st->params);
        if ($params !== null) {
            foreach ($params as $key => $value) {
                if (\is_int($key)) {
                    $values[$key] = $value;
                } else {
                    $name = ltrim($key, ':');
                    if (!isset($this->names[$name])) {
                        $this->error = ['HY093', null, null];
                        throw new PDOException('SQLSTATE[HY093]: Invalid parameter number: parameter was not defined', 'HY093', 0);
                    }
                    foreach ($this->names[$name] as $pos) {
                        $values[$pos] = $value;
                    }
                }
            }
        } else {
            foreach ($this->bound as $pos => $b) {
                $values[$pos] = $b[1] === \PDO::PARAM_STR ? $b[0] : self::cast($b[0], $b[1]);
            }
        }
        if ($count > 1) {
            ksort($values);
        }
        try {
            $st = $this->st;
            $type = $st->type;
            // as pdo_firebird: EXECUTE BLOCK and DML with RETURNING (TYPE_EXEC_PROCEDURE) count the rows they changed
            $wantCount = $type === Statement::TYPE_INSERT || $type === Statement::TYPE_UPDATE || $type === Statement::TYPE_DELETE
                || $type === Statement::TYPE_EXEC_PROCEDURE;
            $st->execute($this->pdo->tr(), $values, $wantCount);
            $this->rowCount = $wantCount ? $st->affectedRows() : 0;
            // as pdo_firebird: for a cursor (SELECT, and on Firebird 5 and later DML with RETURNING that can return
            // several rows), rowCount() is the number of rows fetched so far
            $this->cursor = $type === Statement::TYPE_SELECT || $type === Statement::TYPE_SELECT_FOR_UPD;
            $this->executed = true;
            $this->settings = null;
            $this->pdo->afterExecute();
        } catch (FirebirdException $e) {
            $this->executed = false;
            return $this->pdo->raise($e, $this);
        }
        return true;
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }

    public function columnCount(): int
    {
        return \count($this->st->columns);
    }

    // ------------------------------------------------------------------ fetch

    private function prepareFetch(): void
    {
        $s = $this->settings = $this->pdo->fetchSettings();
        $names = [];
        $convert = [];
        foreach ($this->st->columns as $i => $c) {
            $name = $c->alias !== '' ? $c->alias : $c->name;
            if ($s['tableNames'] && $c->relation !== '') {
                $name = $c->relation . '.' . $name;
            }
            if ($s['case'] === \PDO::CASE_LOWER) {
                $name = strtolower($name);
            } elseif ($s['case'] === \PDO::CASE_UPPER) {
                $name = strtoupper($name);
            }
            $names[] = $name;
            switch ($c->type) {
                case Column::SQL_FLOAT:
                    $convert[$i] = 'f';
                    break;
                case Column::SQL_DOUBLE:
                case Column::SQL_D_FLOAT:
                    $convert[$i] = 'F';
                    break;
                case Column::SQL_DATE:
                    if ($s['date'] !== null) {
                        $convert[$i] = 'd';
                    }
                    break;
                case Column::SQL_TIME:
                    if ($s['time'] !== null) {
                        $convert[$i] = 't';
                    }
                    break;
                case Column::SQL_TIMESTAMP:
                    if ($s['timestamp'] !== null) {
                        $convert[$i] = 's';
                    }
                    break;
                case Column::SQL_TIMESTAMP_TZ:
                case Column::SQL_TIMESTAMP_TZ_EX:
                    if ($s['timestamp'] !== null) {
                        $convert[$i] = 'S';
                    }
                    break;
                case Column::SQL_TIME_TZ:
                case Column::SQL_TIME_TZ_EX:
                    if ($s['time'] !== null) {
                        $convert[$i] = 'T';
                    }
                    break;
                case Column::SQL_SHORT:
                case Column::SQL_LONG:
                case Column::SQL_INT64:
                case Column::SQL_BOOLEAN:
                    if ($s['stringify'] && $c->scale === 0) {
                        $convert[$i] = 'i';
                    }
                    break;
                case Column::SQL_TEXT:
                case Column::SQL_VARYING:
                case Column::SQL_BLOB:
                    if ($s['nulls'] !== \PDO::NULL_NATURAL) {
                        $convert[$i] = 'n';
                    }
                    break;
            }
        }
        $this->colNames = $names;
        $this->convert = $convert;
    }

    /** One row as a list, converted to what pdo_firebird returns; null at the end. */
    private function row(int $orientation = \PDO::FETCH_ORI_NEXT, int $offset = 0): ?array
    {
        $st = $this->st;
        if ($orientation === \PDO::FETCH_ORI_NEXT || !$st->scrollable) {
            $row = $st->fetch(); // like pdo_firebird, a forward-only cursor ignores the orientation
        } else {
            $row = match ($orientation) {
                \PDO::FETCH_ORI_PRIOR => $st->fetchPrior(),
                \PDO::FETCH_ORI_FIRST => $st->fetchFirst(),
                \PDO::FETCH_ORI_LAST => $st->fetchLast(),
                \PDO::FETCH_ORI_ABS => $st->fetchAbsolute($offset),
                \PDO::FETCH_ORI_REL => $st->fetchRelative($offset),
                default => throw new \ValueError('PDOStatement::fetch(): Argument #2 ($cursorOrientation) must be one of the PDO::FETCH_ORI_* constants'),
            };
        }
        if ($row === null) {
            return null;
        }
        if ($this->cursor) {
            $this->rowCount++;
        }
        if ($this->convert) {
            $this->convertRow($row);
        }
        if ($this->lazyRow !== null) {
            // as in PDO, a row handed out by FETCH_LAZY shows the statement's current row
            PDORow::fill($this->lazyRow, $this->queryString, $this->colNames, $row);
        }
        return $row;
    }

    private function convertRow(array &$row): void
    {
        $s = $this->settings;
        foreach ($this->convert as $i => $how) {
            $v = $row[$i];
            if ($v === null) {
                continue;
            }
            switch ($how) {
                case 'F':
                    $row[$i] = sprintf('%.16H', $v);
                    break;
                case 'f':
                    $row[$i] = sprintf('%.8H', $v);
                    break;
                case 'd':
                    $row[$i] = date_create_immutable($v)->format($s['date']);
                    break;
                case 't':
                    $row[$i] = date_create_immutable('1970-01-01 ' . $v)->format($s['time']);
                    break;
                case 's':
                    $row[$i] = date_create_immutable($v)->format($s['timestamp']);
                    break;
                case 'S': // "date time zone": the format applies to the date and time, the zone name follows
                    $row[$i] = date_create_immutable(substr($v, 0, 19))->format($s['timestamp']) . substr($v, 19);
                    break;
                case 'T':
                    $row[$i] = date_create_immutable('1970-01-01 ' . substr($v, 0, 8))->format($s['time']) . substr($v, 8);
                    break;
                case 'i':
                    $row[$i] = \is_bool($v) ? ($v ? '1' : '0') : (string) $v;
                    break;
                case 'n':
                    if ($v === '' && $s['nulls'] === \PDO::NULL_EMPTY_STRING) {
                        $row[$i] = null;
                    }
                    break;
            }
        }
        if ($s['nulls'] === \PDO::NULL_TO_STRING) {
            foreach ($row as $i => $v) {
                if ($v === null) {
                    $row[$i] = '';
                }
            }
        }
    }

    /** @return true */
    #[\ReturnTypeWillChange]
    public function setFetchMode(int $mode, mixed ...$args)
    {
        $this->fetchMode = $mode;
        $this->fetchArgs = $args;
        return true;
    }

    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!$this->executed) {
            return false;
        }
        if ($this->settings === null) {
            $this->prepareFetch();
        }
        try {
            $row = $this->row($cursorOrientation, $cursorOffset);
        } catch (FirebirdException $e) {
            return $this->pdo->raise($e, $this);
        }
        if ($row === null) {
            return false;
        }
        $args = $this->fetchArgs;
        if ($mode === \PDO::FETCH_DEFAULT) {
            $mode = $this->fetchMode ?? $this->settings['fetchMode'];
        } else {
            $args = [];
        }
        // PHP 8.5 and later refuse these flags with other modes; 8.4 and older ignore them
        if (PHP_VERSION_ID >= 80500 && $mode & (\PDO::FETCH_CLASSTYPE | \PDO::FETCH_PROPS_LATE | \PDO::FETCH_SERIALIZE)
            && ($mode & 0xFFFF) !== \PDO::FETCH_CLASS) {
            throw new \ValueError('PDOStatement::fetch(): Argument #1 ($mode) cannot use PDO::FETCH_CLASSTYPE, PDO::FETCH_PROPS_LATE, '
                . 'or PDO::FETCH_SERIALIZE fetch flags with a fetch mode other than PDO::FETCH_CLASS');
        }
        if ($this->boundColumns) {
            $this->assignBound($row);
        }
        return $this->shape($row, $mode, $args);
    }

    private function assignBound(array $row): void
    {
        foreach ($this->boundColumns as $col => &$b) {
            $i = \is_int($col) ? $col - 1 : array_search($col, $this->colNames, true);
            if ($i !== false && \array_key_exists($i, $row)) {
                $v = $row[$i];
                if ($v !== null) {
                    switch ($b[1]) {
                        case \PDO::PARAM_INT: $v = (int) $v; break;
                        case \PDO::PARAM_BOOL: $v = (bool) $v; break;
                        case \PDO::PARAM_STR: $v = \is_bool($v) ? ($v ? '1' : '0') : (string) $v; break;
                    }
                }
                $b[0] = $v;
            }
        }
    }

    private function shape(array $row, int $mode, array $args): mixed
    {
        $flags = $mode & (\PDO::FETCH_PROPS_LATE | \PDO::FETCH_CLASSTYPE | \PDO::FETCH_SERIALIZE | \PDO::FETCH_GROUP | \PDO::FETCH_UNIQUE);
        switch ($mode & ~$flags & 0xFFFF) {
            case \PDO::FETCH_ASSOC:
                return array_combine($this->colNames, $row);
            case \PDO::FETCH_NUM:
                return $row;
            case \PDO::FETCH_BOTH:
                $out = [];
                foreach ($row as $i => $v) {
                    $out[$this->colNames[$i]] = $v;
                    $out[$i] = $v;
                }
                return $out;
            case \PDO::FETCH_OBJ:
                return (object) array_combine($this->colNames, $row);
            case \PDO::FETCH_COLUMN:
                return $row[$args[0] ?? 0] ?? null;
            case \PDO::FETCH_BOUND:
                return true;
            case \PDO::FETCH_NAMED:
                $out = [];
                foreach ($row as $i => $v) {
                    $name = $this->colNames[$i];
                    if (\array_key_exists($name, $out)) {
                        if (!isset($seen[$name])) {
                            $out[$name] = [$out[$name]];
                            $seen[$name] = true;
                        }
                        $out[$name][] = $v;
                    } else {
                        $out[$name] = $v;
                    }
                }
                return $out;
            case \PDO::FETCH_KEY_PAIR:
                return [$row[0] => $row[1]];
            case \PDO::FETCH_INTO:
                $obj = $args[0] ?? null;
                if (!\is_object($obj)) {
                    throw new PDOException('SQLSTATE[HY000]: General error: No fetch-into object specified.', 'HY000', 0);
                }
                foreach ($row as $i => $v) {
                    $obj->{$this->colNames[$i]} = $v;
                }
                return $obj;
            case \PDO::FETCH_CLASS:
                if ($flags & \PDO::FETCH_CLASSTYPE) {
                    $class = (string) array_shift($row);
                    $names = \array_slice($this->colNames, 1);
                } else {
                    $class = $args[0] ?? 'stdClass';
                    $names = $this->colNames;
                }
                return $this->makeObject($class, $args[1] ?? [], array_combine($names, $row), (bool) ($flags & \PDO::FETCH_PROPS_LATE));
            case \PDO::FETCH_FUNC:
                return ($args[0])(...$row);
            case \PDO::FETCH_LAZY:
                return $this->lazyRow = PDORow::fill($this->lazyRow, $this->queryString, $this->colNames, $row);
        }
        throw new \ValueError('PDOStatement::fetch(): Argument #1 ($mode) must be a bitmask of PDO::FETCH_* constants this driver implements');
    }

    private function makeObject(string $class, ?array $ctorArgs, array $props, bool $propsLate): object
    {
        if ($class === 'stdClass') {
            return (object) $props;
        }
        $ref = new \ReflectionClass($class);
        $obj = $ref->newInstanceWithoutConstructor();
        $ctor = $ref->getConstructor();
        if ($propsLate && $ctor) {
            $ctor->invokeArgs($obj, $ctorArgs ?? []);
        }
        // like PDO, properties are set regardless of their visibility
        $set = \Closure::bind(static function (object $o, array $props): void {
            foreach ($props as $k => $v) {
                $o->$k = $v;
            }
        }, null, $class);
        $set($obj, $props);
        if (!$propsLate && $ctor) {
            $ctor->invokeArgs($obj, $ctorArgs ?? []);
        }
        return $obj;
    }

    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if (!$this->executed) {
            return [];
        }
        if ($this->settings === null) {
            $this->prepareFetch();
        }
        if ($mode === \PDO::FETCH_DEFAULT) {
            $mode = $this->fetchMode ?? $this->settings['fetchMode'];
            if (!$args) {
                $args = $this->fetchArgs;
            }
        }
        if (($mode & 0xFFFF) === \PDO::FETCH_LAZY) {
            throw new \ValueError(PHP_VERSION_ID >= 80500
                ? 'PDOStatement::fetchAll(): Argument #1 ($mode) PDO::FETCH_LAZY cannot be used with PDOStatement::fetchAll()'
                : 'PDOStatement::fetchAll(): Argument #1 ($mode) cannot be PDO::FETCH_LAZY in PDOStatement::fetchAll()');
        }
        try {
            $rows = $this->st->fetchAll();
        } catch (FirebirdException $e) {
            $this->pdo->raise($e, $this);
            return [];
        }
        if ($this->cursor) {
            $this->rowCount += \count($rows);
        }
        if ($this->convert) {
            foreach ($rows as &$row) {
                $this->convertRow($row);
            }
            unset($row);
        }
        $group = (bool) ($mode & \PDO::FETCH_GROUP);
        $unique = ($mode & \PDO::FETCH_UNIQUE) === \PDO::FETCH_UNIQUE;
        $base = $mode & ~(\PDO::FETCH_GROUP | \PDO::FETCH_UNIQUE);
        if (!$group && !$unique) {
            switch ($base) {
                case \PDO::FETCH_NUM:
                    return $rows;
                case \PDO::FETCH_ASSOC:
                    $names = $this->colNames;
                    foreach ($rows as $i => $row) {
                        $rows[$i] = array_combine($names, $row);
                    }
                    return $rows;
                case \PDO::FETCH_COLUMN:
                    return array_column($rows, $args[0] ?? 0);
                case \PDO::FETCH_KEY_PAIR:
                    return array_column($rows, 1, 0);
            }
            foreach ($rows as $i => $row) {
                $rows[$i] = $this->shape($row, $base, $args);
            }
            return $rows;
        }
        // the first column is the key
        $names = $this->colNames;
        $first = array_shift($this->colNames);
        $out = [];
        try {
            foreach ($rows as $row) {
                $key = array_shift($row);
                if (!\is_int($key)) {
                    $key = (string) $key; // as PDO: null and false become ''
                }
                $value = ($base & 0xFFFF) === \PDO::FETCH_COLUMN ? ($row[$args[0] ?? 0] ?? null) : $this->shape($row, $base, $args);
                if ($unique) {
                    $out[$key] = $value;
                } else {
                    $out[$key][] = $value;
                }
            }
        } finally {
            $this->colNames = $names;
        }
        return $out;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if (!$this->executed) {
            return false;
        }
        if ($this->settings === null) {
            $this->prepareFetch();
        }
        try {
            $row = $this->row();
        } catch (FirebirdException $e) {
            return $this->pdo->raise($e, $this);
        }
        if ($row === null) {
            return false;
        }
        if ($column < 0 || $column >= \count($row)) {
            throw new \ValueError('Invalid column index');
        }
        return $row[$column];
    }

    public function fetchObject(?string $class = 'stdClass', array $constructorArgs = []): object|false
    {
        if (!$this->executed) {
            return false;
        }
        if ($this->settings === null) {
            $this->prepareFetch();
        }
        try {
            $row = $this->row();
        } catch (FirebirdException $e) {
            return $this->pdo->raise($e, $this);
        }
        if ($row === null) {
            return false;
        }
        return $this->makeObject($class ?? 'stdClass', $constructorArgs, array_combine($this->colNames, $row), false);
    }

    public function getIterator(): \Iterator
    {
        return (function () {
            while (($row = $this->fetch()) !== false) {
                yield $row;
            }
        })();
    }

    public function closeCursor(): bool
    {
        $this->st->closeCursor();
        $this->executed = false;
        return true;
    }

    public function nextRowset(): bool
    {
        return false;
    }

    // ------------------------------------------------------------------ information

    public function getColumnMeta(int $column): array|false
    {
        $c = $this->st->columns[$column] ?? null;
        if ($c === null) {
            return false;
        }
        if ($this->settings === null) {
            $this->prepareFetch();
        }
        if ($c->scale < 0) {
            $pdoType = \PDO::PARAM_STR;
        } elseif (\in_array($c->type, [Column::SQL_SHORT, Column::SQL_LONG, Column::SQL_INT64], true)) {
            $pdoType = \PDO::PARAM_INT;
        } elseif ($c->type === Column::SQL_BOOLEAN) {
            $pdoType = \PDO::PARAM_BOOL;
        } else {
            $pdoType = \PDO::PARAM_STR;
        }
        $meta = [
            'pdo_type' => $pdoType,
            'native_type' => $c->typeName(),
            'name' => $this->colNames[$column],
            'len' => $c->length,
            'precision' => -$c->scale,
            'table' => $c->relation,
            'flags' => $c->nullable ? [] : ['not_null'],
        ];
        if ($c->schema !== '') {
            // Firebird 6 only; pdo_firebird does not report it
            $meta['schema'] = $c->schema;
        }
        return $meta;
    }

    public function errorCode(): ?string
    {
        return $this->error[0];
    }

    public function errorInfo(): array
    {
        return $this->error;
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return false;
    }

    public function getAttribute(int $name): mixed
    {
        return false;
    }

    public function debugDumpParams(): ?bool
    {
        echo 'SQL: [', \strlen($this->queryString), '] ', $this->queryString, "\nParams:  ", \count($this->bound), "\n";
        foreach ($this->bound as $pos => $b) {
            echo 'Key: Position #', $pos, ":\nparamno=", $pos, "\nparam_type=", $b[1], "\n";
        }
        return null;
    }
}
