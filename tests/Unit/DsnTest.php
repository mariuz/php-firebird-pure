<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Unit;

use FirebirdPure\BlobId;
use FirebirdPure\Dsn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DsnTest extends TestCase
{
    public static function databases(): array
    {
        return [
            ['srv:/data/x.fdb', 'srv', 3050, '/data/x.fdb'],
            ['srv/3051:/data/x.fdb', 'srv', 3051, '/data/x.fdb'],
            ['srv:alias', 'srv', 3050, 'alias'],
            ['srv:C:\\data\\x.fdb', 'srv', 3050, 'C:\\data\\x.fdb'],
            ['inet://srv:3052/data/x.fdb', 'srv', 3052, 'data/x.fdb'],
            ['inet://srv//data/x.fdb', 'srv', 3050, '/data/x.fdb'],
            ['/data/x.fdb', 'localhost', 3050, '/data/x.fdb'],
            ['C:\\data\\x.fdb', 'localhost', 3050, 'C:\\data\\x.fdb'],
            ['C:/data/x.fdb', 'localhost', 3050, 'C:/data/x.fdb'],
            ['alias', 'localhost', 3050, 'alias'],
            ['[::1]/3051:/data/x.fdb', '::1', 3051, '/data/x.fdb'],
            ['[::1]:/data/x.fdb', '::1', 3050, '/data/x.fdb'],
            ['[fd00::5]:C:\\data\\x.fdb', 'fd00::5', 3050, 'C:\\data\\x.fdb'],
            ['inet6://[::1]:3052/data/x.fdb', '::1', 3052, 'data/x.fdb'],
            ['inet://[fd00::5]//data/x.fdb', 'fd00::5', 3050, '/data/x.fdb'],
        ];
    }

    #[DataProvider('databases')]
    public function testParseDatabase(string $name, string $host, int $port, string $database): void
    {
        self::assertSame(['host' => $host, 'port' => $port, 'database' => $database], Dsn::parseDatabase($name));
    }

    public function testParsePdo(): void
    {
        self::assertSame(
            ['dbname' => 'srv/3051:/data/x.fdb', 'charset' => 'UTF8', 'role' => 'R'],
            Dsn::parsePdo('firebird:dbname=srv/3051:/data/x.fdb;charset=UTF8; Role = R ;')
        );
        $this->expectException(\InvalidArgumentException::class);
        Dsn::parsePdo('mysql:dbname=x');
    }

    public function testRewriteNamed(): void
    {
        [$sql, $names] = Dsn::rewriteNamed("select ':no', \"a:b\" from t where a = :a and b = :b_2 and c = :a -- :c\n /* :d */");
        self::assertSame("select ':no', \"a:b\" from t where a = ? and b = ? and c = ? -- :c\n /* :d */", $sql);
        self::assertSame(['a' => [0, 2], 'b_2' => [1]], $names);

        [$sql, $names] = Dsn::rewriteNamed('select 1 from t where a = ?');
        self::assertSame('select 1 from t where a = ?', $sql);
        self::assertSame([], $names);

        [$sql, $names] = Dsn::rewriteNamed('execute block (x integer = :x) as declare y integer; begin y = :x; end');
        self::assertSame('execute block (x integer = ?) as declare y integer; begin y = :x; end', $sql);
        self::assertSame(['x' => [0]], $names);
    }

    public function testBlobIdText(): void
    {
        $id = new BlobId("\x00\x00\x00\x80\x00\x00\x00\x05");
        // php-firebird prints the id as an x86 client holds it: low half first
        self::assertSame('0x0000000500000080', (string) $id);
        self::assertSame($id->id, BlobId::fromString('0x0000000500000080')->id);
        $this->expectException(\InvalidArgumentException::class);
        BlobId::fromString('not an id');
    }
}
