<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * A set of event names this connection listens to (POST_EVENT in PSQL). Made by Connection::listen().
 *
 *   $ev = $connection->listen(['order_added', 'stock_low']);
 *   while (($posted = $ev->wait(30.0)) !== null) {
 *       // ['order_added' => 2]: posted twice (in committed transactions) since the last report
 *   }
 *   $ev->close();
 *
 * Counts start when listen() returns: posts committed before that are not reported. The server sends
 * notifications on a second connection, which the driver reads only inside wait() and poll().
 */
final class Events
{
    /** @var list<string> */
    public readonly array $names;
    /** @var array<string,int> the counts the server reported last */
    private array $counts;
    private int $id;
    private bool $open = false;

    /** @param list<string> $names */
    public function __construct(private Connection $conn, array $names)
    {
        $names = array_values(array_unique(array_map('strval', $names)));
        if ($names === [] || \count($names) > 15) {
            throw new \InvalidArgumentException('Between 1 and 15 event names are needed');
        }
        foreach ($names as $n) {
            if ($n === '' || \strlen($n) > 127) {
                throw new \InvalidArgumentException("Event names must have 1 to 127 bytes, '$n' has " . \strlen($n));
            }
        }
        $this->names = $names;
        $this->counts = array_fill_keys($names, 0);
        $this->id = $conn->newEventId();
        // Registered with counts of zero, the server answers at once with the current counts (1 for an event
        // nobody has posted yet). That answer is the starting point; posts are counted from there.
        $conn->queEvents($this->epb(), $this->id);
        $this->open = true;
        $deadline = microtime(true) + 30;
        while (!isset($conn->eventNotices[$this->id])) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                $this->close();
                throw new FirebirdException('The server did not confirm the event registration', [335544726], -902, '08006');
            }
            $conn->readEvents($left);
        }
        $this->take();
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (\Throwable $e) {
        }
    }

    /**
     * Wait until at least one of the events is posted, for up to $seconds (null: as long as it takes).
     * Returns the events posted since the last report, name => number of posts, or null when the time ran
     * out. A signal handler (pcntl) that runs during the wait also ends it with null.
     *
     * @return array<string,int>|null
     */
    public function wait(?float $seconds = null): ?array
    {
        if (!$this->open) {
            throw new \LogicException('These events are closed');
        }
        $deadline = $seconds === null ? null : microtime(true) + max(0.0, $seconds);
        while (true) {
            if (isset($this->conn->eventNotices[$this->id])) {
                $posted = $this->take();
                if ($posted) {
                    return $posted;
                }
                continue;
            }
            $left = $deadline === null ? null : max(0.0, $deadline - microtime(true));
            if (!$this->conn->readEvents($left) && !isset($this->conn->eventNotices[$this->id])) {
                // timed out, or a signal ended the wait
                return null;
            }
        }
    }

    /**
     * The events posted since the last report, without waiting; [] when there are none.
     *
     * @return array<string,int>
     */
    public function poll(): array
    {
        return $this->wait(0.0) ?? [];
    }

    /** Stop listening. */
    public function close(): void
    {
        if ($this->open) {
            $this->open = false;
            $this->conn->cancelEvents($this->id);
        }
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    /** Take the notification that arrived, register again for the next one, and return what was posted. */
    private function take(): array
    {
        $epb = $this->conn->eventNotices[$this->id];
        unset($this->conn->eventNotices[$this->id]);
        $posted = [];
        $n = \strlen($epb);
        for ($i = 1; $i < $n;) {
            $len = \ord($epb[$i]);
            $name = substr($epb, $i + 1, $len);
            $count = unpack('V', $epb, $i + 1 + $len)[1];
            $i += 1 + $len + 4;
            if (isset($this->counts[$name])) {
                if ($this->counts[$name] !== 0 && $count > $this->counts[$name]) {
                    $posted[$name] = $count - $this->counts[$name];
                }
                $this->counts[$name] = $count;
            }
        }
        $this->conn->queEvents($this->epb(), $this->id);
        return $posted;
    }

    /** Event parameter block: version 1, then length, name and count (little-endian) of each event. */
    private function epb(): string
    {
        $b = "\x01";
        foreach ($this->counts as $name => $count) {
            $b .= \chr(\strlen($name)) . $name . pack('V', $count);
        }
        return $b;
    }
}
