<?php

/**
 * The ibase_* functions of php-firebird (the "interbase" extension), on top of the pure PHP driver, and the same
 * functions as firebird_*.
 * The ibase_* and fbird_* names are defined only when the extension is not loaded. The firebird_* names, which the
 * extension does not use, are always defined, so this library can be used next to the extension. Handles are objects,
 * not resources, and belong to the functions that made them. See README.md for what is implemented.
 */

// in a function, so that requiring this file at the top level leaves the caller's variables alone
(static function (): void {
    foreach ([
        'IBASE_DEFAULT' => 0, 'IBASE_CREATE' => 0, 'IBASE_TEXT' => 1, 'IBASE_FETCH_BLOBS' => 1, 'IBASE_FETCH_ARRAYS' => 2,
        'IBASE_UNIXTIME' => 4, 'IBASE_PHPDATE' => 8,
        'IBASE_WRITE' => 1, 'IBASE_READ' => 2, 'IBASE_CONCURRENCY' => 4, 'IBASE_COMMITTED' => 8, 'IBASE_CONSISTENCY' => 16,
        'IBASE_REC_NO_VERSION' => 32, 'IBASE_REC_VERSION' => 64, 'IBASE_WAIT' => 128, 'IBASE_NOWAIT' => 256, 'IBASE_LOCK_TIMEOUT' => 512,
        'IBASE_BKP_IGNORE_CHECKSUMS' => 1, 'IBASE_BKP_IGNORE_LIMBO' => 2, 'IBASE_BKP_METADATA_ONLY' => 4,
        'IBASE_BKP_NO_GARBAGE_COLLECT' => 8, 'IBASE_BKP_OLD_DESCRIPTIONS' => 16, 'IBASE_BKP_NON_TRANSPORTABLE' => 32,
        'IBASE_BKP_CONVERT' => 64, 'IBASE_RES_DEACTIVATE_IDX' => 256, 'IBASE_RES_NO_SHADOW' => 512,
        'IBASE_RES_NO_VALIDITY' => 1024, 'IBASE_RES_ONE_AT_A_TIME' => 2048, 'IBASE_RES_REPLACE' => 4096,
        'IBASE_RES_CREATE' => 8192, 'IBASE_RES_USE_ALL_SPACE' => 16384, 'IBASE_PRP_PAGE_BUFFERS' => 5,
        'IBASE_PRP_SWEEP_INTERVAL' => 6, 'IBASE_PRP_SHUTDOWN_DB' => 7, 'IBASE_PRP_DENY_NEW_TRANSACTIONS' => 10,
        'IBASE_PRP_DENY_NEW_ATTACHMENTS' => 9, 'IBASE_PRP_RESERVE_SPACE' => 11, 'IBASE_PRP_RES_USE_FULL' => 35,
        'IBASE_PRP_RES' => 36, 'IBASE_PRP_WRITE_MODE' => 12, 'IBASE_PRP_WM_ASYNC' => 37, 'IBASE_PRP_WM_SYNC' => 38,
        'IBASE_PRP_ACCESS_MODE' => 13, 'IBASE_PRP_AM_READONLY' => 39, 'IBASE_PRP_AM_READWRITE' => 40,
        'IBASE_PRP_SET_SQL_DIALECT' => 14, 'IBASE_PRP_ACTIVATE' => 256, 'IBASE_PRP_DB_ONLINE' => 512, 'IBASE_RPR_CHECK_DB' => 16,
        'IBASE_RPR_IGNORE_CHECKSUM' => 32, 'IBASE_RPR_KILL_SHADOWS' => 64, 'IBASE_RPR_MEND_DB' => 4,
        'IBASE_RPR_VALIDATE_DB' => 1, 'IBASE_RPR_FULL' => 128, 'IBASE_RPR_SWEEP_DB' => 2, 'IBASE_STS_DATA_PAGES' => 1,
        'IBASE_STS_DB_LOG' => 2, 'IBASE_STS_HDR_PAGES' => 4, 'IBASE_STS_IDX_PAGES' => 8, 'IBASE_STS_SYS_RELATIONS' => 16,
        'IBASE_SVC_SERVER_VERSION' => 55, 'IBASE_SVC_IMPLEMENTATION' => 56, 'IBASE_SVC_GET_ENV' => 59,
        'IBASE_SVC_GET_ENV_LOCK' => 60, 'IBASE_SVC_GET_ENV_MSG' => 61, 'IBASE_SVC_USER_DBPATH' => 58,
        'IBASE_SVC_SVR_DB_INFO' => 50, 'IBASE_SVC_GET_USERS' => 68,
    ] as $name => $value) {
        if (!defined($name)) {
            define($name, $value);
        }
    }
})();

if (!function_exists('firebird_connect')) {
    require __DIR__ . '/Ibase/firebird_functions.php';
}
if (!function_exists('ibase_connect')) {
    require __DIR__ . '/Ibase/functions.php';
}
