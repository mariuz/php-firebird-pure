<?php
// DBAL's autoloader, then this library's (FirebirdPure\Dbal\Driver extends a class of satag/doctrine-firebird-driver)
require getcwd() . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/src/autoload.php';
require dirname(__DIR__, 2) . '/src/Dbal/functions.php';

/** For comparison (DRIVER=pdo_firebird in run.sh): the same platform over pdo_firebird, through DBAL's PDO layer */
final class PdoFirebirdComparisonDriver extends \Satag\DoctrineFirebirdDriver\Driver\FirebirdDriver
{
    public function connect(array $params): \Doctrine\DBAL\Driver\Connection
    {
        $dsn = 'firebird:dbname=' . ($params['host'] ?? 'localhost') . '/' . ($params['port'] ?? 3050) . ':' . ($params['dbname'] ?? '') . ';charset=UTF8';
        try {
            $pdo = new \PDO($dsn, $params['user'] ?? '', $params['password'] ?? '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException $e) {
            throw \Doctrine\DBAL\Driver\PDO\Exception::new($e);
        }
        return new \Doctrine\DBAL\Driver\PDO\Connection($pdo);
    }

    public function getExceptionConverter(): \Doctrine\DBAL\Driver\API\ExceptionConverter
    {
        return new \Satag\DoctrineFirebirdDriver\Driver\Firebird\ExceptionConverter();
    }
}
