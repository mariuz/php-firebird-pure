<?php

/**
 * The ibase_* functions of php-firebird (the "interbase" extension), on top of the pure PHP driver.
 * They are defined only when the extension is not loaded. Handles are objects, not resources.
 * See README.md for what is implemented.
 */

use FirebirdPure\Ibase\Runtime as R;

if (function_exists('ibase_connect')) {
    return;
}

foreach ([
    'IBASE_DEFAULT' => 0, 'IBASE_CREATE' => 0, 'IBASE_TEXT' => 1, 'IBASE_FETCH_BLOBS' => 1, 'IBASE_FETCH_ARRAYS' => 2,
    'IBASE_UNIXTIME' => 4, 'IBASE_PHPDATE' => 8,
    'IBASE_WRITE' => 1, 'IBASE_READ' => 2, 'IBASE_CONCURRENCY' => 4, 'IBASE_COMMITTED' => 8, 'IBASE_CONSISTENCY' => 16,
    'IBASE_REC_NO_VERSION' => 32, 'IBASE_REC_VERSION' => 64, 'IBASE_WAIT' => 128, 'IBASE_NOWAIT' => 256, 'IBASE_LOCK_TIMEOUT' => 512,
] as $name => $value) {
    if (!defined($name)) {
        define($name, $value);
    }
}
unset($name, $value);

require __DIR__ . '/Ibase/functions.php';
