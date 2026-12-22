<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Unit;

use FirebirdPure\Connection;
use PHPUnit\Framework\TestCase;

final class CharsetTest extends TestCase
{
    /** @return list<array{string|int, string, int}> */
    public static function samples(): array
    {
        return [
            ['UTF8', "\u{e9}\u{2603}\u{1F600}a", 4],
            ['UNICODE_FSS', "\u{e9}\u{2603}", 2],
            ['SJIS_0208', "\x93\xfa\x96\x7b\xb1a", 4],          // 2 kanji, a half-width katakana, a
            ['CP943C', "\x87\x40\x5c\x81\x5c", 3],              // a second byte may be a backslash
            ['EUCJ_0208', "\xc6\xfc\x8e\xb1\x8f\xb0\xa1a", 4],  // kanji, half-width katakana, JIS X 0212, a
            ['KSC_5601', "\xc7\xd1\xb1\xb9 ", 3],
            ['BIG_5', "\xa4\xa4\xa4\x5c", 2],
            ['GB_2312', "\xd6\xd0\xce\xc4", 2],
            ['GBK', "\x81\x40a", 2],
            ['GB18030', "\xd6\xd0\x94\x39\xfc\x36a", 3],       // 2 bytes, 4 bytes, 1 byte
            ['WIN1252', "caf\xe9", 4],
            [5, "\x93\xfa\x96\x7b", 2],                          // by id
            [4 | (1 << 8), "\u{e9}", 1],                         // by sub type, with a collation
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('samples')]
    public function testCharCount(string|int $charset, string $text, int $chars): void
    {
        self::assertSame($chars, Connection::charCount($text, $charset));
    }
}
