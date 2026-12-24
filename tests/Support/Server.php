<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Support;

use FirebirdPure\Connection;

/** The Firebird server the tests run against, from the FB_* environment variables. */
final class Server
{
    private static ?int $major = null;

    public static function host(): string
    {
        return getenv('FB_HOST') ?: 'localhost';
    }

    public static function port(): int
    {
        return (int) (getenv('FB_PORT') ?: 3050);
    }

    public static function user(): string
    {
        return getenv('FB_USER') ?: 'SYSDBA';
    }

    public static function password(): string
    {
        return getenv('FB_PASSWORD') ?: 'masterkey';
    }

    /**
     * Connection options that every connection of the tests gets: FB_AUTH_PLUGIN, for example "Legacy_Auth" for a
     * Firebird 2.5 server, which knows no other login.
     *
     * @return array<string,mixed>
     */
    public static function auth(): array
    {
        $plugin = getenv('FB_AUTH_PLUGIN');
        return $plugin !== false && $plugin !== '' ? ['authPlugin' => $plugin] : [];
    }

    /** @return array<string,mixed> options for FirebirdPure\Connection */
    public static function options(string $database, array $extra = []): array
    {
        // FB_MAX_PROTOCOL: run the tests over an older protocol, such as 10 or 11 (Firebird 2.0 and 2.1) against Firebird 2.5
        $max = getenv('FB_MAX_PROTOCOL');
        if ($max !== false && $max !== '' && !isset($extra['maxProtocol'])) {
            $extra['maxProtocol'] = min((int) $max, 20);
        }
        return $extra + self::auth() + [
            'host' => self::host(),
            'port' => self::port(),
            'user' => self::user(),
            'password' => self::password(),
            'database' => $database,
            'timeout' => 30,
        ];
    }

    /** "host/port:path", as ibase_connect() and the PDO DSN take it */
    public static function name(string $database): string
    {
        $host = self::host();
        // an IPv6 address goes in brackets: "[::1]/3050:path"
        return (str_contains($host, ':') ? "[$host]" : $host) . '/' . self::port() . ':' . $database;
    }

    /** Create an empty database on the server and return its path there. */
    public static function createDatabase(string $prefix = 'test'): string
    {
        $path = rtrim(getenv('FB_DIR') ?: '/var/lib/firebird/data', '/') . '/' . $prefix . '_' . bin2hex(random_bytes(5)) . '.fdb';
        $c = new Connection(self::options($path, ['create' => true]));
        self::$major ??= self::majorOf($c->serverVersion());
        $c->close();
        return $path;
    }

    /**
     * Firebird 4 and 5 sometimes answer "database is in use" although only their own garbage collector and
     * cache writer are still attached, so a failed drop is tried again.
     */
    public static function dropDatabase(string $path): void
    {
        for ($try = 1; ; $try++) {
            try {
                (new Connection(self::options($path)))->dropDatabase();
                return;
            } catch (\Throwable $e) {
                if ($e instanceof \FirebirdPure\FirebirdException && $e->sqlState === '08001') {
                    return; // the test dropped it itself
                }
                if ($try === 4) {
                    fwrite(STDERR, "could not drop $path: " . $e->getMessage() . "\n");
                    return;
                }
            }
        }
    }

    /** A BIGINT value as this library reads it: an int, or on 32-bit PHP a decimal string, as the extensions do there. */
    public static function int64(int $v): int|string
    {
        return PHP_INT_SIZE === 8 ? $v : (string) $v;
    }

    /** Highest protocol the tests offer: FB_MAX_PROTOCOL, or 20 */
    public static function maxProtocol(): int
    {
        $max = getenv('FB_MAX_PROTOCOL');
        return $max !== false && $max !== '' ? min((int) $max, 20) : 20;
    }

    public static function major(): int
    {
        if (self::$major === null) {
            self::dropDatabase(self::createDatabase('probe'));
        }
        return self::$major;
    }

    /** "LI-V5.0.4.1812 Firebird 5.0" gives 5; snapshots say "LI-T6.0.0..." */
    public static function majorOf(string $version): int
    {
        return preg_match('/-[A-Z](\d+)\./', $version, $m) ? (int) $m[1] : 0;
    }
}
