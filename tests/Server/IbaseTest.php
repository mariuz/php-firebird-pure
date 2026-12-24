<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Server;

use FirebirdPure\Tests\Support\Server;
use PHPUnit\Framework\TestCase;

/**
 * The ibase_* functions exist once per process: either the extension's or this library's.
 * So the scenario (tests/scenarios/ibase.php) runs in child processes, without the
 * extension for this library and, when it is installed, with it for comparison.
 */
final class IbaseTest extends TestCase
{
    /** @return array<string,mixed> */
    private function scenario(bool $withExtension, string $file = 'ibase.php', bool $firebirdNames = false): array
    {
        $db = Server::createDatabase('ibase');
        $script = \dirname(__DIR__) . '/scenarios/' . $file;
        try {
            $php = escapeshellarg(PHP_BINARY);
            if ($firebirdNames) {
                // this library under the firebird_* names, with the extension loaded if it is
                $script = $this->withFirebirdNames($script);
            } elseif (!$withExtension && \extension_loaded('interbase')) {
                // no php.ini, so the extension is not loaded; add back what the driver uses
                $php .= ' -n';
                foreach (['gmp', 'bcmath', 'openssl'] as $ext) {
                    if (\extension_loaded($ext) && is_file(\ini_get('extension_dir') . "/$ext." . PHP_SHLIB_SUFFIX)) {
                        $php .= ' -d extension=' . $ext;
                    }
                }
            }
            $cmd = $php . ' ' . escapeshellarg($script) . ' ' . escapeshellarg(Server::name($db)) . ' '
                . escapeshellarg(Server::user()) . ' ' . escapeshellarg(Server::password()) . ' ' . Server::major() . ' 2>&1';
            $text = (string) shell_exec($cmd);
            $out = json_decode($text, true);
            self::assertIsArray($out, "The scenario did not finish:\n" . substr($text, 0, 3000));
            self::assertSame($withExtension ? 'extension' : 'pure', $out['implementation']);
            // the scenario ends with ibase_drop_db()
            self::assertTrue($out['drop db']);
            try {
                new \FirebirdPure\Connection(Server::options($db));
                self::fail('ibase_drop_db() left the database');
            } catch (\FirebirdPure\FirebirdException $e) {
                self::assertSame('08001', $e->sqlState);
            }
            return $out;
        } finally {
            Server::dropDatabase($db);
            if ($firebirdNames) {
                @unlink($script);
            }
        }
    }

    /** A copy of a scenario that calls firebird_* instead of ibase_* and fbird_*, and loads this library even next to the extension */
    private function withFirebirdNames(string $script): string
    {
        // the copy lives elsewhere, so __DIR__ becomes the folder of the scenario
        $code = strtr((string) file_get_contents($script), [
            "if (!function_exists('ibase_connect')) {" => 'if (true) {',
            "if (!\\extension_loaded('interbase')) {" => 'if (true) {',
            '__DIR__' => var_export(\dirname($script), true),
            "function_exists('fbird_connect')" => "function_exists('firebird_connect')",
        ]);
        // the scenario takes the paths of this library where it checks for the extension
        $code = (string) preg_replace('/\\\\?extension_loaded\\(\'interbase\'\\)/', 'false', $code);
        $code = (string) preg_replace('/\\b(?:ibase|fbird)_(\\w+)\\s*\\(/', 'firebird_$1(', $code);
        $copy = sys_get_temp_dir() . '/fbnames_' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($copy, $code);
        return $copy;
    }

    /**
     * The firebird_* functions are this library's ibase_* functions under names php-firebird does not use: defined
     * next to the extension, and giving the same results as ibase_* without it, with messages that name firebird_*.
     */
    public function testFirebirdNames(): void
    {
        if (\extension_loaded('interbase') && !\function_exists('shell_exec')) {
            self::markTestSkipped('Needs shell_exec to run without the interbase extension');
        }
        foreach (['ibase.php', 'ibase_extras.php'] as $file) {
            $ibase = $this->scenario(false, $file);
            $firebird = $this->scenario(false, $file, true);
            if ($file === 'ibase_extras.php') {
                self::assertSame('firebird_trans(): Invalid timeout parameter', $firebird['timeout warnings'][0]);
            }
            $warnings = (string) json_encode($firebird, JSON_UNESCAPED_UNICODE);
            self::assertStringNotContainsString('ibase_', $warnings, "$file: a message names ibase_*");
            $firebird = json_decode(str_replace(['firebird_', '"firebird:'], ['ibase_', '"ibase:'], $warnings), true);
            // timings
            unset($ibase['lock timeout'][2], $firebird['lock timeout'][2]);
            self::assertSame($ibase, $firebird, $file);
        }
    }

    public function testSideBySide(): void
    {
        if (!\extension_loaded('interbase')) {
            self::markTestSkipped('The interbase extension (php-firebird) is not loaded');
        }
        $db = Server::createDatabase('ibsbs');
        try {
            $text = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(\dirname(__DIR__) . '/scenarios/side_by_side.php') . ' '
                . escapeshellarg(Server::name($db)) . ' ' . escapeshellarg(Server::user()) . ' ' . escapeshellarg(Server::password()) . ' 2>&1');
            $out = json_decode($text, true);
            self::assertIsArray($out, "The scenario did not finish:\n" . substr($text, 0, 3000));
        } finally {
            Server::dropDatabase($db);
        }
        $rows = [[1, 'from the extension'], [2, 'from firebird-pure']];
        self::assertSame([
            'ibase_connect is the extension' => true,
            'firebird_connect is this library' => true,
            'constants' => [true, []],
            'handles' => ['resource (Firebird/InterBase link)', 'FirebirdPure\\Ibase\\Link'],
            'read by the extension' => $rows,
            'read by firebird-pure' => $rows,
            'pure error' => [false, -204, false],
            'pure handle to ibase_query' => 'TypeError',
            'extension handle to firebird_query' => 'firebird: the first arguments must be a link, a transaction or the query',
            'close' => [true, true],
        ], array_diff_key($out, ['warnings' => 1]));
        self::assertCount(1, $out['warnings']);
        self::assertStringStartsWith('firebird_query(): Dynamic SQL Error', $out['warnings'][0]);
    }

    public function testScenario(): void
    {
        if (\extension_loaded('interbase') && !\function_exists('shell_exec')) {
            self::markTestSkipped('Needs shell_exec to run without the interbase extension');
        }
        $out = $this->scenario(false);
        self::assertSame('handle', $out['connect']);
        self::assertTrue($out['connect again is same link']);
        self::assertTrue($out['create table']);
        self::assertSame(17, $out['num params']);
        self::assertSame(1, $out['insert 1']);
        self::assertSame(17, $out['num fields']);
        self::assertSame(['ID', 'ID', 'T', '4', 'INTEGER'], [$out['field info'][0]['name'], $out['field info'][0]['alias'],
            $out['field info'][0]['relation'], $out['field info'][0]['length'], $out['field info'][0]['type']]);
        self::assertSame('NUMERIC(18,4)', $out['field info'][1]['type']);
        self::assertCount(3, $out['fetch assoc text']);
        self::assertSame('héllo ☃', $out['fetch assoc text'][0]['S']);
        self::assertSame('1234.5678', $out['fetch assoc text'][0]['N']);
        self::assertSame('text blob ☃', $out['fetch assoc text'][0]['BT']);
        self::assertFalse($out['fetch past end']);
        self::assertSame(['string', 18, '0x', false], $out['blob id shape']);
        self::assertSame(['text', ' blob ☃', ''], $out['blob get']);
        self::assertSame([[2], [3], false], $out['query with params']);
        self::assertSame(2, $out['update result']);
        self::assertTrue($out['update none']);
        self::assertSame(0, $out['affected none']);
        self::assertSame(['handle', [10, 'ret']], $out['insert returning']);
        self::assertSame([Server::int64(0)], $out['after rollback']);
        self::assertSame([Server::int64(1)], $out['after commit']);
        self::assertSame('ev_b', $out['wait event']);
        self::assertSame(['handle', true], [$out['service attach'], $out['service detach']]);
        self::assertStringContainsString('gbak:', $out['backup']);
        self::assertStringContainsString('gbak:', $out['restore']);
        self::assertSame([true, true, [4321, 0]], $out['maintain']);
        self::assertSame('First', $out['add user'][1]['first_name']);
        self::assertSame('Second', $out['modify user'][1]['first_name']);
        self::assertSame([true, null], $out['delete user']);
        self::assertFalse($out['backup error']);
        self::assertSame('handle', $out['set event handler']);
        self::assertSame(['ev_c'], $out['event handler calls']);
        self::assertTrue($out['free event handler']);
        self::assertSame(['READ COMMITTED'], $out['isolation committed']);
        self::assertSame(['SNAPSHOT'], $out['isolation default']);
        self::assertSame(['CONSISTENCY'], $out['isolation consistency']);
        self::assertFalse($out['read only insert']);
        self::assertSame(-817, $out['read only errcode']);
        self::assertSame([Server::int64(0)], $out['uncommitted invisible']);
        self::assertSame([Server::int64(1)], $out['committed visible']);
        self::assertSame(-104, $out['syntax errcode']);
        self::assertSame(-204, $out['unknown table errcode']);
        self::assertSame(-803, $out['duplicate errcode']);
        self::assertFalse($out['errmsg after ok']);
        self::assertFalse($out['bad login']);
        self::assertSame(-902, $out['bad login errcode']);
        self::assertSame(['first second'], $out['blob read back']);
        self::assertSame([320000, true], $out['large blob']);
        self::assertSame(320000, $out['blob get loop']);
        self::assertSame(['imported from a file'], $out['blob import']);
        self::assertSame([1, 11, 12], $out['gen_id']);
        self::assertSame([[10, 'x'], [15, 'x'], false], $out['selectable procedure']);
        self::assertSame(['handle', [6]], $out['executable procedure']);
        self::assertSame([3000, 4498500, [2999, 'row 2999']], $out['many rows']);
        self::assertSame([2], $out['fbird twin']);
        self::assertTrue($out['close']);
        if (Server::major() >= 4) {
            self::assertSame('170141183460469231731687303715884105727', $out['firebird 4 types'][0]['I128']);
            self::assertSame('2026-12-20 18:45:01 Europe/Bucharest', $out['firebird 4 types'][0]['TSTZ']);
        }
    }

    public function testArrays(): void
    {
        $out = $this->scenario(false, 'ibase_arrays.php');
        self::assertSame([1, 1], [$out['query'], $out['execute']]);
        self::assertSame([[1 => 1, 2 => 2], 'blob'], $out['row']);
        self::assertSame(['V' => [1 => 3, 2 => 4], 'B' => null], $out['assoc']);
        self::assertSame(1, $out['id']);
        self::assertSame([[1 => 1, 2 => 2]], $out['copied by id']);
        self::assertSame([false, 'the array column A.V needs 2 elements, 1 given'], $out['error']);
    }

    public function testExtras(): void
    {
        if (\extension_loaded('interbase') && !\function_exists('shell_exec')) {
            self::markTestSkipped('Needs shell_exec to run without the interbase extension');
        }
        $out = $this->scenario(false, 'ibase_extras.php');
        // lock conflict (-913; Firebird 2.5 says -901) after the 2 seconds of IBASE_LOCK_TIMEOUT, and at once with
        // IBASE_NOWAIT. Firebird 2.5 counts its lock timeouts in whole seconds and sometimes gives up after 1.
        $code = Server::major() >= 3 ? -913 : -901;
        self::assertSame([false, $code], \array_slice($out['lock timeout'], 0, 2));
        self::assertContains($out['lock timeout'][2], Server::major() >= 3 ? [2] : [1, 2]);
        self::assertSame([false, $code, 0], $out['no wait']);
        self::assertSame([
            'ibase_trans(): Invalid timeout parameter',
            'ibase_trans(): IBASE_LOCK_TIMEOUT expects next argument to be timeout value',
            'ibase_trans(): Invalid timeout parameter',
        ], $out['timeout warnings']);
        self::assertSame([false, -817], $out['read only']);
        self::assertSame([true, [1, 'a'], 1, [false, -504], ['cur']],
            [$out['name result'], $out['first row'], $out['update current'], $out['bad cursor'], $out['after cursor']]);
        self::assertSame([0, 2, 1, 0], [$out['affected before'], $out['affected'], $out['affected again'], $out['affected by a select']]);
        self::assertSame([true, [16384, 'WIN1252'], [Server::int64(0)], true], [$out['create'], $out['created'], $out['default link is the new one'], $out['drop created']]);
        self::assertSame([['NONE', 1], true], [$out['created with set names'], $out['drop second']]);
        self::assertSame([false, -904], $out['not a create']);
        if (\extension_loaded('interbase')) {
            $ext = $this->scenario(true, 'ibase_extras.php');
            unset($ext['implementation'], $out['implementation']);
            if (Server::major() < 3) {
                unset($ext['lock timeout'][2], $out['lock timeout'][2]); // 1 or 2 seconds, see above
            }
            self::assertSame($ext, $out);
        }
    }

    /** @return array<string,mixed> the output of tests/scenarios/ibase_twophase.php */
    private function twoPhaseScenario(bool $withExtension): array
    {
        $dbs = [Server::createDatabase('ib2pca'), Server::createDatabase('ib2pcb')];
        try {
            $php = escapeshellarg(PHP_BINARY);
            if (!$withExtension && \extension_loaded('interbase')) {
                $php .= ' -n';
                foreach (['gmp', 'bcmath', 'openssl'] as $ext) {
                    if (\extension_loaded($ext) && is_file(\ini_get('extension_dir') . "/$ext." . PHP_SHLIB_SUFFIX)) {
                        $php .= ' -d extension=' . $ext;
                    }
                }
            }
            $cmd = $php . ' ' . escapeshellarg(\dirname(__DIR__) . '/scenarios/ibase_twophase.php') . ' '
                . escapeshellarg(Server::name($dbs[0])) . ' ' . escapeshellarg(Server::name($dbs[1])) . ' '
                . escapeshellarg(Server::user()) . ' ' . escapeshellarg(Server::password()) . ' 2>&1';
            $text = (string) shell_exec($cmd);
            $out = json_decode($text, true);
            self::assertIsArray($out, "The scenario did not finish:\n" . substr($text, 0, 3000));
            self::assertSame($withExtension ? 'extension' : 'pure', $out['implementation']);
            return $out;
        } finally {
            foreach ($dbs as $db) {
                Server::dropDatabase($db);
            }
        }
    }

    public function testTwoPhase(): void
    {
        if (\extension_loaded('interbase') && !\function_exists('shell_exec')) {
            self::markTestSkipped('Needs shell_exec to run without the interbase extension');
        }
        $out = $this->twoPhaseScenario(false);
        self::assertSame([1, 1, 1], [$out['insert a'], $out['insert b'], $out['execute b']]);
        self::assertSame([Server::int64(1)], $out['select a']);
        self::assertSame([false, 'Link id is ambiguous: transaction spans multiple connections.'], $out['transaction alone']);
        self::assertSame(['a' => [], 'b' => []], $out['rows before commit']);
        self::assertTrue($out['commit']);
        self::assertSame(['a' => [1], 'b' => [2, 3]], $out['rows after commit']);
        self::assertSame(['a' => [1], 'b' => [2, 3]], $out['rows after rollback']);
        self::assertSame(['a' => [1, 11], 'b' => [2, 3, 22]], $out['rows after retaining']);
        self::assertFalse($out['write in read-only part'][0]);
        self::assertStringContainsString('read-only', $out['write in read-only part'][1]);
        self::assertSame([false, -803], $out['duplicate']);
        self::assertSame(['a' => [1, 11], 'b' => [2, 3, 22, 30]], $out['rows after flags']);
        self::assertFalse($out['wrong link']);
        self::assertSame($out['rows after flags'], $out['rows at the end']);
        if (\extension_loaded('interbase')) {
            // php-firebird runs it with fbclient's own two-phase commit
            $ext = $this->twoPhaseScenario(true);
            unset($ext['implementation'], $out['implementation']);
            self::assertSame($ext, $out);
        }
    }

    /** The same scenario through php-firebird and through this library must give the same results. */
    /** @return array<string,mixed> the output of tests/scenarios/ibase_ini.php, run with ibase.* settings given by -d */
    private function iniScenario(bool $withExtension): array
    {
        $db = Server::createDatabase('ibini');
        try {
            $php = escapeshellarg(PHP_BINARY);
            if (!$withExtension && \extension_loaded('interbase')) {
                $php .= ' -n';
                foreach (['gmp', 'bcmath', 'openssl'] as $ext) {
                    if (\extension_loaded($ext) && is_file(\ini_get('extension_dir') . "/$ext." . PHP_SHLIB_SUFFIX)) {
                        $php .= ' -d extension=' . $ext;
                    }
                }
            }
            foreach ([
                'default_db' => Server::name($db), 'default_user' => Server::user(), 'default_password' => Server::password(),
                'default_charset' => 'UTF8', 'dateformat' => 'd/m/Y', 'timeformat' => 'H.i', 'timestampformat' => 'd/m/Y H:i:s',
                'max_links' => '2',
            ] as $name => $value) {
                $php .= ' -d ' . escapeshellarg("ibase.$name=$value");
            }
            $text = (string) shell_exec($php . ' ' . escapeshellarg(\dirname(__DIR__) . '/scenarios/ibase_ini.php') . ' 2>&1');
            $out = json_decode($text, true);
            self::assertIsArray($out, "The scenario did not finish:\n" . substr($text, 0, 3000));
            self::assertSame($withExtension ? 'extension' : 'pure', $out['implementation']);
            return $out;
        } finally {
            Server::dropDatabase($db);
        }
    }

    /** Setting profiles for tests/scenarios/ibase_ini_more.php */
    private const MORE_INI = [
        'default' => [],
        // IBASE_WRITE | IBASE_COMMITTED | IBASE_WAIT | IBASE_LOCK_TIMEOUT: with IBASE_REC_VERSION too, php-firebird 6.1.1 writes
        // 9 bytes into its 8-byte transaction parameter buffer, which breaks the call on PHP 8.4
        'fixed' => ['legacy_flags' => '0', 'warnings' => '-1', 'default_trans_params' => '649', 'default_lock_timeout' => '3',
            'timeformat_tz' => 'H.i e', 'timestampformat_tz' => 'd/m/Y H.i e'],
        'unixtime only' => ['legacy_flags' => '1', 'warnings' => '1', 'default_trans_params' => '272'],
        'bad timeout' => ['legacy_flags' => '2', 'default_trans_params' => '640', 'timeformat_tz' => '', 'timestampformat_tz' => ''],
    ];

    /** @return array<string,mixed> the output of tests/scenarios/ibase_ini_more.php with a profile of MORE_INI */
    private function moreIniScenario(bool $withExtension, string $profile): array
    {
        $db = Server::createDatabase('ibini2');
        try {
            // PHP's zone and the system's differ, for the legacy IBASE_UNIXTIME
            $php = 'TZ=America/New_York ' . escapeshellarg(PHP_BINARY) . ' -d date.timezone=Europe/Bucharest';
            if (!$withExtension && \extension_loaded('interbase')) {
                $php .= ' -n';
                foreach (['gmp', 'bcmath', 'openssl'] as $ext) {
                    if (\extension_loaded($ext) && is_file(\ini_get('extension_dir') . "/$ext." . PHP_SHLIB_SUFFIX)) {
                        $php .= ' -d extension=' . $ext;
                    }
                }
            }
            foreach (self::MORE_INI[$profile] as $name => $value) {
                $php .= ' -d ' . escapeshellarg("ibase.$name=$value");
            }
            $text = (string) shell_exec($php . ' ' . escapeshellarg(\dirname(__DIR__) . '/scenarios/ibase_ini_more.php') . ' '
                . escapeshellarg(Server::name($db)) . ' ' . escapeshellarg(Server::user()) . ' ' . escapeshellarg(Server::password())
                . ' ' . Server::major() . ' 2>&1');
            $out = json_decode($text, true);
            self::assertIsArray($out, "The scenario did not finish ($profile):\n" . substr($text, 0, 3000));
            self::assertSame($withExtension ? 'extension' : 'pure', $out['implementation']);
            return $out;
        } finally {
            Server::dropDatabase($db);
        }
    }

    /**
     * The persistent-link settings, and the server connection each step of tests/scenarios/ibase_persistent_ini.php
     * gets, as php-firebird 6.1.1 gives them: connections are named A, B, ... in the order they appear.
     */
    private const PERSISTENT_INI = [
        'default' => [[], 'A A A A A B B C C D E F'],
        'not allowed' => [['allow_persistent' => '0'], 'A A A B C D E F F G H I'],
        'one kept' => [['max_persistent' => '1'], 'A A A A A B C D D E F G'],
        'none kept' => [['max_persistent' => '0'], 'A B B C D E F G G H I J'],
        'one link' => [['max_links' => '1'], 'A A A A A false false false false false false false'],
        'two links' => [['max_links' => '2'], 'A A A A A B B false false false false false'],
        'three links, one kept' => [['max_links' => '3', 'max_persistent' => '1'], 'A A A A A B C D D E false false'],
        'no reuse' => [['reuse_connections' => '0'], 'A B C D E F G H I J K L'],
    ];

    /** @return array<string,mixed> the output of tests/scenarios/ibase_persistent_ini.php with a profile of PERSISTENT_INI */
    private function persistentIniScenario(bool $withExtension, string $profile): array
    {
        $php = escapeshellarg(PHP_BINARY);
        if (!$withExtension && \extension_loaded('interbase')) {
            $php .= ' -n';
            foreach (['gmp', 'bcmath', 'openssl'] as $ext) {
                if (\extension_loaded($ext) && is_file(\ini_get('extension_dir') . "/$ext." . PHP_SHLIB_SUFFIX)) {
                    $php .= ' -d extension=' . $ext;
                }
            }
        }
        foreach (self::PERSISTENT_INI[$profile][0] as $name => $value) {
            $php .= ' -d ' . escapeshellarg("ibase.$name=$value");
        }
        $db = Server::createDatabase('ibini3');
        try {
            $text = (string) shell_exec($php . ' ' . escapeshellarg(\dirname(__DIR__) . '/scenarios/ibase_persistent_ini.php') . ' '
                . escapeshellarg(Server::name($db)) . ' ' . escapeshellarg(Server::user()) . ' ' . escapeshellarg(Server::password())
                . ' 2>&1');
        } finally {
            Server::dropDatabase($db);
        }
        $out = json_decode($text, true);
        self::assertIsArray($out, "The scenario did not finish ($profile):\n" . substr($text, 0, 3000));
        self::assertSame($withExtension ? 'extension' : 'pure', $out['implementation']);
        return $out;
    }

    /** allow_persistent, max_persistent, max_links and reuse_connections */
    public function testPersistentIniSettings(): void
    {
        if (\extension_loaded('interbase') && !\function_exists('shell_exec')) {
            self::markTestSkipped('Needs shell_exec to run without the interbase extension');
        }
        foreach (self::PERSISTENT_INI as $profile => [, $expected]) {
            $out = $this->persistentIniScenario(false, $profile);
            $steps = \array_slice($out, 1);
            self::assertSame($expected, implode(' ', array_column($steps, 0)), $profile);
            foreach ($steps as $step => [$conn, $warnings]) {
                if ($conn !== 'false') {
                    self::assertSame([], $warnings, "$profile, $step");
                    continue;
                }
                $max = self::PERSISTENT_INI[$profile][0]['max_links'];
                $fn = str_contains($step, 'pconnect') ? 'ibase_pconnect' : 'ibase_connect';
                self::assertSame(["$fn(): Too many open links ($max)"], $warnings, "$profile, $step");
            }
            if (\extension_loaded('interbase')) {
                $ext = $this->persistentIniScenario(true, $profile);
                unset($ext['implementation'], $out['implementation']);
                self::assertSame($ext, $out, $profile);
            }
        }
    }

    /** default_trans_params, default_lock_timeout, the *_tz formats, legacy_flags and warnings */
    public function testMoreIniSettings(): void
    {
        if (\extension_loaded('interbase') && !\function_exists('shell_exec')) {
            self::markTestSkipped('Needs shell_exec to run without the interbase extension');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Sets TZ for one command, as a POSIX shell does');
        }
        $outs = [];
        foreach (array_keys(self::MORE_INI) as $profile) {
            $outs[$profile] = $this->moreIniScenario(false, $profile);
        }
        // the old behaviours, on by default
        self::assertSame([1, 1, 2, 2], [$outs['default']['insert result'], $outs['default']['affected after insert'],
            $outs['default']['update result'], $outs['default']['affected after update']]);
        // 2026-12-23 in New York, the system's zone; a TIME on 1899-12-31
        // on 32-bit PHP a moment outside its ints is -1, as php-firebird gives there
        self::assertSame([1798002000, PHP_INT_SIZE === 8 ? -2208989699 : -1, 1798069501], $outs['default']['unixtime']);
        // without them: a handle for every statement, the count on demand, IBASE_UNIXTIME in UTC and not for TIME
        self::assertSame(['handle', false, 1], [$outs['fixed']['insert result'], $outs['fixed']['affected after insert'],
            $outs['fixed']['query affected after insert']]);
        self::assertSame(['handle', false, 2], [$outs['fixed']['update result'], $outs['fixed']['affected after update'],
            $outs['fixed']['query affected after update']]);
        self::assertSame([1797984000, '18:45:01', 1798051501], $outs['fixed']['unixtime']);
        self::assertSame(3, $outs['fixed']['default transaction'][2]);
        self::assertSame('notice: ibase_execute(): Implicitly closing an open cursor', $outs['fixed']['execute an open cursor again'][2][0] ?? null);
        self::assertSame([], $outs['fixed']['execute a procedure again']);
        self::assertSame(['ibase_query(): Invalid timeout parameter'], $outs['bad timeout']['warnings at start']);
        if (Server::major() >= 4) {
            self::assertSame([1, '18.45 Europe/Bucharest', '23/12/2026 18.45 Europe/Bucharest'], \array_slice($outs['fixed']['zoned'][0], 0, 3));
            self::assertSame([1798044301], $outs['default']['zoned unixtime']);
            self::assertSame([1, '', ''], \array_slice($outs['bad timeout']['zoned'][0], 0, 3));
        }
        if (\extension_loaded('interbase')) {
            foreach (array_keys(self::MORE_INI) as $profile) {
                $ext = $this->moreIniScenario(true, $profile);
                unset($ext['implementation'], $outs[$profile]['implementation']);
                self::assertSame($ext, $outs[$profile], $profile);
            }
        }
    }

    public function testIniSettings(): void
    {
        if (\extension_loaded('interbase') && !\function_exists('shell_exec')) {
            self::markTestSkipped('Needs shell_exec to run without the interbase extension');
        }
        $out = $this->iniScenario(false);
        self::assertTrue($out['connect with defaults']);
        self::assertSame(strtoupper(Server::user()), $out['user']);
        self::assertSame('UTF8', $out['charset']);
        self::assertSame([1, false, []], $out['insert formatted']);
        self::assertSame([1, '23/12/2026', '18.45', '23/12/2026 18:45:01', '2026-12-23', '18:45:00.0000', '2026-12-23 18:45:01.0000'], $out['rows'][0]);
        self::assertSame([2, '24/12/2026', '07.08', '24/12/2026 07:08:09', '2026-12-24', '07:08:09.0000', '2026-12-24 07:08:09.1234'], $out['rows'][1]);
        self::assertFalse($out['insert neither'][0]);
        self::assertSame([true, 'NONE'], $out['second link']);
        self::assertSame([false, 'Too many open links (2)', ['ibase_connect(): Too many open links (2)']], $out['third link']);
        self::assertSame([true, 'WIN1252'], $out['after a close']);
        if (\extension_loaded('interbase')) {
            $ext = $this->iniScenario(true);
            unset($ext['implementation'], $out['implementation']);
            if (Server::major() < 3) {
                // without a user, a Firebird 3+ client is refused by a 2.5 service manager before it asks for one
                self::assertSame('ibase_service_attach(): connection rejected by remote interface', $ext['warnings'][1]);
                self::assertStringStartsWith('ibase_service_attach(): Cannot attach to services manager', $out['warnings'][1]);
                unset($ext['warnings'][1], $out['warnings'][1]);
            }
            self::assertSame($ext, $out);
        }
    }

    public function testSameResultsAsPhpFirebird(): void
    {
        if (!\extension_loaded('interbase')) {
            self::markTestSkipped('The interbase extension (php-firebird) is not loaded, nothing to compare with');
        }
        $ext = $this->scenario(true);
        $pure = $this->scenario(false);
        unset($ext['implementation'], $pure['implementation']);
        // not run with the extension, see the scenario
        unset($pure['set event handler'], $pure['event handler calls'], $pure['free event handler']);
        // Known, wanted differences (README, "Differences from php-firebird"):
        // 1. php-firebird 6.1.1 calls INT128 and NUMERIC(38) columns "VARCHAR"; this library names the type
        if (isset($ext['firebird 4 field info'])) {
            self::assertSame(['VARCHAR', 'VARCHAR'], \array_slice($ext['firebird 4 field info'], 0, 2));
            self::assertSame(['INT128', 'NUMERIC(38,4)'], \array_slice($pure['firebird 4 field info'], 0, 2));
            $ext['firebird 4 field info'] = \array_slice($ext['firebird 4 field info'], 2);
            $pure['firebird 4 field info'] = \array_slice($pure['firebird 4 field info'], 2);
        }
        // 2. a Firebird 5 client library against a Firebird 6 server quotes object names in messages twice
        if (Server::major() >= 6) {
            $ext['warnings'] = str_replace('""', '"', $ext['warnings']);
        }
        self::assertSame(array_keys($ext), array_keys($pure));
        $different = [];
        foreach ($ext as $label => $value) {
            if (json_encode($value) !== json_encode($pure[$label])) {
                $different[$label] = ['php-firebird' => $value, 'firebird-pure' => $pure[$label]];
            }
        }
        self::assertSame([], $different, (string) json_encode($different, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRETTY_PRINT));
    }
}
