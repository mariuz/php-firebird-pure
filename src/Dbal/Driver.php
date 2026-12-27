<?php

declare(strict_types=1);

namespace FirebirdPure\Dbal;

use Doctrine\DBAL\Driver\API\ExceptionConverter as ExceptionConverterInterface;
use FirebirdPure\Connection as Low;
use FirebirdPure\FirebirdException;
use Satag\DoctrineFirebirdDriver\Driver\FirebirdDriver;

/**
 * A Doctrine DBAL 4 driver on the low-level API of this library: no PDO in between.
 *
 * The SQL platforms and the schema manager are those of satag/doctrine-firebird-driver, which this driver extends; its
 * own driver needs a PHP extension. Parameters, as for DriverManager::getConnection(): host, port, dbname (the
 * database path or alias on the server), user, password, charset (default UTF8), role, and in driverOptions any
 * option of FirebirdPure\Connection (wireCrypt, authPlugin, timeout, searchPath, ...).
 *
 *     DriverManager::getConnection(['driverClass' => \FirebirdPure\Dbal\Driver::class, 'host' => 'db1',
 *         'dbname' => '/data/app.fdb', 'user' => 'SYSDBA', 'password' => '...']);
 */
final class Driver extends FirebirdDriver
{
    public function connect(#[\SensitiveParameter] array $params): Connection
    {
        require_once __DIR__ . '/functions.php';
        $this->firebirdOptions = $params['firebird'] ?? [];
        $options = [
            'host' => $params['host'] ?? 'localhost',
            'database' => $params['dbname'] ?? '',
            'user' => $params['user'] ?? 'SYSDBA',
            'password' => $params['password'] ?? '',
            'charset' => $params['charset'] ?? 'UTF8',
            'role' => $params['role'] ?? '',
        ];
        if (isset($params['port'])) {
            $options['port'] = (int) $params['port'];
        }
        $options += $params['driverOptions'] ?? [];
        try {
            return new Connection(new Low($options));
        } catch (FirebirdException $e) {
            throw Exception::from($e);
        }
    }

    public function getExceptionConverter(): ExceptionConverterInterface
    {
        return new ExceptionConverter();
    }
}
