<?php

declare(strict_types=1);

namespace FirebirdPure\Ibase;

use FirebirdPure\Statement;

/** What ibase_prepare() returns. */
final class Query
{
    public function __construct(public ?Statement $st, public Trans $trans)
    {
    }
}
