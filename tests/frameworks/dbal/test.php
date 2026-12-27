<?php
// Doctrine DBAL 4 with the Firebird platform of satag/doctrine-firebird-driver: over DBAL's PDO driver layer on
// FirebirdPure\PDO (DRIVER=pure) or pdo_firebird (DRIVER=native), or with this library's own FirebirdPure\Dbal\Driver
// (DRIVER=dbal)
error_reporting(E_ALL & ~E_DEPRECATED);
// run.sh installs the packages outside the project, so that PHPUnit does not find their tests
require getenv('FW_VENDOR') . '/autoload.php';
require dirname(__DIR__, 3) . '/src/autoload.php';

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Satag\DoctrineFirebirdDriver\Driver\FirebirdDriver;

final class PdoFirebirdDriver extends FirebirdDriver
{
    public function connect(array $params): \Doctrine\DBAL\Driver\Connection
    {
        $dsn = "firebird:dbname={$params['host']}/3050:{$params['dbname']};charset=UTF8";
        $opts = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];
        $pdo = getenv('DRIVER') === 'pure'
            ? new \FirebirdPure\PDO($dsn, $params['user'], $params['password'], $opts)
            : new \PDO($dsn, $params['user'], $params['password'], $opts);
        return new \Doctrine\DBAL\Driver\PDO\Connection($pdo);
    }
}

$out = [];
$step = function (string $name, callable $f) use (&$out) {
    try {
        $out[$name] = $f();
    } catch (\Throwable $e) {
        $m = preg_replace('/SQLSTATE\[(\w+)\](?:: [^:]+: (-?\d+)| \[(-?\d+)\])/', 'SQLSTATE[$1] $2$3', $e->getMessage());
        $out[$name] = 'ERROR ' . get_class($e) . ': ' . preg_replace('/\s+/', ' ', substr($m, 0, 300));
    }
};

$conn = DriverManager::getConnection([
    'driverClass' => getenv('DRIVER') === 'dbal' ? \FirebirdPure\Dbal\Driver::class : PdoFirebirdDriver::class,
    'host' => getenv('FB_HOST'),
    'dbname' => getenv('FB_DB'),
    'user' => 'SYSDBA',
    'password' => getenv('FB_PASSWORD'),
    // ATTR_SERVER_VERSION differs between the drivers (see the README), so the package would choose its Firebird5Platform
    // for one and its generic FirebirdPlatform for the other. Both get the generic one, which pdo_firebird's version gives:
    // the package's Firebird5Platform fails on both drivers ("conversion error from string "1"" when creating tables).
    'serverVersion' => '2.5',
]);

$step('platform', fn () => (new ReflectionClass($conn->getDatabasePlatform()))->getShortName());
$step('create schema', function () use ($conn) {
    $schema = new Schema();
    $t = $schema->createTable('items');
    $t->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
    $t->addColumn('name', Types::STRING, ['length' => 60]);
    $t->addColumn('note', Types::TEXT, ['notnull' => false]);
    $t->addColumn('qty', Types::BIGINT, ['default' => 0]);
    $t->addColumn('price', Types::DECIMAL, ['precision' => 10, 'scale' => 2, 'notnull' => false]);
    $t->addColumn('ratio', Types::FLOAT, ['notnull' => false]);
    $t->addColumn('active', Types::BOOLEAN, ['default' => true]);
    $t->addColumn('born', Types::DATE_IMMUTABLE, ['notnull' => false]);
    $t->addColumn('stamp', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
    $t->addColumn('data', Types::BLOB, ['notnull' => false]);
    $t->addColumn('tags', Types::JSON, ['notnull' => false]);
    $t->setPrimaryKey(['id']);
    $t->addUniqueIndex(['name'], 'items_name_uq');
    $c = $schema->createTable('notes');
    $c->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
    $c->addColumn('item_id', Types::INTEGER);
    $c->addColumn('body', Types::STRING, ['length' => 200]);
    $c->setPrimaryKey(['id']);
    $c->addForeignKeyConstraint('items', ['item_id'], ['id'], [], 'notes_item_fk');
    foreach ($schema->toSql($conn->getDatabasePlatform()) as $sql) {
        $conn->executeStatement($sql);
    }
    return true;
});
$step('list tables', fn () => array_map('strtolower', $conn->createSchemaManager()->listTableNames()));
$step('introspect', function () use ($conn) {
    $t = $conn->createSchemaManager()->introspectTable('items');
    $cols = [];
    foreach ($t->getColumns() as $col) {
        $cols[strtolower($col->getName())] = [(new ReflectionClass($col->getType()))->getShortName(), $col->getNotnull(), $col->getLength(), $col->getPrecision(), $col->getScale()];
    }
    $idx = array_map(fn ($i) => array_map('strtolower', $i->getColumns()), $t->getIndexes());
    ksort($idx);
    return [$cols, $idx];
});
$step('insert', function () use ($conn) {
    $n = 0;
    $n += $conn->insert('items', ['name' => 'apple', 'note' => str_repeat('é☃', 4000), 'qty' => 9007199254740993, 'price' => '1.25', 'ratio' => 0.5, 'active' => 1, 'born' => new DateTimeImmutable('2026-12-24'), 'stamp' => new DateTimeImmutable('2026-12-24 10:11:12'), 'data' => "\x00\xff\x01", 'tags' => ['a', 'b']],
        ['born' => Types::DATE_IMMUTABLE, 'stamp' => Types::DATETIME_IMMUTABLE, 'data' => ParameterType::LARGE_OBJECT, 'tags' => Types::JSON, 'qty' => ParameterType::INTEGER]);
    $n += $conn->insert('items', ['name' => 'pear', 'qty' => 2, 'active' => 0]);
    $n += $conn->insert('items', ['name' => 'plum', 'qty' => 3, 'price' => '-0.05'], []);
    return $n;
});
$step('lastInsertId', fn () => $conn->lastInsertId());
$step('fetchAllAssociative', fn () => array_map(fn ($r) => array_change_key_case($r), $conn->fetchAllAssociative('select id, name, qty, price, ratio, active, born, stamp from items order by id')));
$step('convert types', function () use ($conn) {
    $r = array_change_key_case($conn->fetchAssociative('select * from items where id = ?', [1]));
    $p = $conn->getDatabasePlatform();
    $t = fn ($name, $v) => \Doctrine\DBAL\Types\Type::getType($name)->convertToPHPValue($v, $p);
    return [mb_strlen($t(Types::TEXT, $r['note'])), bin2hex(stream_get_contents($t(Types::BLOB, $r['data']))), $t(Types::JSON, $r['tags']), $t(Types::BOOLEAN, $r['active']), $t(Types::DATETIME_IMMUTABLE, $r['stamp'])->format('c')];
});
$step('query builder', function () use ($conn) {
    $qb = $conn->createQueryBuilder();
    return $qb->select('i.name', 'i.qty')->from('items', 'i')->where($qb->expr()->gt('i.qty', ':q'))->setParameter('q', 1)
        ->orderBy('i.name', 'DESC')->setFirstResult(1)->setMaxResults(1)->fetchAllNumeric();
});
$step('array parameter', fn () => $conn->fetchFirstColumn('select name from items where id in (?) order by id', [[1, 3]], [ArrayParameterType::INTEGER]));
$step('named parameters', fn () => $conn->fetchOne('select count(*) from items where name like :n or qty = :q', ['n' => 'p%', 'q' => 9007199254740993]));
$step('update', fn () => $conn->update('items', ['price' => '9.99', 'active' => 1], ['name' => 'pear']));
$step('foreign key', function () use ($conn) {
    $conn->insert('notes', ['item_id' => 1, 'body' => 'ok']);
    try {
        $conn->insert('notes', ['item_id' => 99, 'body' => 'bad']);
    } catch (\Doctrine\DBAL\Exception\DriverException $e) {
        return (new ReflectionClass($e))->getShortName() . ' ' . $e->getSQLState();
    }
    return 'no error';
});
$step('unique', function () use ($conn) {
    try {
        $conn->insert('items', ['name' => 'apple']);
    } catch (\Doctrine\DBAL\Exception\DriverException $e) {
        return (new ReflectionClass($e))->getShortName() . ' ' . $e->getSQLState();
    }
    return 'no error';
});
$step('syntax error', function () use ($conn) {
    try {
        $conn->executeQuery('selec 1 from rdb$database');
    } catch (\Doctrine\DBAL\Exception\DriverException $e) {
        return (new ReflectionClass($e))->getShortName() . ' ' . $e->getSQLState();
    }
});
$step('transactional rollback', function () use ($conn) {
    try {
        $conn->transactional(function ($c) {
            $c->insert('items', ['name' => 'gone']);
            throw new RuntimeException('x');
        });
    } catch (RuntimeException) {
    }
    return $conn->fetchOne("select count(*) from items where name = 'gone'");
});
$step('nested savepoints', function () use ($conn) {
    $conn->beginTransaction();
    $conn->insert('items', ['name' => 'outer']);
    $conn->beginTransaction();
    $conn->insert('items', ['name' => 'inner']);
    $conn->rollBack();
    $conn->commit();
    return $conn->fetchFirstColumn("select name from items where name in ('outer', 'inner')");
});
$step('iterate', function () use ($conn) {
    $names = [];
    foreach ($conn->iterateKeyValue('select id, name from items order by id') as $k => $v) {
        $names[$k] = $v;
    }
    return $names;
});
$step('schema diff', function () use ($conn) {
    $sm = $conn->createSchemaManager();
    $from = $sm->introspectSchema();
    $to = clone $from;
    $to->getTable('items')->addColumn('extra', Types::STRING, ['length' => 20, 'notnull' => false]);
    $diff = $sm->createComparator()->compareSchemas($from, $to);
    foreach ($conn->getDatabasePlatform()->getAlterSchemaSQL($diff) as $sql) {
        $conn->executeStatement($sql);
    }
    return $sm->introspectTable('items')->hasColumn('extra');
});
// DBAL binds its boolean type with PDO::PARAM_BOOL, which pdo_firebird refuses for a column that is not BOOLEAN
// ("Binding arrays/objects is not supported"); run.sh leaves this step out of the comparison
// last, since it uses up an identity value on one driver only
$step('boolean parameter', function () use ($conn) {
    $n = $conn->insert('items', ['name' => 'bool', 'active' => true], ['active' => Types::BOOLEAN]);
    $conn->delete('items', ['name' => 'bool']);
    return $n;
});
$step('drop', function () use ($conn) {
    $sm = $conn->createSchemaManager();
    $sm->dropTable('notes');
    $sm->dropTable('items');
    return array_map('strtolower', $sm->listTableNames());
});
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), "\n";
