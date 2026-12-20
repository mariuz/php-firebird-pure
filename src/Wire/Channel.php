<?php

declare(strict_types=1);

namespace FirebirdPure\Wire;

use FirebirdPure\FirebirdException;

/**
 * The TCP connection: buffered output, a read buffer the parsers index directly,
 * and the optional wire encryption.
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

    public function __construct(string $host, int $port, float $timeout)
    {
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
        while (($have = \strlen($this->buf)) < $n) {
            $chunk = @fread($this->sock, max(65536, $n - $have));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->sock);
                $this->close();
                throw $this->lost(!empty($meta['timed_out']) ? 'timeout reading data from the connection' : 'error reading data from the connection');
            }
            $this->buf .= $this->dec !== null ? $this->dec->process($chunk) : $chunk;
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
