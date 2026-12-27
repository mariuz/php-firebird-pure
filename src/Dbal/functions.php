<?php

declare(strict_types=1);

// Loaded by FirebirdPure\Dbal\Driver::connect(). The schema manager of satag/doctrine-firebird-driver creates databases
// with fbird_create_database(), a function of the extension that package's own driver needs; php-firebird and this
// library's ibase-style API do not have it. Defined here only when it is missing.

if (!function_exists('fbird_create_database')) {
    /**
     * Create a database and return a link to it, as fbird_connect() would.
     *
     * @return mixed the link, or false on failure (fbird_errmsg() then tells why)
     */
    function fbird_create_database(string $database, ?string $user = null, #[\SensitiveParameter] ?string $password = null, ?string $charset = null, ?int $pageSize = null): mixed
    {
        $options = \FirebirdPure\Dsn::parseDatabase($database) + [
            'user' => $user ?? 'SYSDBA',
            'password' => $password ?? '',
            'charset' => $charset ?? 'UTF8',
            'create' => true,
        ];
        if ($pageSize !== null) {
            $options['pageSize'] = $pageSize;
        }
        try {
            (new \FirebirdPure\Connection($options + \FirebirdPure\Ibase\Runtime::$connectionOptions))->close();
        } catch (\FirebirdPure\FirebirdException $e) {
            trigger_error('fbird_create_database(): ' . $e->getMessage(), E_USER_WARNING);
            return false;
        }
        return fbird_connect($database, $user ?? '', $password ?? '');
    }
}
