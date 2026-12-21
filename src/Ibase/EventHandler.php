<?php

declare(strict_types=1);

namespace FirebirdPure\Ibase;

use FirebirdPure\Events;

/** What ibase_set_event_handler() returns. */
final class EventHandler
{
    /** @var callable(string, Link): mixed */
    public $callback;

    public function __construct(public Link $link, public Events $events, callable $callback)
    {
        $this->callback = $callback;
    }
}
