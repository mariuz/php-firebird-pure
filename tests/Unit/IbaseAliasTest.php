<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Every fbird_* function must be the same as its ibase_* function. */
final class IbaseAliasTest extends TestCase
{
    public function testAliasesAreTheSame(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Ibase/functions.php');
        preg_match_all('/^function (ibase|fbird)_(\w+)(\(.*?^\})/ms', $source, $m, PREG_SET_ORDER);
        $code = ['ibase' => [], 'fbird' => []];
        foreach ($m as [, $prefix, $name, $rest]) {
            $code[$prefix][$name] = $rest;
        }
        self::assertGreaterThan(40, \count($code['ibase']));
        self::assertSame($code['ibase'], $code['fbird']);
    }
}
