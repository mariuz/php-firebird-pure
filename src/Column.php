<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * Description of a result column or of a statement parameter, as the server reports it.
 */
final class Column
{
    public const SQL_VARYING = 448;
    public const SQL_TEXT = 452;
    public const SQL_DOUBLE = 480;
    public const SQL_FLOAT = 482;
    public const SQL_LONG = 496;
    public const SQL_SHORT = 500;
    public const SQL_TIMESTAMP = 510;
    public const SQL_BLOB = 520;
    public const SQL_D_FLOAT = 530;
    public const SQL_ARRAY = 540;
    public const SQL_QUAD = 550;
    public const SQL_TIME = 560;
    public const SQL_DATE = 570;
    public const SQL_INT64 = 580;
    public const SQL_TIMESTAMP_TZ_EX = 32748;
    public const SQL_TIME_TZ_EX = 32750;
    public const SQL_INT128 = 32752;
    public const SQL_TIMESTAMP_TZ = 32754;
    public const SQL_TIME_TZ = 32756;
    public const SQL_DEC_FIXED = 32758;
    public const SQL_DEC64 = 32760;
    public const SQL_DEC128 = 32762;
    public const SQL_BOOLEAN = 32764;
    public const SQL_NULL = 32766;

    /** One of the SQL_* constants (the "nullable" bit is removed) */
    public int $type = 0;
    /** BLOB sub type; character set id (low byte) for text; 1 = NUMERIC, 2 = DECIMAL for exact numerics */
    public int $subType = 0;
    /** Zero or negative: the number of decimal places is -scale. For a text BLOB: its character set id */
    public int $scale = 0;
    /** Length in bytes */
    public int $length = 0;
    public bool $nullable = true;
    public string $name = '';
    public string $relation = '';
    /** Schema of the table (Firebird 6); empty before */
    public string $schema = '';
    public string $owner = '';
    public string $alias = '';

    /**
     * blr_blob2 with the sub type and character set of this BLOB. Firebird 6 converts a text BLOB between
     * the character sets of the connection and the column only when it is described like this.
     *
     * @internal
     */
    public function blobBlr(): string
    {
        return "\x11" . pack('v2', $this->subType & 0xFFFF, $this->subType === 1 ? $this->scale & 0xFF : 0);
    }

    /** The SQL type name as isql would show it, without length. */
    public function typeName(): string
    {
        switch ($this->type) {
            case self::SQL_TEXT: return 'CHAR';
            case self::SQL_VARYING: return 'VARCHAR';
            case self::SQL_SHORT:
            case self::SQL_LONG:
            case self::SQL_INT64:
            case self::SQL_INT128:
                if ($this->scale < 0 || $this->subType === 1 || $this->subType === 2) {
                    return $this->subType === 2 ? 'DECIMAL' : 'NUMERIC';
                }
                return [self::SQL_SHORT => 'SMALLINT', self::SQL_LONG => 'INTEGER', self::SQL_INT64 => 'BIGINT', self::SQL_INT128 => 'INT128'][$this->type];
            case self::SQL_FLOAT: return 'FLOAT';
            case self::SQL_DOUBLE:
            case self::SQL_D_FLOAT: return 'DOUBLE PRECISION';
            case self::SQL_TIMESTAMP: return 'TIMESTAMP';
            case self::SQL_DATE: return 'DATE';
            case self::SQL_TIME: return 'TIME';
            case self::SQL_BLOB: return 'BLOB';
            case self::SQL_ARRAY: return 'ARRAY';
            case self::SQL_QUAD: return 'QUAD';
            case self::SQL_BOOLEAN: return 'BOOLEAN';
            case self::SQL_TIMESTAMP_TZ:
            case self::SQL_TIMESTAMP_TZ_EX: return 'TIMESTAMP WITH TIME ZONE';
            case self::SQL_TIME_TZ:
            case self::SQL_TIME_TZ_EX: return 'TIME WITH TIME ZONE';
            case self::SQL_DEC64:
            case self::SQL_DEC128:
            case self::SQL_DEC_FIXED: return 'DECFLOAT';
            case self::SQL_NULL: return 'NULL';
        }
        return 'UNKNOWN';
    }
}
