<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * Parsing of Firebird database names: "host:path", "host/port:path", "inet://host:port/path".
 */
final class Dsn
{
    /**
     * Split a Firebird connection string into host, port and database path or alias.
     * A string without a host part (which the client library would open locally) is
     * taken to be on localhost.
     *
     * @return array{host:string,port:int,database:string}
     */
    public static function parseDatabase(string $name): array
    {
        $host = 'localhost';
        $port = 3050;
        if (preg_match('~^(?:inet[46]?:)?//(\[[^\]]+\]|[^/:]+)(?::(\d+))?/(.*)$~i', $name, $m)) {
            $host = trim($m[1], '[]');
            if ($m[2] !== '') {
                $port = (int) $m[2];
            }
            return ['host' => $host, 'port' => $port, 'database' => $m[3]];
        }
        if (preg_match('~^(\[[^\]]+\]|[^/:\\\\]+)(?:/(\w+))?:(.*)$~', $name, $m)
            && !(\strlen($m[1]) === 1 && !isset($m[2][0]) && preg_match('~^[\\\\/]~', $m[3]))) {
            // not a Windows drive letter: host[/port]:path
            $host = trim($m[1], '[]');
            if (($m[2] ?? '') !== '') {
                $port = ctype_digit($m[2]) ? (int) $m[2] : (getservbyname($m[2], 'tcp') ?: 3050);
            }
            return ['host' => $host, 'port' => $port, 'database' => $m[3]];
        }
        return ['host' => $host, 'port' => $port, 'database' => $name];
    }

    /**
     * Parse a pdo_firebird DSN: "firebird:dbname=host/port:path;charset=UTF8;role=R;dialect=3".
     *
     * @return array<string,string> lower-case keys
     */
    public static function parsePdo(string $dsn): array
    {
        if (strncasecmp($dsn, 'firebird:', 9) !== 0) {
            throw new \InvalidArgumentException('The DSN must start with "firebird:"');
        }
        $out = [];
        foreach (explode(';', substr($dsn, 9)) as $part) {
            if (trim($part) === '') {
                continue;
            }
            $eq = strpos($part, '=');
            if ($eq === false) {
                continue;
            }
            $out[strtolower(trim(substr($part, 0, $eq)))] = trim(substr($part, $eq + 1));
        }
        return $out;
    }

    /**
     * Rewrite ":name" placeholders to "?" and report where each name is used.
     * String literals, quoted identifiers and comments are left alone; in EXECUTE BLOCK
     * only the parameter list before AS is rewritten.
     *
     * @return array{0:string,1:array<string,int[]>} SQL and name => 0-based positions
     */
    public static function rewriteNamed(string $sql): array
    {
        if (strpos($sql, ':') === false) {
            return [$sql, []];
        }
        $out = '';
        $names = [];
        $pos = 0;
        $n = \strlen($sql);
        $i = 0;
        $isBlock = (bool) preg_match('~^(?:\s|--[^\n]*\n|/\*.*?\*/)*execute\s+block\b~is', $sql);
        while ($i < $n) {
            $c = $sql[$i];
            if ($c === "'" || $c === '"') {
                $j = $i + 1;
                while ($j < $n) {
                    if ($sql[$j] === $c) {
                        if ($j + 1 < $n && $sql[$j + 1] === $c) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $out .= substr($sql, $i, $j - $i + 1);
                $i = $j + 1;
            } elseif ($c === '-' && $i + 1 < $n && $sql[$i + 1] === '-') {
                $j = strpos($sql, "\n", $i);
                $j = $j === false ? $n : $j;
                $out .= substr($sql, $i, $j - $i);
                $i = $j;
            } elseif ($c === '/' && $i + 1 < $n && $sql[$i + 1] === '*') {
                $j = strpos($sql, '*/', $i + 2);
                $j = $j === false ? $n : $j + 2;
                $out .= substr($sql, $i, $j - $i);
                $i = $j;
            } elseif ($c === '?') {
                $pos++;
                $out .= $c;
                $i++;
            } elseif ($c === ':' && $i + 1 < $n && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $m, 0, $i)
                && ($i === 0 || $sql[$i - 1] !== ':')) {
                $names[$m[1]][] = $pos++;
                $out .= '?';
                $i += \strlen($m[0]);
            } elseif ($isBlock && ($c === 'a' || $c === 'A') && preg_match('/\Gas\b/i', $sql, $m, 0, $i)
                && ($i === 0 || !preg_match('/[A-Za-z0-9_$]/', $sql[$i - 1]))) {
                // the body of EXECUTE BLOCK uses :variable itself
                $out .= substr($sql, $i);
                break;
            } else {
                $out .= $c;
                $i++;
            }
        }
        return [$out, $names];
    }

    /** Translate a strftime() pattern (what pdo_firebird's format attributes take) to a date() pattern. */
    public static function strftimeToDate(string $fmt): string
    {
        static $map = [
            'Y' => 'Y', 'y' => 'y', 'm' => 'm', 'd' => 'd', 'e' => 'j', 'H' => 'H', 'I' => 'h', 'M' => 'i', 'S' => 's',
            'p' => 'A', 'b' => 'M', 'h' => 'M', 'B' => 'F', 'a' => 'D', 'A' => 'l', 'u' => 'N', 'w' => 'w',
            'T' => 'H:i:s', 'R' => 'H:i', 'D' => 'm/d/y', 'F' => 'Y-m-d', 'Z' => 'T', 'z' => 'O', 's' => 'U',
        ];
        $out = '';
        $n = \strlen($fmt);
        for ($i = 0; $i < $n; $i++) {
            $c = $fmt[$i];
            if ($c === '%' && $i + 1 < $n) {
                $c = $fmt[++$i];
                if ($c === '%') {
                    $out .= '%';
                } elseif (isset($map[$c])) {
                    $out .= $map[$c];
                } else {
                    $out .= '%' . '\\' . $c;
                }
            } else {
                $out .= ctype_alpha($c) || $c === '\\' ? '\\' . $c : $c;
            }
        }
        return $out;
    }
}
