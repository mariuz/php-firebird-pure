<?php

declare(strict_types=1);

namespace FirebirdPure;

/**
 * What Batch::execute() did. Rows are numbered from 0 in the order they were added.
 */
final class BatchResult
{
    /** A row in $counts that failed */
    public const FAILED = -1;

    /**
     * @internal
     * @param int                                 $rows   rows the server looked at, the failed ones included
     * @param list<int>                           $counts records changed by each row, FAILED for a row that failed;
     *                                                    empty when the option "recordCounts" is off
     * @param array<int,FirebirdException|null>   $errors the error of each row that failed, by row number; null when it
     *                                                    is beyond the number of errors kept in detail (64 unless the
     *                                                    option "detailedErrors" says otherwise)
     */
    public function __construct(
        public readonly int $rows,
        public readonly array $counts,
        public readonly array $errors
    ) {
    }

    /** Number of records changed by all rows together; 0 when the option "recordCounts" is off. */
    public function affectedRows(): int
    {
        $n = 0;
        foreach ($this->counts as $c) {
            if ($c > 0) {
                $n += $c;
            }
        }
        return $n;
    }
}
