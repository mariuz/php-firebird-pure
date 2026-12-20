<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * The exception FirebirdPure\PDO throws. As with PDO, getCode() is the SQLSTATE string and
 * $errorInfo is [SQLSTATE, SQLCODE, message].
 */
class PDOException extends \PDOException
{
    /** @var int[] the Firebird (GDS) error codes behind the SQLSTATE, when the server reported them */
    public array $gdsCodes = [];

    public function __construct(string $message, string $sqlState = 'HY000', ?int $nativeCode = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->code = $sqlState;
        $this->errorInfo = [$sqlState, $nativeCode, $message];
    }

    /** An exception of PDO itself, not of the database: code 0 and no errorInfo, as PDO throws them. */
    public static function plain(string $message): self
    {
        $ex = new self($message);
        $ex->code = 0;
        $ex->errorInfo = null;
        return $ex;
    }

    public static function fromFirebird(FirebirdException $e): self
    {
        // pdo_firebird joins the lines of the server's message with spaces
        $text = str_replace("\n", ' ', $e->getMessage());
        $ex = new self("SQLSTATE[{$e->sqlState}] [{$e->sqlCode}] $text", $e->sqlState, $e->sqlCode, $e);
        $ex->errorInfo = [$e->sqlState, $e->sqlCode, $text];
        $ex->gdsCodes = $e->gdsCodes;
        return $ex;
    }
}
