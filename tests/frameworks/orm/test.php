<?php
// Doctrine ORM 3 with the Firebird platform of satag/doctrine-firebird-driver: over DBAL's PDO driver layer on
// FirebirdPure\PDO (DRIVER=pure) or pdo_firebird (DRIVER=native), or with FirebirdPure\Dbal\Driver (DRIVER=dbal)
error_reporting(E_ALL & ~E_DEPRECATED);
require getenv('FW_VENDOR') . '/autoload.php';
require dirname(__DIR__, 3) . '/src/autoload.php';

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\ORM\Tools\SchemaTool;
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

#[ORM\Entity]
#[ORM\Table(name: 'categories')]
class Category
{
    #[ORM\Id, ORM\Column, ORM\GeneratedValue(strategy: 'SEQUENCE'), ORM\SequenceGenerator(sequenceName: 'category_seq')]
    public ?int $id = null;

    /** @var Collection<int,Product> */
    #[ORM\OneToMany(targetEntity: Product::class, mappedBy: 'category')]
    public Collection $products;

    public function __construct(#[ORM\Column(length: 40, unique: true)] public string $name)
    {
        $this->products = new ArrayCollection();
    }
}

// a boolean of its own: pdo_firebird before PHP 8.4.30, 8.5.15 and 8.6.2 refuses DBAL's boolean parameters for a column
// that is not BOOLEAN, which the platform for Firebird 2.5 makes them; run.sh leaves the step out of the comparison
#[ORM\Entity]
#[ORM\Table(name: 'flags')]
class Flag
{
    #[ORM\Id, ORM\Column, ORM\GeneratedValue(strategy: 'SEQUENCE'), ORM\SequenceGenerator(sequenceName: 'flag_seq')]
    public ?int $id = null;

    public function __construct(#[ORM\Column] public bool $enabled)
    {
    }
}

#[ORM\Entity]
#[ORM\Table(name: 'products')]
class Product
{
    #[ORM\Id, ORM\Column, ORM\GeneratedValue(strategy: 'SEQUENCE'), ORM\SequenceGenerator(sequenceName: 'product_seq')]
    public ?int $id = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $description = null;

    public function __construct(
        #[ORM\Column(length: 60)] public string $name,
        #[ORM\Column(type: 'decimal', precision: 10, scale: 2)] public string $price,
        #[ORM\ManyToOne(targetEntity: Category::class, inversedBy: 'products'), ORM\JoinColumn(nullable: false)] public Category $category,
        #[ORM\Column(type: 'datetime_immutable')] public \DateTimeImmutable $created = new \DateTimeImmutable('2026-12-24 10:11:12'),
    ) {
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
    // the same platform on every driver, as in ../dbal/test.php
    'serverVersion' => '2.5',
]);
$config = ORMSetup::createAttributeMetadataConfiguration([__DIR__], true);
if (method_exists($config, 'enableNativeLazyObjects') && PHP_VERSION_ID >= 80400) {
    $config->enableNativeLazyObjects(true);
}
$em = new EntityManager($conn, $config);
$classes = [$em->getClassMetadata(Category::class), $em->getClassMetadata(Product::class), $em->getClassMetadata(Flag::class)];

$step('create schema', function () use ($em, $classes) {
    (new SchemaTool($em))->createSchema($classes);
    return array_map('strtolower', $em->getConnection()->createSchemaManager()->listTableNames());
});
$step('persist and flush', function () use ($em) {
    $fruit = new Category('fruit');
    $veg = new Category('vegetables');
    $em->persist($fruit);
    $em->persist($veg);
    foreach ([['apple', '1.25', $fruit], ['pear', '2.00', $fruit], ['leek', '0.99', $veg]] as [$n, $p, $c]) {
        $prod = new Product($n, $p, $c);
        if ($n === 'apple') {
            $prod->description = str_repeat('é☃', 3000);
        }
        $em->persist($prod);
    }
    $em->flush();
    $em->clear();
    return $em->getConnection()->fetchOne('select count(*) from products');
});
$step('find', function () use ($em) {
    $p = $em->getRepository(Product::class)->findOneBy(['name' => 'apple']);
    return [$p->name, $p->price, $p->created->format('c'), mb_strlen($p->description), $p->category->name];
});
$step('lazy collection', function () use ($em) {
    $em->clear();
    $c = $em->getRepository(Category::class)->findOneBy(['name' => 'fruit']);
    return array_map(fn (Product $p) => $p->name, $c->products->toArray());
});
$step('DQL join', function () use ($em) {
    return $em->createQuery('select p.name, c.name as cat from Product p join p.category c where p.price > :min order by p.price desc')
        ->setParameter('min', '1.00')->getArrayResult();
});
$step('DQL aggregate', function () use ($em) {
    return $em->createQuery('select c.name, count(p.id) as n, sum(p.price) as total from Category c left join c.products p group by c.name order by c.name')
        ->getArrayResult();
});
$step('limit', function () use ($em) {
    return array_map(fn (Product $p) => $p->name, $em->createQuery('select p from Product p order by p.name')->setFirstResult(1)->setMaxResults(1)->getResult());
});
$step('paginator', function () use ($em) {
    $q = $em->createQuery('select p, c from Product p join p.category c order by p.name')->setFirstResult(0)->setMaxResults(2);
    $pg = new Paginator($q, true);
    return [count($pg), array_map(fn (Product $p) => $p->name, iterator_to_array($pg))];
});
$step('update entity', function () use ($em) {
    $p = $em->getRepository(Product::class)->findOneBy(['name' => 'pear']);
    $p->price = '2.50';
    $em->flush();
    $em->clear();
    return $em->getRepository(Product::class)->findOneBy(['name' => 'pear'])->price;
});
$step('DQL update', fn () => $em->createQuery("update Product p set p.price = '0.89' where p.name = 'leek'")->execute());
$step('rollback', function () use ($em) {
    try {
        $em->wrapInTransaction(function (EntityManager $em) {
            $em->persist(new Product('gone', '1.00', $em->getRepository(Category::class)->findOneBy(['name' => 'fruit'])));
            $em->flush();
            throw new RuntimeException('x');
        });
    } catch (RuntimeException) {
    }
    $em->clear();
    return $em->getConnection()->fetchOne("select count(*) from products where name = 'gone'");
});
// a failed transaction closes the entity manager
$em = new EntityManager($conn, $config);
$step('unique violation', function () use ($em) {
    try {
        $em->persist(new Category('fruit'));
        $em->flush();
    } catch (\Doctrine\DBAL\Exception\DriverException $e) {
        return (new ReflectionClass($e))->getShortName();
    }
    return 'no error';
});
// the entity manager is closed after a failed flush
$em = new EntityManager($conn, $config);
$step('remove', function () use ($em) {
    $em->remove($em->getRepository(Product::class)->findOneBy(['name' => 'leek']));
    $em->flush();
    return $em->getConnection()->fetchFirstColumn('select name from products order by name');
});
$step('boolean column', function () use ($em) {
    $em->persist(new Flag(true));
    $em->persist(new Flag(false));
    $em->flush();
    $em->clear();
    // one line, which run.sh can leave out
    return json_encode(array_map(fn (Flag $f) => $f->enabled, $em->getRepository(Flag::class)->findBy([], ['id' => 'ASC'])));
});
$em = new EntityManager($conn, $config);
$step('validate schema', fn () => (new SchemaTool($em))->getUpdateSchemaSql($classes));
$step('drop schema', function () use ($em, $classes) {
    (new SchemaTool($em))->dropSchema($classes);
    return array_map('strtolower', $em->getConnection()->createSchemaManager()->listTableNames());
});
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), "\n";
