<?php

/**
 * Connection character sets, run through any PDO class for Firebird. For each set, text is stored through a UTF8
 * connection, read through a connection in that set, written back through it and read again through UTF8. The parity
 * test runs it with pdo_firebird and with FirebirdPure\PDO and compares the two lists.
 *
 * @param callable(string):\PDO $connect  takes a character set, returns a connection to the test database
 * @return array<string,mixed>
 */
return static function (callable $connect, int $serverMajor): array {
    $sets = [
        // multi-byte
        'UNICODE_FSS' => 'é☃ü',
        'SJIS_0208' => '日本語テキ',
        'EUCJ_0208' => '日本語テキ',
        'CP943C' => '日本語①',
        'KSC_5601' => '한국어',
        'BIG_5' => '中文字',
        'GB_2312' => '中文字',
        'GBK' => '中文字',
        'GB18030' => '中文😀',
        // single-byte sets not tested elsewhere
        'WIN1253' => 'Ελλά',
        'ISO8859_7' => 'Ελλά',
        'WIN1254' => 'şğı',
        'WIN1255' => 'שלום',
        'WIN1256' => 'سلام',
        'WIN1257' => 'ąčę',
        'WIN1258' => 'đăơ',
        'ISO8859_2' => 'żółć',
        'KOI8R' => 'Мир',
        'DOS866' => 'Мир',
        'TIS620' => 'ไทย',
        'DOS850' => 'café',
    ];
    $hex = static function ($v) use (&$hex) {
        if (\is_array($v)) {
            return array_map($hex, $v);
        }
        return \is_string($v) ? bin2hex($v) : $v;
    };
    $out = [];
    $try = static function (string $label, callable $fn) use (&$out, $hex): void {
        try {
            $out[$label] = $hex($fn());
        } catch (\PDOException $e) {
            $out[$label] = ['PDOException', $e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null];
        } catch (\Throwable $e) {
            $out[$label] = [\get_class($e), $e->getMessage()];
        }
    };

    $u = $connect('UTF8');
    $u->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    foreach ($sets as $set => $text) {
        $t = 'cs_' . strtolower($set);
        $try("$set create", static function () use ($u, $t, $set) {
            $u->exec("recreate table $t (id integer, v varchar(12) character set utf8, c char(6) character set utf8,
                n char(6) character set $set, nv varchar(6) character set $set, b blob sub_type text character set utf8)");
            return true;
        });
        $try("$set insert utf8", static function () use ($u, $t, $text) {
            return $u->prepare("insert into $t values (1, ?, ?, ?, ?, ?)")->execute([$text, $text, $text, $text, $text]);
        });
        $try("$set read", static function () use ($connect, $set, $t, &$row) {
            $db = $connect($set);
            $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $row = $db->query("select v, c, n, nv, b, char_length(v), octet_length(v) from $t where id = 1")->fetch(\PDO::FETCH_NUM);
            return $row;
        });
        $try("$set write back", static function () use ($connect, $set, $t, &$row) {
            $db = $connect($set);
            $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $db->prepare("insert into $t values (2, ?, ?, ?, ?, ?)")->execute(\array_slice($row, 0, 5));
            $st = $db->prepare("select cast(count(*) as integer) from $t where v = ? and nv = ?");
            $st->execute([rtrim($row[0]), rtrim($row[3])]);
            return $st->fetchColumn();
        });
        $try("$set read utf8", static function () use ($u, $t) {
            return $u->query("select id, v, c, n, nv, b, char_length(c), octet_length(n) from $t order by id")->fetchAll(\PDO::FETCH_NUM);
        });
        $try("$set too long", static function () use ($connect, $set, $t, $text) {
            $db = $connect($set);
            $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $long = $db->query("select cast(n as varchar(6) character set $set) from $t where id = 1")->fetchColumn();
            return $db->prepare("insert into $t (id, nv) values (3, ?)")->execute([$long . $long]);
        });
    }
    return $out;
};
