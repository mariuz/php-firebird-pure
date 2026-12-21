<?php

declare(strict_types=1);

namespace FirebirdPure\Wire;

use FirebirdPure\FirebirdException;

/**
 * The TCP connection: buffered output, a read buffer the parsers index directly,
 * the optional wire compression and the optional wire encryption (data is compressed first, then encrypted).
 *
 * @internal
 */
final class Channel
{
    /** Read buffer. Parsers read from $buf at $pos and call fill() when they need more. */
    public string $buf = '';
    public int $pos = 0;

    /** @var resource|null */
    private $sock;
    private string $out = '';
    private ?Cipher $enc = null;
    private ?Cipher $dec = null;
    private ?\DeflateContext $deflate = null;
    private ?\InflateContext $inflate = null;
    /** seconds to wait for data, 0 for no limit */
    private float $timeout;
    /** a flush() is writing; urgent bytes wait until it is done, so that they never land inside a packet */
    private bool $flushing = false;
    private string $urgent = '';

    public function __construct(string $host, int $port, float $timeout)
    {
        $this->timeout = $timeout;
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(
            'tcp://' . (str_contains($host, ':') && $host[0] !== '[' ? "[$host]" : $host) . ':' . $port,
            $errno,
            $errstr,
            $timeout > 0 ? $timeout : (float) ini_get('default_socket_timeout')
        );
        if ($sock === false) {
            throw new FirebirdException(
                "Unable to complete network request to host \"$host\" port $port: $errstr",
                [335544721],
                -902,
                '08006'
            );
        }
        stream_set_blocking($sock, true);
        if ($timeout > 0) {
            stream_set_timeout($sock, (int) $timeout, (int) (($timeout - (int) $timeout) * 1e6));
        } else {
            stream_set_timeout($sock, 86400 * 365);
        }
        if (\function_exists('socket_import_stream') && \defined('TCP_NODELAY')) {
            $raw = @socket_import_stream($sock);
            if ($raw) {
                @socket_set_option($raw, SOL_TCP, TCP_NODELAY, 1);
            }
        } elseif (\PHP_VERSION_ID >= 70100) {
            // tcp_nodelay is a context option; set it when the sockets extension is missing
            @stream_context_set_option($sock, 'socket', 'tcp_nodelay', true);
        }
        stream_set_read_buffer($sock, 0);
        stream_set_write_buffer($sock, 0);
        $this->sock = $sock;
    }

    public function isOpen(): bool
    {
        return $this->sock !== null;
    }

    public function setCiphers(Cipher $enc, Cipher $dec): void
    {
        $this->enc = $enc;
        $this->dec = $dec;
    }

    public function isEncrypted(): bool
    {
        return $this->enc !== null;
    }

    /** Switch zlib compression on for everything sent and received from now on, including bytes already received and not read. */
    public function startCompression(): void
    {
        $this->flush();
        $this->deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $this->inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
        $rest = substr($this->buf, $this->pos);
        $this->buf = $rest === '' ? '' : $this->inflate($rest);
        $this->pos = 0;
    }

    private function inflate(string $data): string
    {
        $out = @inflate_add($this->inflate, $data, ZLIB_SYNC_FLUSH);
        if ($out === false) {
            $this->close();
            throw $this->lost('the compressed data from the server is damaged');
        }
        return $out;
    }

    /**
     * Send bytes now, ahead of anything queued and not sent yet (op_cancel). Safe to call from a signal
     * handler: when the handler interrupted a flush(), the bytes follow as soon as that flush() is done.
     */
    public function sendUrgent(string $bytes): void
    {
        if ($this->sock === null) {
            throw $this->lost('connection is closed');
        }
        $this->urgent .= $bytes;
        if (!$this->flushing) {
            $this->flushing = true;
            try {
                $this->sendUrgentNow();
            } finally {
                $this->flushing = false;
            }
        }
    }

    private function sendUrgentNow(): void
    {
        while ($this->urgent !== '') {
            $data = $this->urgent;
            $this->urgent = '';
            $this->send($data);
        }
    }

    /** Queue bytes; they go out on the next flush() or read. */
    public function write(string $bytes): void
    {
        $this->out .= $bytes;
    }

    public function flush(): void
    {
        $data = $this->out;
        if ($data === '') {
            return;
        }
        $this->out = '';
        if ($this->sock === null) {
            throw $this->lost('connection is closed');
        }
        $this->flushing = true;
        try {
            $this->send($data);
            $this->sendUrgentNow();
        } finally {
            $this->flushing = false;
        }
    }

    /** Compress, encrypt and write; the caller has set $flushing. */
    private function send(string $data): void
    {
        if ($this->deflate !== null) {
            $data = deflate_add($this->deflate, $data, ZLIB_SYNC_FLUSH);
        }
        if ($this->enc !== null) {
            $data = $this->enc->process($data);
        }
        $len = \strlen($data);
        $done = 0;
        while ($done < $len) {
            $n = @fwrite($this->sock, $done === 0 ? $data : substr($data, $done));
            if ($n === false || $n === 0) {
                $this->close();
                throw $this->lost('error writing data to the connection');
            }
            $done += $n;
        }
    }

    /** Make at least $n unread bytes available in $buf (compacts the buffer, so re-read $pos). */
    public function fill(int $n): void
    {
        if ($this->out !== '') {
            $this->flush();
        }
        if ($this->pos > 0) {
            $this->buf = $this->pos >= \strlen($this->buf) ? '' : substr($this->buf, $this->pos);
            $this->pos = 0;
        }
        if ($this->sock === null) {
            throw $this->lost('connection is closed');
        }
        // With async signals on (pcntl_async_signals), wait in stream_select(): unlike a blocking read it
        // returns when a signal arrives, so a handler can run, for example one that calls Connection::cancel().
        $selectWait = \function_exists('pcntl_async_signals') && pcntl_async_signals();
        while (($have = \strlen($this->buf)) < $n) {
            if ($selectWait) {
                $this->waitForData();
            }
            $chunk = @fread($this->sock, max(65536, $n - $have));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->sock);
                $this->close();
                throw $this->lost(!empty($meta['timed_out']) ? 'timeout reading data from the connection' : 'error reading data from the connection');
            }
            if ($this->dec !== null) {
                $chunk = $this->dec->process($chunk);
            }
            $this->buf .= $this->inflate !== null ? $this->inflate($chunk) : $chunk;
        }
    }

    /**
     * Whether unread data is there or arrives within $seconds (null: wait as long as it takes, 0: do not wait).
     * A signal ends the wait early with false.
     */
    public function waitReadable(?float $seconds): bool
    {
        if ($this->pos < \strlen($this->buf)) {
            return true;
        }
        if ($this->sock === null) {
            throw $this->lost('connection is closed');
        }
        $r = [$this->sock];
        $w = $e = null;
        $ready = @stream_select($r, $w, $e, $seconds === null ? null : (int) $seconds, $seconds === null ? null : (int) round(($seconds - (int) $seconds) * 1e6));
        return $ready > 0;
    }

    private function waitForData(): void
    {
        $deadline = $this->timeout > 0 ? microtime(true) + $this->timeout : null;
        while (true) {
            if ($this->sock === null) {
                throw $this->lost('connection is closed');
            }
            $r = [$this->sock];
            $w = $e = null;
            $left = $deadline === null ? null : max(0.0, $deadline - microtime(true));
            $ready = @stream_select($r, $w, $e, $left === null ? null : (int) $left, $left === null ? null : (int) (($left - (int) $left) * 1e6));
            if ($ready > 0) {
                return;
            }
            if ($ready === 0 && $deadline !== null && microtime(true) >= $deadline) {
                $this->close();
                throw $this->lost('timeout reading data from the connection');
            }
            // false: interrupted by a signal, whose handler has run by now; wait again
        }
    }

    public function readInt(): int
    {
        if ($this->pos + 4 > \strlen($this->buf)) {
            $this->fill(4);
        }
        $v = unpack('N', $this->buf, $this->pos)[1];
        $this->pos += 4;
        return $v > 0x7FFFFFFF ? $v - 0x100000000 : $v;
    }

    /** Read $n bytes followed by padding to a multiple of four. */
    public function readBytes(int $n): string
    {
        $aligned = ($n + 3) & ~3;
        if ($this->pos + $aligned > \strlen($this->buf)) {
            $this->fill($aligned);
        }
        $v = substr($this->buf, $this->pos, $n);
        $this->pos += $aligned;
        return $v;
    }

    /** Read a length-prefixed, padded byte string. */
    public function readBuffer(): string
    {
        return $this->readBytes($this->readInt());
    }

    public function close(): void
    {
        if ($this->sock !== null) {
            @fclose($this->sock);
            $this->sock = null;
        }
        $this->out = '';
    }

    private function lost(string $what): FirebirdException
    {
        return new FirebirdException("Error: $what", [335544726], -902, '08006');
    }
}
