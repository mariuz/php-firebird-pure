<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * What fetch(PDO::FETCH_LAZY) returns, modelled on PHP's PDORow (which is final and cannot be
 * made outside PDO's C code, so this is not an instance of it).
 *
 * Columns are read by name as properties or array keys ($row->NAME, $row['NAME']) and by
 * position ($row[0]); a column that does not exist reads as null. The row is read-only, and
 * `queryString` gives the statement's SQL. As in PDO, a statement hands out one row object and
 * each lazy fetch refills it.
 */
final class PDORow implements \ArrayAccess
{
    /**
     * The data of each row, kept outside the object so that it has no properties of its own:
     * get_object_vars(), foreach and (array) give [] as they do for PDO's PDORow.
     *
     * @var \WeakMap<PDORow,array{0:string,1:array<string,mixed>,2:array<int,mixed>}>|null
     */
    private static ?\WeakMap $data = null;

    public function __construct()
    {
        throw PDOException::plain('You may not create a PDORow manually');
    }

    /**
     * @internal
     * @param string[] $names column names as returned to the caller
     */
    public static function fill(?self $row, string $query, array $names, array $values): self
    {
        $row ??= (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        self::$data ??= new \WeakMap();
        $byName = [];
        foreach ($names as $i => $name) {
            if (!\array_key_exists($name, $byName)) {
                $byName[$name] = $values[$i] ?? null;
            }
        }
        self::$data[$row] = [$query, $byName, $values];
        return $row;
    }

    public function __get(string $name): mixed
    {
        [$query, $byName] = self::$data[$this];
        return $byName[$name] ?? ($name === 'queryString' ? $query : null);
    }

    public function __isset(string $name): bool
    {
        return $this->__get($name) !== null;
    }

    public function __set(string $name, mixed $value): void
    {
        throw new \Error('Cannot write to PDORow property');
    }

    public function __unset(string $name): void
    {
        throw new \Error('Cannot unset PDORow property');
    }

    /** An integer, or a string of one such as '0', reads the column at that position; any other string, by name. */
    public function offsetGet(mixed $offset): mixed
    {
        if (\is_int($offset) || (\is_string($offset) && (string) (int) $offset === $offset)) {
            return self::$data[$this][2][(int) $offset] ?? null;
        }
        return self::$data[$this][1][(string) $offset] ?? null;
    }

    /** As in PDO: isset($row[1]) is true for a column that exists, even NULL; isset($row['NAME']) only when not NULL. */
    public function offsetExists(mixed $offset): bool
    {
        if (\is_int($offset)) {
            return \array_key_exists($offset, self::$data[$this][2]);
        }
        return (self::$data[$this][1][(string) $offset] ?? null) !== null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \Error('Cannot write to PDORow offset');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \Error('Cannot unset PDORow offset');
    }

    public function __serialize(): array
    {
        throw new \Exception("Serialization of '" . self::class . "' is not allowed");
    }

    private function __clone()
    {
    }

    /** What print_r() and var_dump() show, as for PDO's PDORow. */
    public function __debugInfo(): array
    {
        [$query, $byName] = self::$data[$this];
        return ['queryString' => $query] + $byName;
    }
}
