<?php

declare(strict_types=1);

namespace FirebirdPure\Tests\Unit;

use FirebirdPure\Wire\Arc4;
use FirebirdPure\Wire\BigInt;
use FirebirdPure\Wire\ChaCha;
use PHPUnit\Framework\TestCase;

final class WireTest extends TestCase
{
    public function testArc4KnownAnswers(): void
    {
        self::assertSame('bbf316e8d940af0ad3', bin2hex((new Arc4('Key'))->process('Plaintext')));
        self::assertSame('1021bf0420', bin2hex((new Arc4('Wiki'))->process('pedia')));
        $c = new Arc4('Secret');
        self::assertSame('45a01f645fc35b383552544b9bf5', bin2hex($c->process('Attack ') . $c->process('at dawn')));
    }

    /** RFC 8439, section 2.4.2 */
    public function testChaCha20KnownAnswer(): void
    {
        if (!\in_array('chacha20', openssl_get_cipher_methods(), true)) {
            self::markTestSkipped('This OpenSSL has no chacha20');
        }
        $key = hex2bin('000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f');
        $nonce = hex2bin('000000000000004a00000000');
        $plain = "Ladies and Gentlemen of the class of '99: If I could offer you only one tip for the future, sunscreen would be it.";
        $expected = '6e2e359a2568f98041ba0728dd0d6981e97e7aec1d4360c20a27afccfd9fae0bf91b65c5524733ab8f593dabcd62b357'
            . '1639d624e65152ab8f530c359f0861d807ca0dbf500d6a6156a38e088a22b65e52bc514d16ccf806818ce91ab7793736'
            . '5af90bbf74a35be6b40b8eedf2785e42874d';
        // 16-byte form: the nonce and a big-endian start counter of 1
        self::assertSame($expected, bin2hex((new ChaCha($key, $nonce . "\0\0\0\1"))->process($plain)));
    }

    /** The cipher is restarted for every piece of data; the stream must not depend on how it is cut. */
    public function testChaChaIsTheSameInPieces(): void
    {
        if (!\in_array('chacha20', openssl_get_cipher_methods(), true)) {
            self::markTestSkipped('This OpenSSL has no chacha20');
        }
        $key = hash('sha256', 'k', true);
        $data = random_bytes(1000);
        foreach ([str_repeat("\1", 8), str_repeat("\2", 12), str_repeat("\3", 12) . "\0\0\0\7"] as $nonce) {
            $whole = (new ChaCha($key, $nonce))->process($data);
            $c = new ChaCha($key, $nonce);
            $pieces = '';
            foreach ([1, 63, 1, 64, 65, 200, 3, 603] as $n) {
                $pieces .= $c->process(substr($data, \strlen($pieces), $n));
            }
            self::assertSame(bin2hex($whole), bin2hex($pieces), 'nonce of ' . \strlen($nonce) . ' bytes');
            self::assertSame(bin2hex($data), bin2hex((new ChaCha($key, $nonce))->process($whole)));
        }
    }

    public function testBigIntArithmetic(): void
    {
        $n = BigInt::fromHex('ffffffffffffffffffffffffffffff61');
        $r = BigInt::powm(BigInt::fromHex('02'), BigInt::fromHex('0100'), $n);
        // 2^256 mod (2^128 - 159) = 159^2
        self::assertSame(dechex(159 * 159), ltrim(bin2hex(BigInt::toBytes($r)), '0'));
        self::assertSame('01', bin2hex(BigInt::toBytes(BigInt::mulmod(BigInt::fromHex('03'), BigInt::fromHex('05'), BigInt::fromHex('07')))));
        self::assertSame('06', bin2hex(BigInt::toBytes(BigInt::submod(BigInt::fromHex('03'), BigInt::fromHex('04'), BigInt::fromHex('07')))));
        self::assertSame("\x01\x00", BigInt::toBytes(BigInt::fromBytes("\x00\x01\x00")));
    }
}
