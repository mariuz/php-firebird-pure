<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * A row of a batch failed. It carries the codes and the message of that row's error.
 */
final class BatchException extends FirebirdException
{
    /** Number of the row that failed, from 0 */
    public readonly int $row;

    public function __construct(public readonly BatchResult $result)
    {
        $this->row = array_key_first($result->errors);
        $e = $result->errors[$this->row];
        parent::__construct(
            "Row {$this->row} of the batch failed" . ($e ? ': ' . $e->getMessage() : ''),
            $e->gdsCodes ?? [],
            $e->sqlCode ?? -999,
            $e->sqlState ?? 'HY000'
        );
    }
}
