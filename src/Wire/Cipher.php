<?php

declare(strict_types=1);

namespace FirebirdPure\Wire;

/**
 * A stream cipher for one direction of the connection.
 *
 * @internal
 */
interface Cipher
{
    public function process(string $data): string;
}
