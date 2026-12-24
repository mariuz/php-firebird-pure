<?php

declare(strict_types=1);

namespace FirebirdPure;

use FirebirdPure\Wire\Int64;

/**
 * The type of an ARRAY column: its element type and bounds, and the conversion between PHP arrays and the
 * slices of the wire protocol.
 *
 * A slice is described to the server in SDL ("slice description language"), which also says in which type the
 * elements travel; the server converts. Integers, floating point numbers and booleans travel as such, dates
 * and times with a time zone or both a date and a time are read as such, all others travel as text.
 *
 * @internal used by Statement
 */
final class ArrayType
{
    private const T_INT = 0;
    private const T_FLOAT = 1;
    private const T_DOUBLE = 2;
    private const T_BOOLEAN = 3;
    private const T_CHAR = 4;
    private const T_VARCHAR = 5;
    /** exact numerics with decimal places, INT128, DECFLOAT, DATE, TIME: as text */
    private const T_OTHER = 6;
    /** TIMESTAMP and the types with a time zone. As text the server would write "21-DEC-2026" */
    private const T_DATETIME = 7;

    /** Longest text of a T_OTHER element, in characters */
    private const TEXT_LENGTH = 100;

    private string $names;
    private int $kind;
    /** value of an element that was never stored */
    private int|float|bool|string $zero = '';
    /** bytes of a text element in the character set of the connection */
    private int $bytes = 0;

    /**
     * @param int $type type as in RDB$FIELDS.RDB$FIELD_TYPE, which are BLR codes
     * @param int $chars declared length in characters, for CHAR and VARCHAR
     * @param list<array{0:int,1:int}> $bounds lower and upper bound of each dimension
     */
    private function __construct(
        private Connection $conn,
        private Column $column,
        private int $type,
        int $scale,
        int $length,
        private int $chars,
        private int $charset,
        private array $bounds
    ) {
        $name = static fn (int $code, string $s): string => \chr($code) . \chr(\strlen($s)) . $s;
        $this->names = ($column->schema !== '' ? $name(37, $column->schema) : '') . $name(2, $column->relation) . $name(4, $column->name);
        switch ($type) {
            case 7:  // blr_short
            case 8:  // blr_long
            case 16: // blr_int64
                $this->kind = $scale === 0 ? self::T_INT : self::T_OTHER;
                $this->zero = $scale === 0 ? 0 : self::zero($scale);
                break;
            case 26: // blr_int128
                $this->kind = self::T_OTHER;
                $this->zero = self::zero($scale);
                break;
            case 24: // blr_dec64
            case 25: // blr_dec128
                $this->kind = self::T_OTHER;
                $this->zero = '0';
                break;
            case 10: // blr_float
                $this->kind = self::T_FLOAT;
                $this->zero = 0.0;
                break;
            case 27: // blr_double
            case 11: // blr_d_float
                $this->kind = self::T_DOUBLE;
                $this->zero = 0.0;
                break;
            case 23: // blr_bool
                $this->kind = self::T_BOOLEAN;
                $this->zero = false;
                break;
            case 14: // blr_text
            case 37: // blr_varying
                $this->kind = $type === 14 ? self::T_CHAR : self::T_VARCHAR;
                $this->chars = $chars ?: $length;
                $this->bytes = min(65000, $charset === 1 ? $length : max($length, $this->chars * $conn->charsetWidth));
                break;
            case 12: // blr_sql_date
            case 13: // blr_sql_time
                $this->kind = self::T_OTHER;
                $this->zero = $type === 12 ? '1858-11-17' : '00:00:00.0000';
                break;
            case 35: // blr_timestamp
            case 28: // blr_sql_time_tz
            case 29: // blr_timestamp_tz
                $this->kind = self::T_DATETIME;
                break;
            default:
                throw new FirebirdException("The elements of the array column {$column->relation}.{$column->name} have type $type, which this driver does not know");
        }
    }

    private static function zero(int $scale): string
    {
        return $scale < 0 ? '0.' . str_repeat('0', -$scale) : '0';
    }

    /** Look the type up in the system tables. $what is only for the error message. */
    public static function of(Connection $conn, int $tr, Column $c, string $what): self
    {
        if ($c->relation === '' || $c->name === '') {
            throw new FirebirdException("The array of $what does not come directly from a table column, so its type is not known");
        }
        $schema = $c->schema !== '';
        $st = $conn->prepare($tr, 'select f.rdb$field_type, f.rdb$field_scale, f.rdb$field_length, f.rdb$character_length, f.rdb$character_set_id,'
            . ' d.rdb$lower_bound, d.rdb$upper_bound from rdb$relation_fields r'
            . ' join rdb$fields f on f.rdb$field_name = r.rdb$field_source' . ($schema ? ' and f.rdb$schema_name = r.rdb$field_source_schema_name' : '')
            . ' join rdb$field_dimensions d on d.rdb$field_name = f.rdb$field_name' . ($schema ? ' and d.rdb$schema_name = f.rdb$schema_name' : '')
            . ' where r.rdb$relation_name = ? and r.rdb$field_name = ?' . ($schema ? ' and r.rdb$schema_name = ?' : '')
            . ' order by d.rdb$dimension');
        try {
            $st->execute($tr, $schema ? [$c->relation, $c->name, $c->schema] : [$c->relation, $c->name]);
            $rows = $st->fetchAll();
        } finally {
            $st->free();
        }
        if (!$rows) {
            throw new FirebirdException("The bounds of the array column {$c->relation}.{$c->name} were not found");
        }
        [$type, $scale, $length, $chars, $charset] = $rows[0];
        return new self($conn, $c, $type, (int) $scale, (int) $length, (int) $chars, (int) $charset, array_map(static fn (array $r): array => [$r[5], $r[6]], $rows));
    }

    /** SDL for the whole array, with elements described by $element (BLR). */
    private function sdl(string $element): string
    {
        $literal = static fn (int $v): string => $v >= -128 && $v <= 127 ? "\x09" . \chr($v & 0xFF)
            : ($v >= -32768 && $v <= 32767 ? "\x0a" . pack('v', $v & 0xFFFF) : "\x0b" . pack('V', $v));
        $sdl = "\x01\x06\x01" . $element . $this->names;
        $n = \count($this->bounds);
        $subscripts = '';
        foreach ($this->bounds as $i => [$lower, $upper]) {
            $sdl .= "\x22" . \chr($i) . $literal($lower) . $literal($upper);  // isc_sdl_do2
            $subscripts .= "\x07" . \chr($i);                                 // isc_sdl_variable
        }
        return $sdl . "\x24\x01\x08\x00" . \chr($n) . $subscripts . "\xff";     // one element: a scalar of array 0
    }

    private function count(): int
    {
        $n = 1;
        foreach ($this->bounds as [$lower, $upper]) {
            $n *= $upper - $lower + 1;
        }
        return $n;
    }

    // ------------------------------------------------------------------ reading

    /** The array with this 8-byte id. The keys are Firebird's subscripts, so they usually start at 1. */
    public function read(int $tr, string $id, Statement $st): array
    {
        $fractionDigits = $st->fractionDigits;
        $count = $this->count();
        $text = false;
        switch ($this->kind) {
            case self::T_INT:
                [$element, $size, $wire] = ["\x10\x00", 8, 8];
                break;
            case self::T_DOUBLE:
                [$element, $size, $wire] = ["\x1b", 8, 8];
                break;
            case self::T_FLOAT:
                [$element, $size, $wire] = ["\x0a", 4, 4];
                break;
            case self::T_BOOLEAN:
                [$element, $size, $wire] = ["\x17", 1, 4];
                break;
            case self::T_CHAR:
                $element = ($this->charset === 1 ? "\x0f\x01\x00" : "\x0e") . pack('v', $this->bytes);
                [$size, $wire] = [$this->bytes, ($this->bytes + 3) & ~3];
                break;
            case self::T_VARCHAR:
                if ($this->charset === 1) {
                    // a "varying" element ends at its first zero byte on the wire, so ask for the padded form
                    $element = "\x0f\x01\x00" . pack('v', $this->bytes);
                    [$size, $wire] = [$this->bytes, ($this->bytes + 3) & ~3];
                    break;
                }
                $element = "\x25" . pack('v', $this->bytes);
                [$size, $wire, $text] = [$this->bytes + 2, 0, true];
                break;
            case self::T_DATETIME:
                // the types with a time zone in the extended form, which includes the offset
                [$element, $size, $wire] = [35 => ["\x23", 8, 8], 28 => ["\x1e", 8, 12], 29 => ["\x1f", 12, 16]][$this->type];
                break;
            default:
                // the server divides the length in bytes by the width of the connection's character set
                $bytes = self::TEXT_LENGTH * $this->conn->charsetWidth;
                $element = "\x25" . pack('v', $bytes);
                [$size, $wire, $text] = [$bytes + 2, 0, true];
        }
        $raw = $this->conn->getSlice($tr, $id, $this->sdl($element), $count, $size, $wire);
        if ($text) {
            $values = $raw;
            if ($this->kind === self::T_OTHER && $this->type === 13 && $fractionDigits < 4) {
                foreach ($values as &$v) {
                    $v = substr($v, 0, $fractionDigits > 0 ? 9 + $fractionDigits : 8);
                }
                unset($v);
            }
        } elseif ($this->kind === self::T_INT || $this->kind === self::T_DOUBLE || $this->kind === self::T_FLOAT) {
            if ($this->kind === self::T_INT) {
                $values = [];
                // 32-bit PHP: BIGINT elements as decimal strings, as BIGINT columns
                $big = PHP_INT_SIZE === 4 && $this->type === 16;
                for ($p = 0, $n = \strlen($raw); $p < $n; $p += 8) {
                    $values[] = $big ? Int64::text($raw, $p) : Int64::read($raw, $p);
                }
            } else {
                $values = $raw === '' ? [] : array_values(unpack(($this->kind === self::T_DOUBLE ? 'E' : 'G') . '*', $raw));
            }
        } elseif ($this->kind === self::T_DATETIME) {
            $values = [];
            foreach (str_split(str_pad($raw, $count * $wire, "\0"), $wire) as $v) {
                $values[] = $st->dateTime($v, $this->type !== 28, $this->type !== 35);
            }
        } else {
            $values = $raw === '' ? [] : str_split($raw, $wire);
            foreach ($values as &$v) {
                if ($this->kind === self::T_BOOLEAN) {
                    $v = $v[0] !== "\0";
                } elseif ($this->kind === self::T_VARCHAR) {
                    $v = rtrim(substr($v, 0, $size), "\0");
                } else {
                    $v = substr($v, 0, $size);
                    if ($this->charset !== 1) {
                        $v = $this->padChar(rtrim($v, " \0"));
                    }
                }
            }
            unset($v);
        }
        if (\count($values) < $count) {
            $zero = $this->zero;
            if ($this->kind === self::T_CHAR) {
                $zero = $this->charset === 1 ? str_repeat("\0", $this->bytes) : $this->padChar('');
            } elseif ($this->type === 13) {
                $zero = substr((string) $zero, 0, $fractionDigits > 0 ? 9 + $fractionDigits : 8);
            }
            $values = array_pad($values, $count, $zero);
        }
        $pos = 0;
        return $this->nest($values, $pos, 0);
    }

    private function padChar(string $v): string
    {
        $chars = Connection::charCount($v, $this->conn->charset);
        return $chars < $this->chars ? $v . str_repeat(' ', $this->chars - $chars) : $v;
    }

    /** @param list<mixed> $values */
    private function nest(array $values, int &$pos, int $dimension): array
    {
        [$lower, $upper] = $this->bounds[$dimension];
        $out = [];
        $last = $dimension === \count($this->bounds) - 1;
        for ($i = $lower; $i <= $upper; $i++) {
            $out[$i] = $last ? $values[$pos++] : $this->nest($values, $pos, $dimension + 1);
        }
        return $out;
    }

    // ------------------------------------------------------------------ writing

    /** Store a PHP array; returns the id to be used as the parameter. */
    public function write(int $tr, array $array): string
    {
        $values = [];
        $this->flatten($array, 0, '', $values);
        $allInt = $allNumber = $allBool = true;
        foreach ($values as $v) {
            $allBool = $allBool && \is_bool($v);
            $allInt = $allInt && \is_int($v);
            $allNumber = $allNumber && (\is_int($v) || \is_float($v));
        }
        if ($allBool && $this->kind === self::T_BOOLEAN) {
            return $this->conn->putSlice($tr, $this->sdl("\x17"), \count($values), implode('', array_map(static fn (bool $v): string => $v ? "\x01\0\0\0" : "\0\0\0\0", $values)));
        }
        if ($allInt && $this->kind === self::T_INT) {
            return $this->conn->putSlice($tr, $this->sdl("\x10\x00"), \count($values) * 8, implode('', array_map(Int64::write(...), $values)));
        }
        if ($allNumber && ($this->kind === self::T_DOUBLE || $this->kind === self::T_FLOAT)) {
            return $this->conn->putSlice($tr, $this->sdl("\x1b"), \count($values) * 8, pack('E*', ...$values));
        }
        $isText = $this->kind === self::T_CHAR || $this->kind === self::T_VARCHAR;
        $max = 1;
        $min = PHP_INT_MAX;
        $zeroByte = false;
        foreach ($values as $n => &$v) {
            if (\is_bool($v)) {
                $v = $this->kind === self::T_BOOLEAN ? ($v ? 'true' : 'false') : (string) (int) $v;
            } elseif ($v instanceof \DateTimeInterface) {
                $v = $this->type === 12 ? $v->format('Y-m-d') : ($this->type === 13 ? $v->format('H:i:s.u') : $v->format('Y-m-d H:i:s.u'));
                $v = preg_replace('/(\.\d{4})\d\d$/', '$1', $v);
            } elseif (\is_resource($v)) {
                $v = (string) stream_get_contents($v);
            } elseif (\is_float($v)) {
                $v = var_export($v, true);      // all digits, whatever the "precision" setting
            } else {
                $v = (string) $v;
            }
            if ($isText) {
                $this->checkText($v, $n);
            }
            $len = \strlen($v);
            $max = max($max, $len);
            $min = min($min, $len);
            $zeroByte = $zeroByte || strpos($v, "\0") !== false;
        }
        unset($v);
        if ($max > 65000) {
            throw $this->tooLong('an element', 65000, 'bytes', $max);
        }
        if ($isText && $this->charset === 1 && ($zeroByte || $this->kind === self::T_CHAR)) {
            // "varying" elements end at the first zero byte, so binary ones go in the form with a fixed length
            if ($this->kind === self::T_VARCHAR && $min !== $max) {
                throw new FirebirdException('Binary strings with zero bytes can be stored in ' . $this->label()
                    . ' only when all elements have the same length: the protocol has no other way to send them', [335544378], -901, '0A000');
            }
            $data = '';
            $pad = (4 - $max) & 3;
            foreach ($values as $v) {
                $data .= str_pad($v, $max + $pad, "\0");
            }
            return $this->conn->putSlice($tr, $this->sdl("\x0f\x01\x00" . pack('v', $max)), \count($values) * $max, $data);
        }
        if ($zeroByte) {
            throw new FirebirdException('Text with zero bytes cannot be stored in ' . $this->label(), [335544378], -901, '0A000');
        }
        $data = '';
        foreach ($values as $v) {
            $len = \strlen($v);
            $data .= pack('N', $len) . $v . str_repeat("\0", (4 - $len) & 3);
        }
        $element = $isText && $this->charset === 1 ? "\x26\x01\x00" : "\x25";
        return $this->conn->putSlice($tr, $this->sdl($element . pack('v', $max)), \count($values) * ($max + 2), $data);
    }

    /** @param list<mixed> $values */
    private function flatten(array $array, int $dimension, string $where, array &$values): void
    {
        [$lower, $upper] = $this->bounds[$dimension];
        $n = $upper - $lower + 1;
        if (\count($array) !== $n) {
            throw $this->shape($where, "$n elements, " . \count($array) . ' given');
        }
        $offset = array_is_list($array) ? 0 : $lower;
        $last = $dimension === \count($this->bounds) - 1;
        for ($i = 0; $i < $n; $i++) {
            $key = $offset + $i;
            $path = $where . '[' . ($lower + $i) . ']';
            if (!\array_key_exists($key, $array)) {
                throw $this->shape($where, "the keys 0 to " . ($n - 1) . " or $lower to $upper; there is no $key");
            }
            $v = $array[$key];
            if (!$last) {
                if (!\is_array($v)) {
                    throw $this->shape($path, 'an array, ' . get_debug_type($v) . ' given');
                }
                $this->flatten($v, $dimension + 1, $path, $values);
                continue;
            }
            if ($v === null) {
                throw $this->shape($path, 'a value: Firebird has no NULL inside arrays');
            }
            if (\is_array($v) || (\is_object($v) && !$v instanceof \DateTimeInterface && !$v instanceof \Stringable)) {
                throw $this->shape($path, 'a single value, ' . get_debug_type($v) . ' given');
            }
            $values[] = $v;
        }
    }

    private function shape(string $where, string $needs): FirebirdException
    {
        return new FirebirdException($this->label() . $where . " needs $needs", [335544458], -171, '42000');
    }

    private function label(): string
    {
        return "the array column {$this->column->relation}.{$this->column->name}";
    }

    /** The server compares lengths in bytes only and does not check the encoding of array elements. */
    private function checkText(string $v, int $n): void
    {
        if ($this->charset === 1) {
            if (\strlen($v) > $this->bytes) {
                throw $this->tooLong('element ' . ($n + 1), $this->bytes, 'bytes', \strlen($v));
            }
            return;
        }
        if ($this->conn->charset === 'UTF8') {
            if (!preg_match('//u', $v)) {
                throw new FirebirdException("Malformed string\nelement " . ($n + 1) . ' of ' . $this->label() . ' is not valid UTF-8', [335544849], -104, '22000');
            }
            $chars = \strlen(preg_replace('/[\x80-\xBF]+/', '', rtrim($v, ' ')));
            if ($chars > $this->chars) {
                throw $this->tooLong('element ' . ($n + 1), $this->chars, 'characters', $chars);
            }
        }
    }

    private function tooLong(string $what, int $limit, string $unit, int $given): FirebirdException
    {
        return new FirebirdException(
            "arithmetic exception, numeric overflow, or string truncation\nstring right truncation\n$what of " . $this->label() . " takes $limit $unit, $given given",
            [335544321, 335544914],
            -802,
            '22001'
        );
    }
}
