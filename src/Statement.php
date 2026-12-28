<?php

declare(strict_types=1);

namespace FirebirdPure;

use FirebirdPure\Wire\Int64;

/**
 * A prepared statement and its cursor.
 *
 * Values come back as PHP values: integers as int, exact numerics with decimals as
 * string, FLOAT/DOUBLE as float, BOOLEAN as bool, DATE/TIME/TIMESTAMP as strings
 * ("Y-m-d", "H:i:s", "Y-m-d H:i:s"), INT128 as string, BLOBs as their content
 * (or as a BlobId when $fetchBlobs is false), NULL as null.
 */
final class Statement
{
    private const OP_RESPONSE = 9;
    private const OP_ALLOCATE_STATEMENT = 62;
    private const OP_EXECUTE = 63;
    private const OP_FETCH = 65;
    private const OP_FETCH_RESPONSE = 66;
    private const OP_FREE_STATEMENT = 67;
    private const OP_PREPARE_STATEMENT = 68;
    private const OP_INFO_SQL = 70;
    private const OP_SET_CURSOR = 69;
    private const OP_EXECUTE2 = 76;
    private const OP_SQL_RESPONSE = 78;

    /**
     * Prepare flag (protocol 20, Firebird 6): the server parses a trailing semicolon as the end of the
     * statement instead of dropping it, so text cut short at a semicolon inside a statement (a PSQL body)
     * fails with GDS code 335544851 ("Unexpected end of command"). isql's SET AUTOTERM uses it to find
     * where a statement ends; see Connection::executeScript().
     */
    public const PREPARE_REQUIRE_SEMICOLON = 0x80;

    private const OP_FETCH_SCROLL = 112;
    private const OP_INFO_CURSOR = 113;

    private const FETCH_FIRST = 2;
    private const FETCH_LAST = 3;
    private const FETCH_ABSOLUTE = 4;
    private const FETCH_RELATIVE = 5;

    public const TYPE_SELECT = 1;
    public const TYPE_INSERT = 2;
    public const TYPE_UPDATE = 3;
    public const TYPE_DELETE = 4;
    public const TYPE_DDL = 5;
    public const TYPE_EXEC_PROCEDURE = 8;
    public const TYPE_START_TRANS = 9;
    public const TYPE_COMMIT = 10;
    public const TYPE_ROLLBACK = 11;
    public const TYPE_SELECT_FOR_UPD = 12;
    public const TYPE_SET_GENERATOR = 13;
    public const TYPE_SAVEPOINT = 14;

    // how a column is decoded
    private const K_TEXT = 0;
    private const K_VARYING = 1;
    private const K_INT32 = 2;
    private const K_INT32_SCALED = 3;
    private const K_INT64 = 4;
    private const K_INT64_SCALED = 5;
    private const K_FLOAT = 6;
    private const K_DOUBLE = 7;
    private const K_DATE = 8;
    private const K_TIME = 9;
    private const K_TIMESTAMP = 10;
    private const K_BLOB = 11;
    private const K_BOOLEAN = 12;
    private const K_INT128 = 13;
    private const K_RAW = 14;
    private const K_TEXT_MB = 15;
    private const K_TIMESTAMP_TZ = 16;
    private const K_TIME_TZ = 17;

    private const DESCRIBE = "\x07\x09\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x08";
    /** the same with the schema of the table, which Firebird 6 knows */
    private const DESCRIBE_6 = "\x07\x09\x0b\x0c\x0d\x0e\x0f\x10\x21\x11\x12\x13\x08";

    public string $sql;
    /** One of the TYPE_* constants */
    public int $type = 0;
    /** @var Column[] result columns */
    public array $columns = [];
    /** @var Column[] parameters */
    public array $params = [];
    /** Return BLOB columns as their content (true) or as BlobId objects (false) */
    public bool $fetchBlobs = true;
    /**
     * Return ARRAY columns as PHP arrays, whose keys are the subscripts in Firebird (true), or as BlobId objects
     * holding the id of the array (false). Reading an array costs a round trip.
     */
    public bool $fetchArrays = true;
    /** Number of sub-second digits in TIME and TIMESTAMP strings (0 to 4) */
    public int $fractionDigits = 0;
    /** Rows asked for in one op_fetch */
    public int $fetchSize = 0;

    /** Set before execute() to open the cursor scrollable, for fetchPrior(), fetchAbsolute() etc. (Firebird 5 and later) */
    public bool $scrollable = false;

    /**
     * Milliseconds the server lets execute() and the fetches of its cursor run (0: no limit of its own;
     * Connection::setStatementTimeout() may still apply). Firebird 4 and later. A statement that runs
     * longer fails with GDS code 335545129 ("Statement level timeout expired").
     */
    public int $timeout = 0;

    private Connection $conn;
    /** the open cursor is scrollable */
    private bool $scrolling = false;
    /** the caller has been told that there are no more rows, so the position is after the last one */
    private bool $pastEnd = false;
    private int $handle = -1;
    private int $tr = 0;
    private bool $cursorOpen = false;
    private bool $eof = true;
    /** @var list<array<int,mixed>> rows received and not handed out yet */
    private array $rows = [];
    private int $rowPos = 0;
    private int $rowCount = 0;
    private ?int $affected = null;
    private string $outBlr = '';
    /** @var int[] */
    private array $kinds = [];
    /** @var int[] wire length (TEXT: byte length; others fixed) */
    private array $lens = [];
    /** @var int[] scale or character count, depending on the kind */
    private array $extra = [];
    /** @var int[] indexes of BLOB columns */
    private array $blobCols = [];
    /** @var int[] indexes of ARRAY columns */
    private array $arrayCols = [];
    /** @var array<int,ArrayType> types of ARRAY columns, looked up when first needed */
    private array $columnArrays = [];
    /** @var array<int,ArrayType> types of ARRAY parameters */
    private array $paramArrays = [];
    private int $nullBytes = 0;
    private int $nullAligned = 0;
    /** @var array<int,string> */
    private array $dateCache = [];

    /**
     * @internal use Connection::prepare()
     * @param int $flags prepare flags (PREPARE_REQUIRE_SEMICOLON); need protocol 20 (Firebird 6)
     */
    public function __construct(Connection $conn, int $tr, string $sql, int $flags = 0)
    {
        $this->conn = $conn;
        $this->sql = $sql;
        $this->tr = $tr;
        if ($flags !== 0 && $conn->protocol < 20) {
            throw new FirebirdException('Prepare flags over the network need Firebird 6 or later', [335544378], -901, '0A000');
        }
        if ($flags & ~self::PREPARE_REQUIRE_SEMICOLON) {
            throw new \InvalidArgumentException('Unknown prepare flags');
        }
        $ch = $conn->ch;
        $n = \strlen($sql);
        $describe = $conn->protocol >= 20 ? self::DESCRIBE_6 : self::DESCRIBE;
        $items = "\x15" . "\x04" . $describe . "\x05" . $describe;
        $allocate = pack('N2', self::OP_ALLOCATE_STATEMENT, $conn->dbHandle());
        $handle = 0xFFFF;
        if (!$conn->lazySend) {
            // Firebird 2.0: one request at a time
            $ch->write($allocate);
            [$handle] = $conn->response();
            $this->handle = $handle;
            $allocate = '';
        }
        // allocate and prepare travel together; 0xFFFF means "the statement just allocated"
        $ch->write($allocate
            . pack('N5', self::OP_PREPARE_STATEMENT, $tr, $handle, 3, $n) . $sql . str_repeat("\0", (4 - $n) & 3)
            . pack('N', \strlen($items)) . $items . str_repeat("\0", (4 - \strlen($items)) & 3)
            . pack('N', $conn->bufferSize())
            // protocol 20: prepare flags, an XDR short (four bytes)
            . ($conn->protocol >= 20 ? pack('N', $flags) : ''));
        if ($allocate !== '') {
            try {
                [$this->handle] = $conn->response();
            } catch (FirebirdException $e) {
                $conn->lazy++;
                throw $e;
            }
        }
        try {
            [, , $buf] = $conn->response();
            $this->parseDescribe($buf);
        } catch (\Throwable $e) {
            $this->free();
            throw $e;
        }
        $this->setUpColumns();
    }

    public function __destruct()
    {
        try {
            $this->free();
        } catch (\Throwable $e) {
        }
    }

    /** The server-side statement handle, or -1 once freed. */
    public function handle(): int
    {
        return $this->handle;
    }

    // ------------------------------------------------------------------ describe

    private function parseDescribe(string $buf): void
    {
        $i = 0;
        $n = \strlen($buf);
        while ($i < $n) {
            $item = \ord($buf[$i]);
            if ($item === 0x15) { // isc_info_sql_stmt_type
                $ln = \ord($buf[$i + 1]) | (\ord($buf[$i + 2]) << 8);
                $this->type = self::leInt($buf, $i + 3, $ln);
                $i += 3 + $ln;
            } elseif (($item === 4 || $item === 5) && $i + 1 < $n && \ord($buf[$i + 1]) === 7) {
                $ln = \ord($buf[$i + 2]) | (\ord($buf[$i + 3]) << 8);
                $count = self::leInt($buf, $i + 4, $ln);
                $i += 4 + $ln;
                $list = [];
                $next = $this->parseVars($buf, $i, $list, $count);
                while ($next > 0) {
                    // the description did not fit: ask again, starting at the first missing one
                    $this->conn->ch->write(pack('N3', self::OP_INFO_SQL, $this->handle, 0)
                        . self::xdr("\x14\x02" . pack('v', $next) . \chr($item) . ($this->conn->protocol >= 20 ? self::DESCRIBE_6 : self::DESCRIBE)) . pack('N', $this->conn->bufferSize()));
                    [, , $more] = $this->conn->response();
                    $ln2 = \ord($more[2]) | (\ord($more[3]) << 8);
                    $j = 4 + $ln2;
                    $next = $this->parseVars($more, $j, $list, $count);
                }
                ksort($list);
                if ($item === 4) {
                    $this->columns = array_values($list);
                } else {
                    $this->params = array_values($list);
                }
            } elseif ($item === 1) {
                break;
            } else {
                $i++;
            }
        }
    }

    /**
     * @param array<int,Column> $list
     * @return int 0 when complete, else the index to continue from
     */
    private function parseVars(string $buf, int &$i, array &$list, int $count): int
    {
        $n = \strlen($buf);
        $index = 0;
        $col = null;
        while ($i < $n) {
            $item = \ord($buf[$i]);
            if ($item === 1) {            // isc_info_end
                return 0;
            }
            if (($item === 4 || $item === 5) && $i + 1 < $n && \ord($buf[$i + 1]) === 7) {
                return 0;                 // the next list starts
            }
            if ($item === 2) {            // isc_info_truncated
                $i++;
                // the variable being described when the buffer ran out is incomplete
                unset($list[$index]);
                return max(1, $index);
            }
            if ($item === 8) {            // isc_info_sql_describe_end
                $i++;
                continue;
            }
            if (($item < 9 || $item > 19) && $item !== 33) {
                $i++;
                continue;
            }
            $ln = \ord($buf[$i + 1]) | (\ord($buf[$i + 2]) << 8);
            $p = $i + 3;
            $i = $p + $ln;
            switch ($item) {
                case 9:
                    $index = self::leInt($buf, $p, $ln);
                    $col = $index <= $count ? ($list[$index] = new Column()) : null;
                    break;
                case 11:
                    if ($col) {
                        $t = self::leInt($buf, $p, $ln);
                        $col->type = $t & ~1;
                    }
                    break;
                case 12:
                    if ($col) {
                        $col->subType = self::leInt($buf, $p, $ln);
                    }
                    break;
                case 13:
                    if ($col) {
                        $col->scale = self::leInt($buf, $p, $ln);
                    }
                    break;
                case 14:
                    if ($col) {
                        $col->length = self::leInt($buf, $p, $ln);
                    }
                    break;
                case 15:
                    if ($col) {
                        $col->nullable = self::leInt($buf, $p, $ln) !== 0;
                    }
                    break;
                case 16:
                    if ($col) {
                        $col->name = substr($buf, $p, $ln);
                    }
                    break;
                case 17:
                    if ($col) {
                        $col->relation = substr($buf, $p, $ln);
                    }
                    break;
                case 33:
                    if ($col) {
                        $col->schema = substr($buf, $p, $ln);
                    }
                    break;
                case 18:
                    if ($col) {
                        $col->owner = substr($buf, $p, $ln);
                    }
                    break;
                case 19:
                    if ($col) {
                        $col->alias = substr($buf, $p, $ln);
                    }
                    break;
            }
        }
        return 0;
    }

    private static function leInt(string $buf, int $p, int $ln): int
    {
        $v = 0;
        for ($i = $ln - 1; $i >= 0; $i--) {
            $v = ($v << 8) | \ord($buf[$p + $i]);
        }
        if ($ln === 4 && $v > 0x7FFFFFFF) {
            $v -= 0x100000000;
        }
        return $v;
    }

    private static function xdr(string $s): string
    {
        $n = \strlen($s);
        return pack('N', $n) . $s . str_repeat("\0", (4 - $n) & 3);
    }

    private function setUpColumns(): void
    {
        $blr = '';
        $rowLen = 0;
        foreach ($this->columns as $i => $c) {
            $len = $c->length;
            $scale = \chr($c->scale & 0xFF);
            $extra = 0;
            switch ($c->type) {
                case Column::SQL_VARYING:
                    $blr .= "\x26" . pack('v2', $c->subType & 0xFF, $len); // blr_varying2: with its character set
                    $kind = self::K_VARYING;
                    $wire = -1;
                    $rowLen += $len + 4;
                    break;
                case Column::SQL_TEXT:
                    $blr .= "\x0f" . pack('v2', $c->subType & 0xFF, $len); // blr_text2
                    $wire = $len;
                    $width = Connection::charsetWidthById($c->subType);
                    if ($width > 1) {
                        // multi-byte: the characters it holds, and the character set to count them in
                        $kind = self::K_TEXT_MB;
                        $extra = intdiv($len, $width) | (($c->subType & 0xFF) << 16);
                    } else {
                        $kind = self::K_TEXT;
                    }
                    break;
                case Column::SQL_SHORT:
                    $blr .= "\x07" . $scale;
                    $kind = $c->scale ? self::K_INT32_SCALED : self::K_INT32;
                    $extra = -$c->scale;
                    $wire = 4;
                    break;
                case Column::SQL_LONG:
                    $blr .= "\x08" . $scale;
                    $kind = $c->scale ? self::K_INT32_SCALED : self::K_INT32;
                    $extra = -$c->scale;
                    $wire = 4;
                    break;
                case Column::SQL_INT64:
                    $blr .= "\x10" . $scale;
                    $kind = $c->scale ? self::K_INT64_SCALED : self::K_INT64;
                    $extra = -$c->scale;
                    $wire = 8;
                    break;
                case Column::SQL_INT128:
                    $blr .= "\x1a" . $scale;
                    $kind = self::K_INT128;
                    $extra = -$c->scale;
                    $wire = 16;
                    break;
                case Column::SQL_FLOAT:
                    $blr .= "\x0a";
                    $kind = self::K_FLOAT;
                    $wire = 4;
                    break;
                case Column::SQL_DOUBLE:
                case Column::SQL_D_FLOAT:
                    $blr .= "\x1b";
                    $kind = self::K_DOUBLE;
                    $wire = 8;
                    break;
                case Column::SQL_DATE:
                    $blr .= "\x0c";
                    $kind = self::K_DATE;
                    $wire = 4;
                    break;
                case Column::SQL_TIME:
                    $blr .= "\x0d";
                    $kind = self::K_TIME;
                    $wire = 4;
                    break;
                case Column::SQL_TIMESTAMP:
                    $blr .= "\x23";
                    $kind = self::K_TIMESTAMP;
                    $wire = 8;
                    break;
                case Column::SQL_BLOB:
                    $blr .= $c->blobBlr();
                    $kind = self::K_BLOB;
                    $wire = 8;
                    $this->blobCols[] = $i;
                    break;
                case Column::SQL_ARRAY:
                    $this->arrayCols[] = $i;
                    // no break
                case Column::SQL_QUAD:
                    $blr .= "\x09\x00";
                    $kind = self::K_RAW;
                    $wire = 8;
                    break;
                case Column::SQL_BOOLEAN:
                    $blr .= "\x17";
                    $kind = self::K_BOOLEAN;
                    $wire = 1;
                    break;
                case Column::SQL_TIME_TZ:
                    $blr .= "\x1c";
                    $kind = self::K_TIME_TZ;
                    $wire = 8;
                    break;
                case Column::SQL_TIMESTAMP_TZ:
                    $blr .= "\x1d";
                    $kind = self::K_TIMESTAMP_TZ;
                    $wire = 12;
                    break;
                case Column::SQL_TIME_TZ_EX:
                    $blr .= "\x1e";
                    $kind = self::K_TIME_TZ;
                    $wire = 12;
                    break;
                case Column::SQL_TIMESTAMP_TZ_EX:
                    $blr .= "\x1f";
                    $kind = self::K_TIMESTAMP_TZ;
                    $wire = 16;
                    break;
                case Column::SQL_DEC64:
                    $blr .= "\x18";
                    $kind = self::K_RAW;
                    $wire = 8;
                    break;
                case Column::SQL_DEC128:
                    $blr .= "\x19";
                    $kind = self::K_RAW;
                    $wire = 16;
                    break;
                case Column::SQL_NULL:
                    $blr .= "\x0e\x00\x00";
                    $kind = self::K_TEXT;
                    $wire = 0;
                    break;
                default:
                    throw new FirebirdException("Column " . ($i + 1) . " has SQL type {$c->type}, which this driver does not know");
            }
            $blr .= "\x07\x00";
            $this->kinds[] = $kind;
            $this->lens[] = $wire;
            $this->extra[] = $extra;
            if ($wire > 0) {
                $rowLen += ($wire + 3) & ~3;
            }
        }
        $count = \count($this->columns);
        if ($count > 0) {
            $this->outBlr = "\x05\x02\x04\x00" . pack('v', $count * 2) . $blr . "\xff\x4c";
            $this->nullBytes = ($count + 7) >> 3;
            $this->nullAligned = ($this->nullBytes + 3) & ~3;
            if ($this->fetchSize <= 0) {
                // about 256 KB of rows per round trip
                $this->fetchSize = max(50, min(2000, intdiv(262144, max(1, $rowLen + $this->nullAligned + 12))));
            }
        }
    }

    // ------------------------------------------------------------------ execute

    /**
     * Execute the statement.
     *
     * @param int               $tr        transaction handle
     * @param array<int,mixed>  $params    positional parameter values (0-based list)
     * @param bool              $wantCount ask for the affected row count in the same round trip
     */
    public function execute(int $tr, array $params = [], bool $wantCount = false): void
    {
        if ($this->handle === -1) {
            throw new FirebirdException('The statement has been freed', [335544485], -901, 'HY000');
        }
        $conn = $this->conn;
        $ch = $conn->ch;
        $nParams = \count($this->params);
        if (\count($params) !== $nParams) {
            throw new FirebirdException(
                "Dynamic SQL Error\nSQL error code = -804\nIncorrect values within SQLDA structure\nthe statement has $nParams parameters, " . \count($params) . ' given',
                [335544569, 335544436, 335544583],
                -804,
                '07002'
            );
        }
        if ($nParams > 0) {
            // may create BLOBs, each a round trip of its own, so it comes before anything is queued
            [$blr, $values] = $this->encodeParams($tr, array_values($params));
            $input = pack('N', \strlen($blr)) . $blr . str_repeat("\0", (4 - \strlen($blr)) & 3) . "\0\0\0\0\0\0\0\1" . $values;
        } else {
            $input = "\0\0\0\0\0\0\0\0\0\0\0\0";
        }
        $this->tr = $tr;
        $this->rows = [];
        $this->rowPos = 0;
        $this->rowCount = 0;
        $this->affected = null;
        $isSelect = $this->type === self::TYPE_SELECT || $this->type === self::TYPE_SELECT_FOR_UPD;
        $scroll = $this->scrollable && $isSelect && $this->columns;
        if ($scroll && $conn->protocol < 18) {
            throw new FirebirdException('Scrollable cursors over the network need Firebird 5 or later', [335544378], -901, '0A000');
        }
        if ($this->timeout !== 0 && $conn->protocol < 16) {
            throw new FirebirdException('Statement timeouts need Firebird 4 or later', [335544378], -901, '0A000');
        }
        if ($this->timeout < 0 || $this->timeout > 0xFFFFFFFF) {
            throw new \InvalidArgumentException('The timeout must be between 0 and 4294967295 milliseconds');
        }
        $this->scrolling = $scroll;
        $this->pastEnd = false;
        // statement timeout, cursor flags (1: scrollable), largest BLOB to send along with a row
        $tail = $conn->protocol >= 16 ? pack('N', $this->timeout) : '';
        if ($conn->protocol >= 18) {
            $tail .= $scroll ? "\0\0\0\1" : "\0\0\0\0";
        }
        if ($conn->protocol >= 19) {
            $tail .= pack('N', $this->blobCols ? $conn->inlineBlobSize : 0);
        }
        $conn->inlineBlobs = [];
        $pending = 0;
        if ($this->cursorOpen) {
            $ch->write(pack('N3', self::OP_FREE_STATEMENT, $this->handle, 1));
            $conn->lazy++;
            $this->cursorOpen = false;
        }
        $this->eof = true;

        if ($this->type === self::TYPE_EXEC_PROCEDURE) {
            // With no output, an empty message (blr_message 0 with no fields), not an empty BLR: with an empty BLR
            // the server keeps the output format the statement handle had before, and an EXECUTE BLOCK that runs
            // DDL through EXECUTE STATEMENT then gets a row in that format back
            $packet = pack('N3', self::OP_EXECUTE2, $this->handle, $tr) . $input
                . self::xdr($this->outBlr !== '' ? $this->outBlr : "\x05\x02\x04\x00\x00\x00\xff\x4c") . "\0\0\0\0" . $tail;
            if ($wantCount) {
                // EXECUTE BLOCK, and INSERT, UPDATE, DELETE, MERGE with RETURNING
                $packet .= pack('N3', self::OP_INFO_SQL, $this->handle, 0) . "\0\0\0\1\x17\0\0\0" . pack('N', 64);
            }
            $ch->write($packet);
            try {
                $op = $conn->nextOp();
                if ($op === self::OP_SQL_RESPONSE) {
                    if ($ch->readInt() > 0 && $this->columns) {
                        $this->rows[] = $this->blobCols ? $this->withBlobs($this->readRow()) : $this->readRow();
                    }
                    $conn->response();
                } elseif ($op === self::OP_RESPONSE) {
                    $conn->parseResponse();
                } else {
                    $ch->close();
                    throw new FirebirdException("Protocol error: unexpected operation $op after op_execute2");
                }
            } catch (FirebirdException $e) {
                if ($wantCount && $ch->isOpen()) {
                    $conn->lazy++;   // the reply to op_info_sql is an error too: skip it
                }
                throw $e;
            }
            if ($wantCount) {
                $this->affected = $this->parseRecords($conn->response()[2]);
            }
            return;
        }

        $packet = pack('N3', self::OP_EXECUTE, $this->handle, $tr) . $input . $tail;
        if ($isSelect && $this->columns) {
            $packet .= pack('N2', self::OP_FETCH, $this->handle) . self::xdr($this->outBlr) . pack('N2', 0, $this->fetchSize);
            $pending = 1;
        } elseif ($wantCount) {
            $packet .= pack('N3', self::OP_INFO_SQL, $this->handle, 0) . "\0\0\0\1\x17\0\0\0" . pack('N', 64);
            $pending = 1;
        }
        $ch->write($packet);
        try {
            $conn->response();
        } catch (FirebirdException $e) {
            $conn->lazy += $pending;   // the reply to the request sent along is an error too: skip it
            throw $e;
        }
        if ($isSelect && $this->columns) {
            $this->cursorOpen = true;
            $this->eof = false;
            $this->readBatch();
        } elseif ($wantCount) {
            $this->affected = $this->parseRecords($conn->response()[2]);
        }
    }

    /**
     * Name the cursor of this statement (isc_dsql_set_cursor_name), for UPDATE ... WHERE CURRENT OF name and
     * DELETE ... WHERE CURRENT OF name. Before or after execute().
     */
    public function setCursorName(string $name): void
    {
        if ($this->handle === -1) {
            throw new \LogicException('The statement has been freed');
        }
        $n = \strlen($name) + 1; // with the terminating zero byte, as fbclient sends it
        $this->conn->ch->write(pack('N3', self::OP_SET_CURSOR, $this->handle, $n) . $name . "\0"
            . str_repeat("\0", (4 - $n % 4) % 4) . pack('N', 0));
        $this->conn->response();
    }

    /**
     * Number of rows changed by the last execute (INSERT, UPDATE, DELETE, MERGE).
     * Costs a round trip unless execute() was called with $wantCount.
     */
    public function affectedRows(): int
    {
        if ($this->affected === null) {
            if ($this->handle === -1) {
                return 0;
            }
            $this->conn->ch->write(pack('N3', self::OP_INFO_SQL, $this->handle, 0) . "\0\0\0\1\x17\0\0\0" . pack('N', 64));
            $this->affected = $this->parseRecords($this->conn->response()[2]);
        }
        return $this->affected;
    }

    private function parseRecords(string $buf): int
    {
        $n = \strlen($buf);
        if ($n < 3 || \ord($buf[0]) !== 0x17) {
            return 0;
        }
        $counts = [13 => 0, 14 => 0, 15 => 0, 16 => 0];
        for ($p = 3; $p + 3 <= $n;) {
            $item = \ord($buf[$p]);
            if ($item === 1) {
                break;
            }
            $ln = \ord($buf[$p + 1]) | (\ord($buf[$p + 2]) << 8);
            $counts[$item] = self::leInt($buf, $p + 3, $ln);
            $p += 3 + $ln;
        }
        if ($this->type === self::TYPE_SELECT || $this->type === self::TYPE_SELECT_FOR_UPD) {
            return $counts[13];
        }
        return $counts[14] + $counts[15] + $counts[16];
    }

    /**
     * @param list<mixed> $params
     * @return array{0:string,1:string} BLR message description and the message
     */
    private function encodeParams(int $tr, array $params): array
    {
        $n = \count($params);
        $blr = "\x05\x02\x04\x00" . pack('v', $n * 2);
        $nullBytes = (($n + 7) >> 3);
        $nulls = array_fill(0, ($nullBytes + 3) & ~3, 0);
        $vals = [];
        foreach ($params as $i => $v) {
            $target = $this->params[$i];
            if ($v === null) {
                $nulls[$i >> 3] |= 1 << ($i & 7);
                $blr .= "\x0e\x00\x00\x07\x00";
                $vals[$i] = '';
                continue;
            }
            if (\is_array($v)) {
                if ($target->type !== Column::SQL_ARRAY) {
                    throw new FirebirdException('Parameter ' . ($i + 1) . ' is of type ' . $target->typeName() . ' and takes no array', [335544569, 335544436], -804, '07006');
                }
                $type = $this->paramArrays[$i] ??= ArrayType::of($this->conn, $tr, $target, 'parameter ' . ($i + 1));
                $v = new BlobId($type->write($tr, $v));
            }
            if (\is_bool($v)) {
                if ($target->type === Column::SQL_BOOLEAN) {
                    $blr .= "\x17\x07\x00";
                    $vals[$i] = $v ? "\x01\0\0\0" : "\0\0\0\0";
                    continue;
                }
                $v = (int) $v;
            }
            if (\is_int($v)) {
                $blr .= "\x10\x00\x07\x00";
                $vals[$i] = Int64::write($v);
                continue;
            }
            if (\is_float($v)) {
                $blr .= "\x1b\x07\x00";
                $vals[$i] = pack('E', $v);
                continue;
            }
            if ($v instanceof BlobId) {
                $blr .= ($target->type === Column::SQL_BLOB ? $target->blobBlr() : "\x09\x00") . "\x07\x00";
                $vals[$i] = $v->id;
                continue;
            }
            if ($v instanceof \DateTimeInterface) {
                $v = self::dateText($v, $target->type);
            } elseif (\is_resource($v)) {
                $v = stream_get_contents($v);
            } elseif (!\is_string($v)) {
                $v = (string) $v;
            }
            $len = \strlen($v);
            if ($target->type === Column::SQL_BLOB || $len > 32765) {
                $blr .= ($target->type === Column::SQL_BLOB ? $target->blobBlr() : "\x09\x00") . "\x07\x00";
                $vals[$i] = $this->conn->writeBlob($tr, $v);
                continue;
            }
            if ($target->type === Column::SQL_TEXT || $target->type === Column::SQL_VARYING) {
                // blr_text2: character set as described for the parameter (so OCTETS stays binary)
                $blr .= "\x0f" . pack('v', $target->subType & 0xFF) . pack('v', $len) . "\x07\x00";
            } else {
                $blr .= "\x0e" . pack('v', $len) . "\x07\x00";
            }
            $vals[$i] = ($len & 3) ? $v . str_repeat("\0", 4 - ($len & 3)) : $v;
        }
        if ($this->conn->protocol < 13) {
            // Firebird 2.5: no bitmap; every value is followed by its null indicator
            $msg = '';
            foreach ($vals as $i => $v) {
                $msg .= $v . ($params[$i] === null ? "\xff\xff\xff\xff" : "\0\0\0\0");
            }
            return [$blr . "\xff\x4c", $msg];
        }
        return [$blr . "\xff\x4c", pack('C*', ...$nulls) . implode('', $vals)];
    }

    // ------------------------------------------------------------------ fetch

    /** The next row as a 0-based list, or null when there are no more rows. */
    public function fetch(): ?array
    {
        if ($this->rowPos >= $this->rowCount) {
            if ($this->eof && $this->type !== self::TYPE_EXEC_PROCEDURE) {
                $this->pastEnd = true;
                return null;
            }
            if ($this->type === self::TYPE_EXEC_PROCEDURE) {
                if ($this->rowPos >= \count($this->rows)) {
                    return null;
                }
                $this->rowCount = \count($this->rows);
            } else {
                $this->conn->ch->write(pack('N2', self::OP_FETCH, $this->handle) . self::xdr($this->outBlr) . pack('N2', 0, $this->fetchSize));
                $this->readBatch();
                if ($this->rowCount === 0) {
                    $this->pastEnd = $this->eof;
                    return null;
                }
            }
        }
        $row = $this->rows[$this->rowPos];
        $this->rows[$this->rowPos++] = null;
        if ($this->blobCols) {
            $fetch = $this->fetchBlobs;
            foreach ($this->blobCols as $i) {
                $v = $row[$i];
                if ($v instanceof BlobId) {
                    if ($fetch) {
                        $row[$i] = $v->data;
                    }
                } elseif ($v !== null) {
                    $row[$i] = $fetch ? $this->conn->readBlob($this->tr, $row[$i]) : new BlobId($row[$i]);
                }
            }
        }
        foreach ($this->arrayCols as $i) {
            if ($row[$i] !== null) {
                $id = new BlobId($row[$i]);
                $row[$i] = $this->fetchArrays ? $this->readArray($i, $id) : $id;
            }
        }
        return $row;
    }

    /** The array with this id, which column $index (counted from 0) returned while $fetchArrays was false. */
    public function readArray(int $index, BlobId $id): array
    {
        if (($this->columns[$index]->type ?? 0) !== Column::SQL_ARRAY) {
            throw new \InvalidArgumentException("Column $index is not an array");
        }
        $type = $this->columnArrays[$index] ??= ArrayType::of($this->conn, $this->tr, $this->columns[$index], 'column ' . ($index + 1));
        return $type->read($this->tr, $id->id, $this);
    }

    /** @return list<array<int,mixed>> all remaining rows */
    public function fetchAll(): array
    {
        $out = [];
        if (!$this->blobCols && !$this->arrayCols && $this->type !== self::TYPE_EXEC_PROCEDURE) {
            // no per-row work: hand out the batches as they are
            while (true) {
                if ($this->rowPos < $this->rowCount) {
                    $out[] = $this->rowPos === 0 ? $this->rows : \array_slice($this->rows, $this->rowPos);
                    $this->rows = [];
                    $this->rowPos = $this->rowCount = 0;
                }
                if ($this->eof) {
                    $this->pastEnd = true;
                    break;
                }
                $this->conn->ch->write(pack('N2', self::OP_FETCH, $this->handle) . self::xdr($this->outBlr) . pack('N2', 0, $this->fetchSize));
                $this->readBatch();
            }
            return $out ? (\count($out) === 1 ? $out[0] : array_merge(...$out)) : [];
        }
        while (($row = $this->fetch()) !== null) {
            $out[] = $row;
        }
        return $out;
    }

    /** True when a cursor is open and rows may remain. */
    /**
     * A date object as the text Firebird reads for a column of this type: fractions to 1/10000 s, and for a zoned
     * type its zone, a region by its name, an offset or an abbreviation as the offset.
     *
     * @internal
     */
    public static function dateText(\DateTimeInterface $v, int $type): string
    {
        $timeOnly = \in_array($type, [Column::SQL_TIME, Column::SQL_TIME_TZ, Column::SQL_TIME_TZ_EX], true);
        $text = $type === Column::SQL_DATE ? $v->format('Y-m-d') : ($timeOnly ? $v->format('H:i:s.u') : $v->format('Y-m-d H:i:s.u'));
        $text = (string) preg_replace('/(\.\d{4})\d\d$/', '$1', $text);
        if (\in_array($type, [Column::SQL_TIME_TZ, Column::SQL_TIMESTAMP_TZ, Column::SQL_TIME_TZ_EX, Column::SQL_TIMESTAMP_TZ_EX], true)) {
            $text .= ' ' . ((json_decode((string) json_encode($v), true)['timezone_type'] ?? 0) === 3 ? $v->format('e') : $v->format('P'));
        }
        return $text;
    }

    public function hasCursor(): bool
    {
        return $this->cursorOpen;
    }

    /** The row before the current one; null when there is none (the position is then before the first row). */
    public function fetchPrior(): ?array
    {
        return $this->scroll(self::FETCH_RELATIVE, -1);
    }

    public function fetchFirst(): ?array
    {
        return $this->scroll(self::FETCH_FIRST, 0);
    }

    public function fetchLast(): ?array
    {
        return $this->scroll(self::FETCH_LAST, 0);
    }

    /** Row number $position, counted from 1, or from the end when negative (-1: the last row). */
    public function fetchAbsolute(int $position): ?array
    {
        return $this->scroll(self::FETCH_ABSOLUTE, $position);
    }

    /** The row $offset rows after the current one, or before it when negative. */
    public function fetchRelative(int $offset): ?array
    {
        return $this->scroll(self::FETCH_RELATIVE, $offset);
    }

    private function scroll(int $operation, int $position): ?array
    {
        if (!$this->scrolling || !$this->cursorOpen) {
            throw new FirebirdException('The cursor is not open, or it was not opened scrollable', [335544569, 335544577], -504, '24000');
        }
        if ($operation === self::FETCH_RELATIVE) {
            // rows are fetched in batches, so the server may be ahead of the caller
            $cached = $this->rowCount - $this->rowPos;
            if ($position > 0 && $position <= $cached) {
                $this->rowPos += $position - 1;
                return $this->fetch();
            }
            if ($position > 0 && $this->eof) {
                $this->rows = [];
                $this->rowPos = $this->rowCount = 0;
                $this->pastEnd = true;
                return null;
            }
            $position -= $cached + ($this->eof && !$this->pastEnd ? 1 : 0);
        }
        $position = max(~0x7FFFFFFF, min(0x7FFFFFFF, $position)); // 32 bits in the protocol
        $this->conn->ch->write(pack('N2', self::OP_FETCH_SCROLL, $this->handle) . self::xdr($this->outBlr)
            . pack('N4', 0, 1, $operation, $position));
        $this->readBatch();
        // without a row the position is after the last row or before the first one
        $this->eof = $this->pastEnd = $this->rowCount === 0
            && ($operation === self::FETCH_LAST || $operation === self::FETCH_FIRST || $position > 0);
        return $this->rowCount === 0 ? null : $this->fetch();
    }

    /** Number of rows of a scrollable cursor. The server has to read all of them to know. */
    public function recordCount(): int
    {
        if (!$this->scrolling || !$this->cursorOpen) {
            throw new FirebirdException('The cursor is not open, or it was not opened scrollable', [335544569, 335544577], -504, '24000');
        }
        $this->conn->ch->write(pack('N3', self::OP_INFO_CURSOR, $this->handle, 0) . "\0\0\0\1\x0a\0\0\0" . pack('N', 32));
        $buf = $this->conn->response()[2];
        if (\strlen($buf) < 3 || \ord($buf[0]) !== 10) {
            throw new FirebirdException('The server did not return the number of rows');
        }
        return self::leInt($buf, 3, \ord($buf[1]) | (\ord($buf[2]) << 8));
    }

    /** Put the BLOBs that came ahead of this row into it. */
    private function withBlobs(array $row): array
    {
        $inline = $this->conn->inlineBlobs;
        if ($inline) {
            $this->conn->inlineBlobs = [];
            foreach ($this->blobCols as $i) {
                if ($row[$i] !== null && isset($inline[$row[$i]])) {
                    $row[$i] = new BlobId($row[$i], $inline[$row[$i]]);
                }
            }
        }
        return $row;
    }

    /** Read the replies to one op_fetch. */
    private function readBatch(): void
    {
        $conn = $this->conn;
        $ch = $conn->ch;
        $rows = [];
        while (true) {
            $op = $conn->nextOp();
            if ($op !== self::OP_FETCH_RESPONSE) {
                $this->eof = true;
                $this->rows = [];
                $this->rowPos = $this->rowCount = 0;
                if ($op === self::OP_RESPONSE) {
                    $conn->parseResponse();
                }
                $ch->close();
                throw new FirebirdException("Protocol error: unexpected operation $op while fetching");
            }
            if ($ch->pos + 8 > \strlen($ch->buf)) {
                $ch->fill(8);
            }
            $status = unpack('N', $ch->buf, $ch->pos)[1];
            $count = unpack('N', $ch->buf, $ch->pos + 4)[1];
            $ch->pos += 8;
            if ($count === 0) {
                if ($status === 100) {
                    $this->eof = true;
                }
                break;
            }
            $rows[] = $this->blobCols ? $this->withBlobs($this->readRow()) : $this->readRow();
        }
        $this->rows = $rows;
        $this->rowPos = 0;
        $this->rowCount = \count($rows);
    }

    /**
     * Firebird 2.5 (protocol 12) sends every value, NULL or not, each followed by its null indicator. The row is
     * rewritten in the form of later protocols (a bitmap, then the values that are not NULL) and decoded as such.
     */
    private function readOldRow(): array
    {
        $ch = $this->conn->ch;
        $nulls = array_fill(0, $this->nullAligned, 0);
        $values = '';
        foreach ($this->kinds as $i => $kind) {
            if ($kind === 1) { // K_VARYING
                if ($ch->pos + 4 > \strlen($ch->buf)) {
                    $ch->fill(4);
                }
                $ln = unpack('N', $ch->buf, $ch->pos)[1];
                $al = 4 + (($ln + 3) & ~3);
            } else {
                $al = ($this->lens[$i] + 3) & ~3;
            }
            if ($ch->pos + $al + 4 > \strlen($ch->buf)) {
                $ch->fill($al + 4);
            }
            $value = substr($ch->buf, $ch->pos, $al);
            $isNull = substr($ch->buf, $ch->pos + $al, 4) !== "\0\0\0\0";
            $ch->pos += $al + 4;
            if ($isNull) {
                $nulls[$i >> 3] |= 1 << ($i & 7);
            } else {
                $values .= $value;
            }
        }
        $saved = [$ch->buf, $ch->pos];
        $ch->buf = pack('C*', ...$nulls) . $values;
        $ch->pos = 0;
        try {
            return $this->decodeRow();
        } finally {
            [$ch->buf, $ch->pos] = $saved;
        }
    }

    /** Decode one row at the channel's read position. */
    private function readRow(): array
    {
        return $this->conn->protocol < 13 ? $this->readOldRow() : $this->decodeRow();
    }

    private function decodeRow(): array
    {
        $ch = $this->conn->ch;
        $buf = &$ch->buf;
        $pos = $ch->pos;
        $end = \strlen($buf);
        $kinds = $this->kinds;
        $lens = $this->lens;

        $n = $this->nullAligned;
        if ($pos + $n > $end) {
            $ch->pos = $pos;
            $ch->fill($n);
            $pos = 0;
            $end = \strlen($buf);
        }
        $nullPos = $pos;
        $nulls = substr($buf, $pos, $this->nullBytes);
        $anyNull = trim($nulls, "\0") !== '';
        $pos += $n;

        $row = [];
        foreach ($kinds as $i => $kind) {
            if ($anyNull && (\ord($nulls[$i >> 3]) >> ($i & 7)) & 1) {
                $row[] = null;
                continue;
            }
            if ($kind === 1) { // K_VARYING
                if ($pos + 4 > $end) {
                    $ch->pos = $pos;
                    $ch->fill(4);
                    $pos = 0;
                    $end = \strlen($buf);
                }
                $ln = unpack('N', $buf, $pos)[1];
                $pos += 4;
                $al = ($ln + 3) & ~3;
                if ($pos + $al > $end) {
                    $ch->pos = $pos;
                    $ch->fill($al);
                    $pos = 0;
                    $end = \strlen($buf);
                }
                $row[] = substr($buf, $pos, $ln);
                $pos += $al;
                continue;
            }
            $ln = $lens[$i];
            $al = ($ln + 3) & ~3;
            if ($pos + $al > $end) {
                $ch->pos = $pos;
                $ch->fill($al);
                $pos = 0;
                $end = \strlen($buf);
            }
            switch ($kind) {
                case 2: // K_INT32
                    $v = unpack('N', $buf, $pos)[1];
                    $row[] = $v > 0x7FFFFFFF ? $v - 0x100000000 : $v;
                    break;
                case 4: // K_INT64
                    // 32-bit PHP: as a decimal string, as pdo_firebird and php-firebird do there
                    $row[] = PHP_INT_SIZE === 8 ? unpack('J', $buf, $pos)[1] : Int64::text($buf, $pos);
                    break;
                case 0: // K_TEXT
                    $row[] = substr($buf, $pos, $ln);
                    break;
                case 7: // K_DOUBLE
                    $row[] = unpack('E', $buf, $pos)[1];
                    break;
                case 10: // K_TIMESTAMP
                    $d = unpack('N2', $buf, $pos);
                    $t = $d[2];
                    if ($d[1] > 0x7FFFFFFF) {
                        $d[1] -= 0x100000000;
                    }
                    $s = intdiv($t, 10000);
                    $v = ($this->dateCache[$d[1]] ?? $this->date($d[1]))
                        . sprintf(' %02d:%02d:%02d', intdiv($s, 3600), intdiv($s, 60) % 60, $s % 60);
                    if ($this->fractionDigits > 0) {
                        $v .= '.' . substr(sprintf('%04d', $t % 10000), 0, $this->fractionDigits);
                    }
                    $row[] = $v;
                    break;
                case 8: // K_DATE
                    $d = unpack('N', $buf, $pos)[1];
                    if ($d > 0x7FFFFFFF) {
                        $d -= 0x100000000;
                    }
                    $row[] = $this->dateCache[$d] ?? $this->date($d);
                    break;
                case 9: // K_TIME
                    $t = unpack('N', $buf, $pos)[1];
                    $s = intdiv($t, 10000);
                    $v = sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s, 60) % 60, $s % 60);
                    if ($this->fractionDigits > 0) {
                        $v .= '.' . substr(sprintf('%04d', $t % 10000), 0, $this->fractionDigits);
                    }
                    $row[] = $v;
                    break;
                case 3: // K_INT32_SCALED
                    $v = unpack('N', $buf, $pos)[1];
                    $row[] = self::scaledInt($v > 0x7FFFFFFF ? $v - 0x100000000 : $v, $this->extra[$i]);
                    break;
                case 5: // K_INT64_SCALED
                    $row[] = Int64::scaled($buf, $pos, $this->extra[$i]);
                    break;
                case 12: // K_BOOLEAN
                    $row[] = $buf[$pos] !== "\0";
                    break;
                case 6: // K_FLOAT
                    $row[] = unpack('G', $buf, $pos)[1];
                    break;
                case 15: // K_TEXT_MB: CHAR(n) of a multi-byte character set arrives padded to n * width bytes
                    $v = rtrim(substr($buf, $pos, $ln), ' ');
                    $n = $this->extra[$i] & 0xFFFF;
                    $chars = Connection::charCount($v, $this->extra[$i] >> 16);
                    $row[] = $chars < $n ? $v . str_repeat(' ', $n - $chars) : $v;
                    break;
                case 16: // K_TIMESTAMP_TZ: UTC date and time, zone id, and with the extended form the offset in minutes
                    $row[] = $this->timestampTz(substr($buf, $pos, $ln));
                    break;
                case 17: // K_TIME_TZ
                    $row[] = $this->timeTz(substr($buf, $pos, $ln));
                    break;
                case 13: // K_INT128
                    $row[] = self::int128(substr($buf, $pos, 16), $this->extra[$i]);
                    break;
                default: // K_BLOB (its id), K_RAW
                    $row[] = substr($buf, $pos, $ln);
            }
            $pos += $al;
        }
        $ch->pos = $pos;
        return $row;
    }

    private function date(int $n): string
    {
        // Modified Julian day number to a calendar date
        $nday = $n + 678882;
        $century = intdiv(4 * $nday - 1, 146097);
        $nday = 4 * $nday - 1 - 146097 * $century;
        $day = intdiv($nday, 4);
        $nday = intdiv(4 * $day + 3, 1461);
        $day = 4 * $day + 3 - 1461 * $nday;
        $day = intdiv($day + 4, 4);
        $month = intdiv(5 * $day - 3, 153);
        $day = 5 * $day - 3 - 153 * $month;
        $day = intdiv($day + 5, 5);
        $year = 100 * $century + $nday;
        if ($month < 10) {
            $month += 3;
        } else {
            $month -= 9;
            $year++;
        }
        if (\count($this->dateCache) > 4096) {
            $this->dateCache = [];
        }
        return $this->dateCache[$n] = sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * A TIMESTAMP, or a time or time stamp with a time zone, from its bytes on the wire.
     *
     * @internal for ArrayType
     */
    public function dateTime(string $raw, bool $date, bool $zone): string
    {
        if ($zone) {
            return $date ? $this->timestampTz($raw) : $this->timeTz($raw);
        }
        [, $day, $ticks] = unpack('N2', $raw);
        $s = intdiv($ticks, 10000);
        return $this->date($day > 0x7FFFFFFF ? $day - 0x100000000 : $day)
            . sprintf(' %02d:%02d:%02d', intdiv($s, 3600), intdiv($s, 60) % 60, $s % 60)
            . ($this->fractionDigits > 0 ? '.' . substr(sprintf('%04d', $ticks % 10000), 0, $this->fractionDigits) : '');
    }

    private function timestampTz(string $raw): string
    {
        $d = unpack('N4', $raw . "\0\0\0\0");
        $zone = $d[3] & 0xFFFF;
        $day = $d[1] > 0x7FFFFFFF ? $d[1] - 0x100000000 : $d[1];
        $ticks = $d[2];
        if (\strlen($raw) >= 16) {
            $offset = $d[4] & 0xFFFF;
            $offset = $offset > 0x7FFF ? $offset - 0x10000 : $offset;
        } elseif ($zone <= 2878) {
            $offset = $zone - 1439;
        } else {
            // no offset from the server: ask PHP's time zone database
            try {
                $utc = new \DateTimeImmutable($this->date($day) . sprintf(' %02d:%02d:%02d', intdiv($ticks, 36000000), intdiv($ticks, 600000) % 60, intdiv($ticks, 10000) % 60), new \DateTimeZone('UTC'));
                $offset = intdiv((new \DateTimeZone(Connection::timeZoneName($zone)))->getOffset($utc), 60);
            } catch (\Throwable $e) {
                $offset = 0;
            }
        }
        $ticks += $offset * 600000;
        if ($ticks < 0) {
            $ticks += 864000000;
            $day--;
        } elseif ($ticks >= 864000000) {
            $ticks -= 864000000;
            $day++;
        }
        $s = intdiv($ticks, 10000);
        $v = ($this->dateCache[$day] ?? $this->date($day)) . sprintf(' %02d:%02d:%02d', intdiv($s, 3600), intdiv($s, 60) % 60, $s % 60);
        if ($this->fractionDigits > 0) {
            $v .= '.' . substr(sprintf('%04d', $ticks % 10000), 0, $this->fractionDigits);
        }
        return $v . ' ' . Connection::timeZoneName($zone);
    }

    private function timeTz(string $raw): string
    {
        $d = unpack('N3', $raw . "\0\0\0\0");
        $zone = $d[2] & 0xFFFF;
        $ticks = $d[1];
        if (\strlen($raw) >= 12) {
            $offset = $d[3] & 0xFFFF;
            $offset = $offset > 0x7FFF ? $offset - 0x10000 : $offset;
        } elseif ($zone <= 2878) {
            $offset = $zone - 1439;
        } else {
            try {
                // Firebird resolves a region for a time without a date on 2020-01-01
                $utc = new \DateTimeImmutable('2020-01-01 00:00:00', new \DateTimeZone('UTC'));
                $offset = intdiv((new \DateTimeZone(Connection::timeZoneName($zone)))->getOffset($utc), 60);
            } catch (\Throwable $e) {
                $offset = 0;
            }
        }
        $ticks = (($ticks + $offset * 600000) % 864000000 + 864000000) % 864000000;
        $s = intdiv($ticks, 10000);
        $v = sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s, 60) % 60, $s % 60);
        if ($this->fractionDigits > 0) {
            $v .= '.' . substr(sprintf('%04d', $ticks % 10000), 0, $this->fractionDigits);
        }
        return $v . ' ' . Connection::timeZoneName($zone);
    }

    /** An integer and a count of decimal places as a decimal string. */
    /** @internal an integer with $places decimal places, as a decimal string */
    public static function scaledInt(int $v, int $places): string
    {
        if ($places <= 0) {
            return $v . str_repeat('0', -$places);
        }
        if ($v < 0) {
            $s = substr((string) $v, 1);
            $sign = '-';
        } else {
            $s = (string) $v;
            $sign = '';
        }
        $ln = \strlen($s);
        if ($ln <= $places) {
            $s = str_repeat('0', $places - $ln + 1) . $s;
            $ln = $places + 1;
        }
        return $sign . substr($s, 0, $ln - $places) . '.' . substr($s, $ln - $places);
    }

    /** @internal a big-endian two's complement 128-bit integer as a decimal string */
    public static function int128(string $bytes, int $places): string
    {
        $neg = (\ord($bytes[0]) & 0x80) !== 0;
        if ($neg) {
            $bytes = ~$bytes;
        }
        $limbs = array_values(unpack('n8', $bytes));
        if ($neg) {
            for ($i = 7; $i >= 0; $i--) {
                if (++$limbs[$i] <= 0xFFFF) {
                    break;
                }
                $limbs[$i] = 0;
            }
        }
        $digits = '';
        while (true) {
            $rem = 0;
            $zero = true;
            for ($i = 0; $i < 8; $i++) {
                $cur = ($rem << 16) | $limbs[$i];
                $limbs[$i] = intdiv($cur, 10000);
                $rem = $cur % 10000;
                if ($limbs[$i] !== 0) {
                    $zero = false;
                }
            }
            if ($zero) {
                $digits = $rem . $digits;
                break;
            }
            $digits = sprintf('%04d', $rem) . $digits;
        }
        if ($places > 0) {
            $ln = \strlen($digits);
            if ($ln <= $places) {
                $digits = str_repeat('0', $places - $ln + 1) . $digits;
                $ln = $places + 1;
            }
            $digits = substr($digits, 0, $ln - $places) . '.' . substr($digits, $ln - $places);
        }
        return ($neg ? '-' : '') . $digits;
    }

    // ------------------------------------------------------------------ close

    /** Close the cursor, if one is open; the statement stays prepared. */
    public function closeCursor(): void
    {
        $this->rows = [];
        $this->rowPos = $this->rowCount = 0;
        $this->eof = true;
        if ($this->cursorOpen && $this->handle !== -1 && $this->conn->isOpen()) {
            $this->conn->ch->write(pack('N3', self::OP_FREE_STATEMENT, $this->handle, 1));
            $this->conn->lazy++;
        }
        $this->cursorOpen = false;
    }

    /**
     * Tell the statement that its transaction ended: the server has closed the cursor.
     *
     * @internal
     */
    public function cursorGone(): void
    {
        $this->cursorOpen = false;
        $this->eof = true;
    }

    /** Free the statement on the server. */
    public function free(): void
    {
        if ($this->handle !== -1) {
            $h = $this->handle;
            $this->handle = -1;
            $this->cursorOpen = false;
            $this->rows = [];
            if ($this->conn->isOpen()) {
                $this->conn->ch->write(pack('N3', self::OP_FREE_STATEMENT, $h, 2));
                $this->conn->lazy++;
            }
        }
    }
}
