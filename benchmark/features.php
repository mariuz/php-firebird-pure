<?php

/**
 * What the driver implements, for the benchmark page (benchmark/site.php). Keep it in step with README.md.
 * Each release's copy is saved next to its results, so the page shows how the list changed from release to release.
 *
 *   php benchmark/features.php        prints the list as JSON
 *
 * status: "yes" implemented and tested, "partial" implemented with limits (see note), "no" not implemented.
 *
 * @return list<array{area:string, feature:string, status:string, note?:string}>
 */

declare(strict_types=1);

$features = [
    // ---------------------------------------------------------------- servers and protocol
    ['area' => 'Servers and protocol', 'feature' => 'Firebird 3.0, 4.0, 5.0, 6.0 snapshot', 'status' => 'yes'],
    ['area' => 'Servers and protocol', 'feature' => 'Firebird 2.5 (protocol 12)', 'status' => 'yes', 'note' => 'Legacy_Auth must be named; no encryption or compression'],
    ['area' => 'Servers and protocol', 'feature' => 'Protocols 10 and 11 (Firebird 2.0, 2.1)', 'status' => 'yes', 'note' => 'tested over Firebird 2.5 only, which still accepts them; no cancel'],
    ['area' => 'Servers and protocol', 'feature' => 'Protocol versions 13 to 20', 'status' => 'yes', 'note' => 'maxProtocol limits it'],
    ['area' => 'Servers and protocol', 'feature' => 'Srp256 and Srp authentication', 'status' => 'yes'],
    ['area' => 'Servers and protocol', 'feature' => 'Legacy_Auth authentication', 'status' => 'yes', 'note' => 'only when named; no wire encryption'],
    ['area' => 'Servers and protocol', 'feature' => 'Win_Sspi and other plugins', 'status' => 'no'],
    ['area' => 'Servers and protocol', 'feature' => 'Wire encryption: ChaCha64, ChaCha, Arc4', 'status' => 'yes', 'note' => 'ChaCha needs ext-openssl'],
    ['area' => 'Servers and protocol', 'feature' => 'Keys of encrypted databases (crypt callback)', 'status' => 'yes', 'note' => 'tested with the example plugins'],
    ['area' => 'Servers and protocol', 'feature' => 'Wire compression (zlib)', 'status' => 'yes', 'note' => 'needs ext-zlib; off by default'],
    ['area' => 'Servers and protocol', 'feature' => 'Scrollable cursors (protocol 18)', 'status' => 'yes', 'note' => 'Firebird 5 and later'],
    ['area' => 'Servers and protocol', 'feature' => 'BLOBs sent with the rows (protocol 19)', 'status' => 'yes', 'note' => 'Firebird 5 (tested with 5.0.4)'],
    ['area' => 'Servers and protocol', 'feature' => 'Prepare flags, scripts without SET TERM (protocol 20)', 'status' => 'yes', 'note' => 'Firebird 6'],
    ['area' => 'Servers and protocol', 'feature' => 'Embedded and local (non-TCP) connections', 'status' => 'no'],
    // ---------------------------------------------------------------- SQL
    ['area' => 'SQL and types', 'feature' => 'Prepare, execute, fetch in batches, RETURNING, procedures', 'status' => 'yes'],
    ['area' => 'SQL and types', 'feature' => 'Transactions with any parameter block, retaining', 'status' => 'yes'],
    ['area' => 'SQL and types', 'feature' => 'Transactions over several databases (two-phase commit)', 'status' => 'yes', 'note' => 'also limbo recovery'],
    ['area' => 'SQL and types', 'feature' => 'BLOBs: write, read, information, as parameters and columns', 'status' => 'yes'],
    ['area' => 'SQL and types', 'feature' => 'INT128, DECFLOAT, WITH TIME ZONE types (Firebird 4)', 'status' => 'yes', 'note' => 'DECFLOAT as text'],
    ['area' => 'SQL and types', 'feature' => 'ARRAY columns', 'status' => 'yes', 'note' => 'whole arrays, as PHP arrays'],
    ['area' => 'SQL and types', 'feature' => 'Batch API', 'status' => 'yes', 'note' => 'Firebird 4 and later; low-level API only'],
    ['area' => 'SQL and types', 'feature' => 'Statement timeouts', 'status' => 'yes', 'note' => 'Firebird 4 and later'],
    ['area' => 'SQL and types', 'feature' => 'Idle timeouts', 'status' => 'yes', 'note' => 'Firebird 4 and later'],
    ['area' => 'SQL and types', 'feature' => 'Cancelling a running statement', 'status' => 'yes', 'note' => 'from a signal handler (ext-pcntl)'],
    ['area' => 'SQL and types', 'feature' => 'Events (POST_EVENT)', 'status' => 'yes', 'note' => 'needs a second TCP connection to the server'],
    ['area' => 'SQL and types', 'feature' => 'Services API (backup, restore, users, statistics, limbo)', 'status' => 'yes', 'note' => 'backups also to and from this computer'],
    ['area' => 'SQL and types', 'feature' => 'nbackup and trace sessions (Services API)', 'status' => 'yes', 'note' => 'nbackup GUIDs, in-place restore, fixup and history clean-up on Firebird 4 and later; auto admin mapping'],
    // ---------------------------------------------------------------- APIs
    ['area' => 'PHP APIs', 'feature' => 'PDO style (FirebirdPure\\PDO), compared with pdo_firebird', 'status' => 'yes', 'note' => '141 checks equal'],
    ['area' => 'PHP APIs', 'feature' => 'PDO::FETCH_LAZY, ATTR_STATEMENT_CLASS', 'status' => 'yes', 'note' => 'compared with pdo_firebird; the row class is FirebirdPure\\PDORow'],
    ['area' => 'SQL and types', 'feature' => 'Firebird 6 schemas: search path, schema in column metadata', 'status' => 'yes', 'note' => 'the schema in getColumnMeta(); pdo_firebird does not report it'],
    ['area' => 'PHP APIs', 'feature' => 'LOCK_TIMEOUT (NO WAIT, lock timeout) in the PDO style', 'status' => 'yes', 'note' => 'as proposed for pdo_firebird in php/php-src#26359, not merged yet'],
    ['area' => 'PHP APIs', 'feature' => 'Persistent connections', 'status' => 'yes', 'note' => 'PDO ATTR_PERSISTENT and ibase_pconnect with the ibase.*_persistent settings, compared with pdo_firebird and php-firebird; kept for the life of the PHP process'],
    ['area' => 'PHP APIs', 'feature' => 'ibase_* / fbird_* functions, compared with php-firebird', 'status' => 'yes', 'note' => 'all functions and ibase.* settings; handles are objects'],
    ['area' => 'PHP APIs', 'feature' => 'firebird_* functions, usable next to php-firebird', 'status' => 'yes', 'note' => 'same functions as ibase_*; tested side by side with the extension'],
    ['area' => 'PHP APIs', 'feature' => 'Low-level Connection and Statement classes', 'status' => 'yes'],
    ['area' => 'PHP APIs', 'feature' => 'PHP 8.1 to 8.6, 64-bit', 'status' => 'yes', 'note' => 'tested on Linux only'],
    ['area' => 'PHP APIs', 'feature' => 'Doctrine DBAL 4 driver of its own (FirebirdPure\\Dbal\\Driver)', 'status' => 'yes', 'note' => 'DBAL functional tests: no failure that pdo_firebird does not have too; platforms of satag/doctrine-firebird-driver'],
    ['area' => 'PHP APIs', 'feature' => 'Laravel, Doctrine DBAL, Doctrine ORM and Yii 2', 'status' => 'yes', 'note' => 'one scenario each, same results as on pdo_firebird'],
    ['area' => 'PHP APIs', 'feature' => 'PHP on Windows', 'status' => 'yes', 'note' => 'tested with the windows.php.net builds of PHP 8.6 and 8.1, x64'],
    ['area' => 'PHP APIs', 'feature' => '32-bit PHP', 'status' => 'yes', 'note' => 'BIGINT as decimal strings, as the extensions do there; tested with PHP 8.4 for i386'],
];

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    echo json_encode($features, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
}

return $features;
