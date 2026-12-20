<?php

declare(strict_types=1);

namespace FirebirdPure\Wire;

/**
 * Client side of Firebird's SRP authentication (plugins Srp and Srp256).
 * The arithmetic follows Firebird's own variant of SRP-6a, as implemented by
 * the server and by nakagami/pyfirebirdsql (srp.py).
 *
 * @internal
 */
final class Srp
{
    private const N_HEX = 'E67D2E994B2F900C3F41F08F5BB2627ED0D49EE1FE767A52EFCD565CD6E768812C3E1E9CE8F0A8BEA6CB13CD29DDEBF7A96D4A93B55D488DF099A15C89DCB0640738EB2CBDD9A8F7BAB561AB1B0DC1C6CDABF303264A08D1BCA932D1F1EE428B619D970F342ABA9A65793B8B2F041AE5364350C16F735F56ECBCA87BD57B29E7';

    private $N;
    private $g;
    private $k;
    private $a;
    /** @var mixed client public key */
    private $A;

    public function __construct(?string $privateKey = null)
    {
        $this->N = BigInt::fromHex(self::N_HEX);
        $this->g = BigInt::fromBytes("\x02");
        // k = sha1(N and g, each as 128 bytes)
        $this->k = BigInt::fromBytes(sha1(BigInt::toBytes($this->N) . str_repeat("\0", 127) . "\x02", true));
        $this->a = BigInt::fromBytes($privateKey ?? random_bytes(16));
        $this->A = BigInt::powm($this->g, $this->a, $this->N);
    }

    private static function pad($n): string
    {
        return substr(BigInt::toBytes($n), -128);
    }

    /** The client public key as the server wants it in op_connect: lower-case hex. */
    public function publicKeyHex(): string
    {
        return bin2hex(BigInt::toBytes($this->A));
    }

    public function publicKeyBytes(): string
    {
        return BigInt::toBytes($this->A);
    }

    /**
     * @param string $serverData what the server sent: 2-byte length + salt, 2-byte length + public key in hex
     * @return array{0:string,1:string} [proof M (binary), session key K (binary)]
     */
    public function proof(string $user, string $password, string $serverData, string $hashAlgo): array
    {
        if (strlen($serverData) < 4) {
            throw new \RuntimeException('Malformed SRP data from the server');
        }
        $ln = unpack('v', $serverData)[1];
        $salt = substr($serverData, 2, $ln);
        $B = BigInt::fromHex(substr($serverData, 4 + $ln));

        $u = BigInt::fromBytes(sha1(self::pad($this->A) . self::pad($B), true));
        $x = BigInt::fromBytes(sha1($salt . sha1($user . ':' . $password, true), true));
        $gx = BigInt::powm($this->g, $x, $this->N);
        $kgx = BigInt::mulmod($this->k, $gx, $this->N);
        $diff = BigInt::submod($B, $kgx, $this->N);
        $ux = BigInt::mulmod($u, $x, $this->N);
        $aux = BigInt::addmod($this->a, $ux, $this->N);
        $secret = BigInt::powm($diff, $aux, $this->N);
        $K = sha1(BigInt::toBytes($secret), true);

        $n1 = BigInt::fromBytes(sha1(BigInt::toBytes($this->N), true));
        $n2 = BigInt::fromBytes(sha1(BigInt::toBytes($this->g), true));
        $n1 = BigInt::powm($n1, $n2, $this->N);
        $n2 = BigInt::fromBytes(sha1($user, true));
        $M = hash(
            $hashAlgo,
            BigInt::toBytes($n1) . BigInt::toBytes($n2) . $salt
            . BigInt::toBytes($this->A) . BigInt::toBytes($B) . $K,
            true
        );
        return [$M, $K];
    }
}
