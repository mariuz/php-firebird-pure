<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * Many executions of one statement in a few round trips: the batch API of Firebird 4 and later.
 *
 *     $batch = $c->batch($tr, 'insert into t (id, name) values (?, ?)');
 *     foreach ($rows as $row) {
 *         $batch->add($row);
 *     }
 *     $result = $batch->execute($tr);     // BatchResult
 *     $batch->close();
 *
 * add() collects rows and sends them in chunks; the server keeps them and runs nothing before execute().
 * After execute() the batch is empty and can be filled again.
 *
 * All rows of a batch travel in one format, made from the parameters as the server describes them, so
 * unlike with Statement::execute() a string longer than its parameter is refused by add().
 */
final class Batch
{
    private const OP_PING = 93;
    private const OP_BATCH_CREATE = 99;
    private const OP_BATCH_MSG = 100;
    private const OP_BATCH_EXEC = 101;
    private const OP_BATCH_RLS = 102;
    private const OP_BATCH_CS = 103;
    private const OP_BATCH_REGBLOB = 104;
    private const OP_BATCH_BLOB_STREAM = 105;
    private const OP_BATCH_SYNC = 110;

    private const TAG_MULTIERROR = 1;
    private const TAG_RECORD_COUNTS = 2;
    private const TAG_BUFFER_BYTES_SIZE = 3;
    private const TAG_BLOB_POLICY = 4;
    private const TAG_DETAILED_ERRORS = 5;
    private const BLOB_STREAM = 3;

    /** The largest buffer the server grants */
    private const MAX_BUFFER = 268435456;
    /** Send what has been collected once it takes this many bytes on the wire ... */
    private const CHUNK_BYTES = 262144;
    /** ... or this many in the server's unpacked form */
    private const CHUNK_UNPACKED = 4194304;

    private const CS_UTF8 = 4;

    // how a parameter is encoded
    private const K_STRING = 0;   // numbers, dates, booleans: as text, the server converts them
    private const K_TEXT = 1;
    private const K_DOUBLE = 2;
    private const K_BLOB = 3;

    private Connection $conn;
    private Statement $st;
    private string $blr;
    private string $paramBlock;
    /** @var int[] K_* of each parameter */
    private array $kinds = [];
    /** @var int[] longest string of each parameter, in bytes */
    private array $limits = [];
    /** @var array<int,bool> parameters that take UTF-8 */
    private array $utf8 = [];
    private int $messageLength = 0;
    private int $nullBytes;
    /** Rows collected here and not sent yet, encoded */
    private string $messages = '';
    private int $count = 0;
    private int $chunkRows;
    /** Rows sent and not executed yet */
    private int $sent = 0;
    private string $blobs = '';
    private int $blobLength = 0;
    /** requests registering existing BLOBs, and their number */
    private string $registrations = '';
    private int $registered = 0;
    private int $lastBlobId = 0;
    /** the server has an open batch */
    private bool $open = false;
    private bool $multiError;

    /**
     * @internal use Connection::batch()
     * @param array<string,mixed> $options
     */
    public function __construct(Connection $conn, int $tr, string $sql, array $options = [])
    {
        if ($conn->protocol < 16) {
            throw new FirebirdException('Batches need Firebird 4 or later', [335544378], -901, '0A000');
        }
        if ($unknown = array_diff(array_keys($options), ['multiError', 'recordCounts', 'detailedErrors', 'bufferSize'])) {
            throw new \InvalidArgumentException('Unknown batch option: ' . implode(', ', $unknown));
        }
        $this->conn = $conn;
        $this->multiError = (bool) ($options['multiError'] ?? false);
        $this->st = $conn->prepare($tr, $sql);
        switch ($this->st->type) {
            case Statement::TYPE_INSERT:
            case Statement::TYPE_UPDATE:
            case Statement::TYPE_DELETE:
            case Statement::TYPE_EXEC_PROCEDURE:
                break;
            default:
                $this->st->free();
                throw new FirebirdException('Invalid type of statement used in batch', [335545185], -901, '07003');
        }
        if ($this->st->columns) {
            // the server would take most of these, report success and store nothing
            $this->st->free();
            throw new FirebirdException(
                "Invalid type of statement used in batch\na statement that returns values (RETURNING, output parameters) cannot run in a batch",
                [335545185],
                -901,
                '07003'
            );
        }
        if (!$this->st->params) {
            $this->st->free();
            throw new FirebirdException('Statement used in batch must have parameters', [335545186], -901, '07001');
        }
        $this->describe();
        $this->nullBytes = (((\count($this->kinds) + 7) >> 3) + 3) & ~3;
        $this->chunkRows = max(1, intdiv(self::CHUNK_UNPACKED, $this->messageLength + 8));

        // version, then tag, 4-byte length, value
        $int = static fn (int $tag, int $v): string => \chr($tag) . pack('V2', 4, $v);
        $this->paramBlock = "\x01"
            . $int(self::TAG_MULTIERROR, (int) $this->multiError)
            . $int(self::TAG_RECORD_COUNTS, (int) ($options['recordCounts'] ?? true))
            . $int(self::TAG_BUFFER_BYTES_SIZE, (int) ($options['bufferSize'] ?? self::MAX_BUFFER));
        if (\in_array(self::K_BLOB, $this->kinds, true)) {
            $this->paramBlock .= $int(self::TAG_BLOB_POLICY, self::BLOB_STREAM);
        }
        if (isset($options['detailedErrors'])) {
            $this->paramBlock .= $int(self::TAG_DETAILED_ERRORS, (int) $options['detailedErrors']);
        }
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (\Throwable $e) {
        }
    }

    /** Choose the format of the rows, and compute the length the server gives such a message in memory. */
    private function describe(): void
    {
        $blr = "\x05\x02\x04\x00" . pack('v', \count($this->st->params) * 2);
        $offset = 0;
        foreach (array_values($this->st->params) as $i => $p) {
            $limit = 0;
            switch ($p->type) {
                case Column::SQL_ARRAY:
                    throw new FirebirdException('A batch cannot store arrays (parameter ' . ($i + 1) . '); use Statement::execute()', [335544378], -901, '0A000');
                case Column::SQL_BLOB:
                    $kind = self::K_BLOB;
                    $blr .= $p->blobBlr();
                    $offset = (($offset + 3) & ~3) + 8;
                    break;
                case Column::SQL_FLOAT:
                case Column::SQL_DOUBLE:
                case Column::SQL_D_FLOAT:
                    $kind = self::K_DOUBLE;
                    $blr .= "\x1b";
                    $offset = (($offset + 7) & ~7) + 8;
                    break;
                case Column::SQL_TEXT:
                case Column::SQL_VARYING:
                    // blr_varying2 with the character set of the parameter (so OCTETS stays binary)
                    $kind = self::K_TEXT;
                    $limit = $p->length;
                    $blr .= "\x26" . pack('v2', $p->subType & 0xFF, $limit);
                    $offset = (($offset + 1) & ~1) + 2 + $limit;
                    break;
                default:
                    $kind = self::K_STRING;
                    $limit = 80;    // blr_varying; room for a timestamp with a time zone name
                    $blr .= "\x25" . pack('v', $limit);
                    $offset = (($offset + 1) & ~1) + 2 + $limit;
            }
            $blr .= "\x07\x00";     // the NULL indicator, a short
            $offset = (($offset + 1) & ~1) + 2;
            $charset = $kind === self::K_TEXT ? $p->subType : ($kind === self::K_BLOB && $p->subType === 1 ? $p->scale : 0);
            $this->utf8[$i] = ($charset & 0xFF) === self::CS_UTF8;
            $this->kinds[$i] = $kind;
            $this->limits[$i] = $limit;
        }
        $this->blr = $blr . "\xff\x4c";
        $this->messageLength = $offset;
    }

    /**
     * Add a row: one value per parameter, in order. BLOB parameters take a string, a stream or a BlobId.
     *
     * @param array<int,mixed> $params
     */
    public function add(array $params): void
    {
        if ($this->st->handle() === -1) {
            throw new FirebirdException('The batch has been closed', [335545159], -901, 'HY000');
        }
        $n = \count($this->kinds);
        if (\count($params) !== $n) {
            throw new FirebirdException(
                "Dynamic SQL Error\nSQL error code = -804\nIncorrect values within SQLDA structure\nthe statement has $n parameters, " . \count($params) . ' given',
                [335544569, 335544436, 335544583],
                -804,
                '07002'
            );
        }
        $nulls = array_fill(0, $this->nullBytes, 0);
        $values = '';
        $blobs = [];
        $i = 0;
        foreach ($params as $v) {
            $kind = $this->kinds[$i];
            if (\is_resource($v)) {
                $v = stream_get_contents($v);
            }
            if ($v === null) {
                $nulls[$i >> 3] |= 1 << ($i & 7);
            } elseif ($kind === self::K_BLOB) {
                if (!$v instanceof BlobId) {
                    $v = (string) $v;
                    if ($this->utf8[$i]) {
                        self::checkUtf8($v, $i);
                    }
                }
                $blobs[] = $v;
                $values .= pack('J', $this->lastBlobId + \count($blobs));
            } elseif ($kind === self::K_DOUBLE) {
                if (\is_string($v) && !is_numeric(trim($v))) {
                    throw new FirebirdException("conversion error from string \"$v\"", [335544334], -413, '22018');
                }
                $values .= pack('E', (float) $v);
            } else {
                if (!\is_string($v)) {
                    $v = $this->toString($v, $this->st->params[$i]->type);
                }
                $len = \strlen($v);
                if ($len > $this->limits[$i]) {
                    throw self::tooLong($i, $this->limits[$i], 'bytes', $len);
                }
                if ($this->utf8[$i]) {
                    self::checkUtf8($v, $i);
                    // the declared length is in characters, the described one is four times that
                    $max = $this->limits[$i] >> 2;
                    if ($len > $max && ($chars = \strlen(preg_replace('/[\x80-\xBF]+/', '', $v))) > $max) {
                        throw self::tooLong($i, $max, 'characters', $chars);
                    }
                }
                $values .= pack('N', $len) . $v;
                if ($len & 3) {
                    $values .= str_repeat("\0", 4 - ($len & 3));
                }
            }
            $i++;
        }
        // nothing can fail in this row any more
        foreach ($blobs as $blob) {
            $id = pack('J', ++$this->lastBlobId);
            if ($blob instanceof BlobId) {
                $this->registrations .= pack('N2', self::OP_BATCH_REGBLOB, $this->st->handle()) . $blob->id . $id;
                $this->registered++;
            } else {
                $len = \strlen($blob);
                // the length counts padding to 4 that does not travel
                $this->blobs .= $id . pack('N2', $len, 0) . $blob;
                $this->blobLength += 16 + (($len + 3) & ~3);
            }
        }
        $this->messages .= pack('C*', ...$nulls) . $values;
        if (++$this->count >= $this->chunkRows
            || \strlen($this->messages) + \strlen($this->blobs) + \strlen($this->registrations) >= self::CHUNK_BYTES) {
            $this->send();
        }
    }

    /*
     * After the first row of a batch, Firebird 4 and 5 store text that is too long for its column or is not valid
     * UTF-8 (Firebird 6: the latter in BLOBs), where a single execute fails. So it is checked here.
     */

    private static function checkUtf8(string $v, int $i): void
    {
        if (!preg_match('//u', $v)) {
            throw new FirebirdException("Malformed string\nparameter " . ($i + 1) . ' is not valid UTF-8', [335544849], -104, '22000');
        }
    }

    private static function tooLong(int $i, int $limit, string $unit, int $given): FirebirdException
    {
        return new FirebirdException(
            "arithmetic exception, numeric overflow, or string truncation\nstring right truncation\nparameter "
                . ($i + 1) . " takes $limit $unit, $given given",
            [335544321, 335544914],
            -802,
            '22001'
        );
    }

    private function toString(mixed $v, int $type): string
    {
        if (\is_bool($v)) {
            return $type === Column::SQL_BOOLEAN ? ($v ? 'TRUE' : 'FALSE') : ($v ? '1' : '0');
        }
        if (\is_float($v)) {
            return var_export($v, true);    // all digits, whatever the "precision" setting
        }
        if ($v instanceof \DateTimeInterface) {
            $v = $type === Column::SQL_DATE ? $v->format('Y-m-d')
                : ($type === Column::SQL_TIME ? $v->format('H:i:s.u') : $v->format('Y-m-d H:i:s.u'));
            return preg_replace('/(\.\d{4})\d\d$/', '$1', $v);
        }
        return (string) $v;
    }

    /** Number of rows added since the last execute(). */
    public function count(): int
    {
        return $this->sent + $this->count;
    }

    /** The requests that carry what has been collected; $replies is raised by the number of replies they get. */
    private function takeRequests(int &$replies): string
    {
        $h = $this->st->handle();
        $out = $this->registrations;
        $replies += $this->registered;
        if ($this->blobLength > 0) {
            $out .= pack('N3', self::OP_BATCH_BLOB_STREAM, $h, $this->blobLength) . $this->blobs;
            $replies++;
        }
        if ($this->count > 0) {
            $out .= pack('N3', self::OP_BATCH_MSG, $h, $this->count) . $this->messages;
            $replies++;
        }
        $this->sent += $this->count;
        $this->messages = $this->blobs = $this->registrations = '';
        $this->count = $this->blobLength = $this->registered = 0;
        return $out;
    }

    /** The server holds back its replies to batch requests until one like this comes. */
    private function sync(): string
    {
        return pack('N', $this->conn->protocol >= 17 ? self::OP_BATCH_SYNC : self::OP_PING);
    }

    private function openOnServer(): void
    {
        if (!$this->open) {
            $this->conn->ch->write(pack('N3', self::OP_BATCH_CREATE, $this->st->handle(), \strlen($this->blr)) . $this->blr
                . str_repeat("\0", -\strlen($this->blr) & 3)
                . pack('N2', $this->messageLength, \strlen($this->paramBlock)) . $this->paramBlock
                . str_repeat("\0", -\strlen($this->paramBlock) & 3) . $this->sync());
            $this->readReplies(1, true);
            $this->open = true;
        }
    }

    /** Read all replies, then throw the first error among them. */
    private function readReplies(int $n, bool $sync): void
    {
        $error = null;
        for ($n += (int) $sync; $n > 0; $n--) {
            try {
                $this->conn->response();
            } catch (FirebirdException $e) {
                if (!$this->conn->isOpen()) {
                    throw $e;
                }
                $error ??= $e;
            }
        }
        if ($error !== null) {
            throw $error;
        }
    }

    private function send(): void
    {
        $this->openOnServer();
        $replies = 0;
        $this->conn->ch->write($this->takeRequests($replies) . $this->sync());
        try {
            $this->readReplies($replies, true);
        } catch (FirebirdException $e) {
            $this->cancel();
            throw $e;
        }
    }

    /**
     * Run the statement once for each row added.
     *
     * Without the option "multiError" the server stops at the first row that fails, and a BatchException
     * is thrown; the rows before it stay done in the transaction. With it the other rows are still run and
     * the errors are in the result.
     */
    public function execute(int $tr): BatchResult
    {
        if ($this->st->handle() === -1) {
            throw new FirebirdException('The batch has been closed', [335545159], -901, 'HY000');
        }
        if ($this->count() === 0) {
            return new BatchResult(0, [], []);
        }
        $this->openOnServer();
        $conn = $this->conn;
        $replies = 0;
        $conn->ch->write($this->takeRequests($replies) . pack('N3', self::OP_BATCH_EXEC, $this->st->handle(), $tr));
        $error = null;
        try {
            $this->readReplies($replies, false);
        } catch (FirebirdException $e) {
            if (!$conn->isOpen()) {
                throw $e;
            }
            $error = $e;
        }
        $result = null;
        try {
            $op = $conn->nextOp();
            if ($op === self::OP_BATCH_CS) {
                $result = $this->readResult();
            } elseif ($op === 9) {
                $conn->parseResponse();     // an error of the batch as a whole
                throw new FirebirdException('Protocol error: a batch was executed without a result');
            } else {
                $conn->ch->close();
                throw new FirebirdException("Protocol error: unexpected operation $op after op_batch_exec");
            }
        } catch (FirebirdException $e) {
            if (!$conn->isOpen()) {
                throw $e;
            }
            $error ??= $e;
        }
        if ($error !== null) {
            $this->cancel();
            throw $error;
        }
        $this->sent = 0;
        $this->lastBlobId = 0;
        if (!$this->multiError && $result->errors) {
            throw new BatchException($result);
        }
        return $result;
    }

    private function readResult(): BatchResult
    {
        $ch = $this->conn->ch;
        $h = unpack('N5', $ch->readBytes(20));
        $counts = [];
        if ($h[3] > 0) {
            foreach (unpack('N*', $ch->readBytes(4 * $h[3])) as $v) {
                $counts[] = $v >= 0x80000000 ? $v - 0x100000000 : $v;
            }
        }
        $errors = [];
        for ($i = 0; $i < $h[4]; $i++) {
            $row = $ch->readInt();
            $errors[$row] = $this->conn->readStatus() ?? new FirebirdException('The row failed');
        }
        for ($i = 0; $i < $h[5]; $i++) {
            $errors[$ch->readInt()] = null;
        }
        ksort($errors);
        return new BatchResult($h[2], $counts, $errors);
    }

    /** Forget the rows added since the last execute(). */
    public function cancel(): void
    {
        $this->messages = $this->blobs = $this->registrations = '';
        $this->count = $this->blobLength = $this->registered = $this->sent = $this->lastBlobId = 0;
        if ($this->open) {
            $this->open = false;
            if ($this->conn->isOpen()) {
                $this->conn->ch->write(pack('N2', self::OP_BATCH_RLS, $this->st->handle()));
                $this->conn->lazy++;
            }
        }
    }

    /** Free the batch and its statement on the server. Rows not executed are lost. */
    public function close(): void
    {
        if (isset($this->st) && $this->st->handle() !== -1) {
            $this->cancel();
            $this->st->free();
        }
    }
}
