<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * An error reported by the Firebird server, or a connection failure.
 */
class FirebirdException extends \RuntimeException
{
    /** @var int[] the GDS (ISC) error codes of the status vector, first one first */
    public array $gdsCodes;
    /** SQLCODE; -999 when the server sent none */
    public int $sqlCode;
    /** Five-character SQLSTATE; 'HY000' when the server sent none */
    public string $sqlState;

    /** @param int[] $gdsCodes */
    public function __construct(string $message, array $gdsCodes = [], int $sqlCode = -999, string $sqlState = 'HY000')
    {
        parent::__construct($message, $gdsCodes[0] ?? 0);
        $this->gdsCodes = $gdsCodes;
        $this->sqlCode = $sqlCode;
        $this->sqlState = $sqlState;
    }

    public function gdsCode(): int
    {
        return $this->gdsCodes[0] ?? 0;
    }
}
