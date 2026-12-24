<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * Persistent connections: PDO with ATTR_PERSISTENT and ibase_pconnect() take their connection from here.
 *
 * A connection stays here, open, until the PHP process ends, and is handed to the next request for the same
 * database, user, password and options; before that it must still answer a ping, or a new one is opened. PHP
 * clears static data after every web request (php-fpm, mod_php), so connections outlive a request only where
 * the process runs many of them: worker modes such as FrankenPHP, RoadRunner or Swoole, and long-running scripts.
 *
 * Everyone asking with the same key gets the same connection, also while someone else still uses it, as in
 * PHP's own persistent connections: transactions are per PDO object or ibase link, and a connection's own
 * settings (statement and idle timeouts, for example) carry over.
 */
final class Pool
{
    /** @var array<string,Connection> */
    private static array $connections = [];

    /**
     * The connection kept under this key, if it is still alive, or a new one from $open.
     *
     * @param array<string,mixed> $options the connection options, all part of the key
     * @param callable():Connection $open
     */
    public static function get(string $kind, array $options, callable $open): Connection
    {
        $key = self::key($kind, $options);
        $conn = self::$connections[$key] ?? null;
        if ($conn !== null) {
            if ($conn->isOpen() && $conn->ping()) {
                return $conn;
            }
            unset(self::$connections[$key]);
            try {
                $conn->close();
            } catch (\Throwable $e) {
            }
        }
        return self::$connections[$key] = $open();
    }

    /**
     * The connection kept under this key, if there is one and it is still alive.
     *
     * @param array<string,mixed> $options
     */
    public static function find(string $kind, array $options): ?Connection
    {
        $conn = self::$connections[self::key($kind, $options)] ?? null;
        if ($conn === null) {
            return null;
        }
        if ($conn->isOpen() && $conn->ping()) {
            return $conn;
        }
        self::forget($conn);
        try {
            $conn->close();
        } catch (\Throwable $e) {
        }
        return null;
    }

    /** Whether this connection is kept here. */
    public static function holds(Connection $conn): bool
    {
        return \in_array($conn, self::$connections, true);
    }

    /** Stop keeping this connection (after it was closed or its database dropped). */
    public static function forget(Connection $conn): void
    {
        foreach (self::$connections as $key => $c) {
            if ($c === $conn) {
                unset(self::$connections[$key]);
            }
        }
    }

    /** How many connections are kept, of one kind ('pdo', 'ibase') or of all. */
    public static function count(?string $kind = null): int
    {
        if ($kind === null) {
            return \count(self::$connections);
        }
        $n = 0;
        foreach (self::$connections as $key => $conn) {
            if (str_starts_with($key, $kind . ':')) {
                ++$n;
            }
        }
        return $n;
    }

    /** Close every kept connection; the server rolls back what is still open on them. */
    public static function closeAll(): void
    {
        $all = self::$connections;
        self::$connections = [];
        foreach ($all as $conn) {
            try {
                $conn->close();
            } catch (\Throwable $e) {
            }
        }
    }

    /** @param array<string,mixed> $options */
    private static function key(string $kind, array $options): string
    {
        ksort($options);
        // the key holds the password: keep only a hash of it
        return $kind . ':' . hash('sha256', serialize($options));
    }
}
