<?php

declare(strict_types=1);

namespace FirebirdPure\Dbal;

use Doctrine\DBAL\Driver\AbstractException;
use FirebirdPure\FirebirdException;

/** A server error, as DBAL's drivers report it: the SQLCODE as the code, with the ISC status codes kept. */
final class Exception extends AbstractException
{
    /** @var list<int> the ISC status codes, the most general first */
    public array $gdsCodes = [];

    public static function from(FirebirdException $e): self
    {
        $x = new self($e->getMessage(), $e->sqlState, $e->sqlCode, $e);
        $x->gdsCodes = array_values($e->gdsCodes);
        return $x;
    }
}
