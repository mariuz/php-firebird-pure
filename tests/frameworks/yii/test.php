<?php
// Yii 2's database layer (yii\db) with edgardmessias/yii2-firebird, on FirebirdPure\PDO (DRIVER=pure, through
// yii\db\Connection::$pdoClass) or pdo_firebird (DRIVER=native)
error_reporting(E_ALL & ~E_DEPRECATED);
define('YII_DEBUG', false);
define('YII_ENABLE_ERROR_HANDLER', false);
require getenv('FW_VENDOR') . '/autoload.php';
require getenv('FW_VENDOR') . '/yiisoft/yii2/Yii.php';
require dirname(__DIR__, 3) . '/src/autoload.php';

use yii\db\ActiveRecord;
use yii\db\Query;
use yii\db\Schema;

class Item extends ActiveRecord
{
    public static function tableName(): string
    {
        return 'items';
    }
}

$out = [];
$step = function (string $name, callable $f) use (&$out) {
    try {
        $out[$name] = $f();
    } catch (\Throwable $e) {
        $m = preg_replace('/SQLSTATE\[(\w+)\](?:: [^:]+: (-?\d+)| \[(-?\d+)\])/', 'SQLSTATE[$1] $2$3', $e->getMessage());
        $m = preg_replace('/\s*The SQL being executed was:.*$/s', '', $m);
        $out[$name] = 'ERROR ' . get_class($e) . ': ' . preg_replace('/\s+/', ' ', substr($m, 0, 300));
    }
};

// The package's own PDO class, PdoAdapter, extends \PDO: it sets the attributes below, and runs transactions as
// exec('SET TRANSACTION') and exec('COMMIT'), which fail on the pdo_firebird of PHP 8.6 ("invalid transaction handle").
// Both drivers get the same attributes here, and PDO's own transactions.
$db = [
    'class' => \edgardmessias\db\firebird\Connection::class,
    'dsn' => 'firebird:dbname=' . getenv('FB_HOST') . '/3050:' . getenv('FB_DB') . ';charset=UTF8',
    'username' => 'SYSDBA',
    'password' => getenv('FB_PASSWORD'),
    'pdoClass' => getenv('DRIVER') === 'pure' ? \FirebirdPure\PDO::class : \PDO::class,
    'attributes' => [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_CASE => \PDO::CASE_LOWER, \PDO::ATTR_FETCH_TABLE_NAMES => false],
];
new yii\console\Application(['id' => 'fw', 'basePath' => __DIR__, 'components' => ['db' => $db]]);
$conn = Yii::$app->db;

$step('pdo class', fn () => get_class($conn->getMasterPdo()));
$step('create table', function () use ($conn) {
    $conn->createCommand()->createTable('items', [
        'id' => Schema::TYPE_PK,
        'name' => Schema::TYPE_STRING . '(60) NOT NULL',
        'note' => Schema::TYPE_TEXT,
        'qty' => Schema::TYPE_BIGINT . ' DEFAULT 0',
        'price' => Schema::TYPE_DECIMAL . '(10,2)',
        'born' => Schema::TYPE_DATE,
        'stamp' => Schema::TYPE_TIMESTAMP . ' DEFAULT NULL',
    ])->execute();
    $conn->createCommand()->createIndex('items_name_uq', 'items', 'name', true)->execute();
    return $conn->getSchema()->getTableNames('', true);
});
$step('table schema', function () use ($conn) {
    $t = $conn->getTableSchema('items', true);
    $cols = [];
    foreach ($t->columns as $c) {
        $cols[$c->name] = [$c->type, $c->phpType, $c->allowNull, $c->size, $c->scale, $c->autoIncrement];
    }
    return [$t->primaryKey, $cols];
});
$step('insert', function () use ($conn) {
    $n = $conn->createCommand()->insert('items', ['name' => 'apple', 'note' => str_repeat('é☃', 4000), 'qty' => 9007199254740993, 'price' => '1.25', 'born' => '2026-12-24', 'stamp' => '2026-12-24 10:11:12'])->execute();
    return $n + $conn->createCommand()->batchInsert('items', ['name', 'qty', 'price'], [['pear', 2, '2.00'], ['plum', 3, '-0.05']])->execute();
});
$step('query all', fn () => (new Query())->select(['id', 'name', 'qty', 'price', 'born', 'stamp'])->from('items')->orderBy('id')->all());
$step('long text', fn () => mb_strlen((new Query())->select('note')->from('items')->where(['name' => 'apple'])->scalar()));
$step('query limit', fn () => (new Query())->select('name')->from('items')->where(['>', 'qty', 1])->orderBy(['name' => SORT_DESC])->offset(1)->limit(1)->column());
$step('in condition', fn () => (new Query())->select('name')->from('items')->where(['id' => [1, 3]])->orderBy('id')->column());
$step('count and sum', fn () => [(new Query())->from('items')->count(), (new Query())->from('items')->sum('qty')]);
$step('active record', function () {
    $i = new Item();
    $i->name = 'fig';
    $i->qty = 7;
    $i->price = '4.50';
    $saved = $i->save();
    $found = Item::findOne(['name' => 'fig']);
    $found->qty = 8;
    $found->save();
    return [$saved, $i->id !== null, Item::find()->where(['name' => 'fig'])->asArray()->one()['qty'] ?? null, Item::find()->count()];
});
$step('active record delete', function () {
    Item::findOne(['name' => 'fig'])->delete();
    return Item::find()->select('name')->orderBy('name')->column();
});
$step('update', fn () => $conn->createCommand()->update('items', ['price' => '9.99'], ['name' => 'pear'])->execute());
$step('unique violation', function () use ($conn) {
    try {
        $conn->createCommand()->insert('items', ['name' => 'apple'])->execute();
    } catch (\yii\db\Exception $e) {
        return [get_class($e), $e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null];
    }
    return 'no error';
});
$step('transaction rollback', function () use ($conn) {
    $tr = $conn->beginTransaction();
    $conn->createCommand()->insert('items', ['name' => 'gone'])->execute();
    $tr->rollBack();
    return (new Query())->from('items')->where(['name' => 'gone'])->count();
});
$step('transaction commit', function () use ($conn) {
    $conn->transaction(function ($db) {
        $db->createCommand()->insert('items', ['name' => 'kept'])->execute();
    });
    return (new Query())->from('items')->where(['name' => 'kept'])->count();
});
$step('quoting', fn () => [$conn->quoteValue("it's"), $conn->quoteTableName('items'), $conn->quoteColumnName('name')]);
$step('drop table', function () use ($conn) {
    $conn->createCommand()->dropTable('items')->execute();
    return $conn->getSchema()->getTableNames('', true);
});
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), "\n";
