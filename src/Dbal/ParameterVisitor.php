<?php

declare(strict_types=1);

namespace FirebirdPure\Dbal;

use Doctrine\DBAL\SQL\Parser\Visitor;

/** @internal rewrites named parameters as question marks, and remembers which name each one was */
final class ParameterVisitor implements Visitor
{
    /** @var list<string|null> the name of each question mark, null for a positional one */
    public array $names = [];
    /** @var list<string> */
    private array $parts = [];

    public function acceptPositionalParameter(string $sql): void
    {
        $this->names[] = null;
        $this->parts[] = '?';
    }

    public function acceptNamedParameter(string $sql): void
    {
        $this->names[] = substr($sql, 1);
        $this->parts[] = '?';
    }

    public function acceptOther(string $sql): void
    {
        $this->parts[] = $sql;
    }

    public function sql(): string
    {
        return implode('', $this->parts);
    }
}
