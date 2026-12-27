<?php

declare(strict_types=1);

namespace FirebirdPure\Dbal;

use Doctrine\DBAL\Driver\Result as ResultInterface;
use FirebirdPure\FirebirdException;
use FirebirdPure\Statement as LowStatement;

final class Result implements ResultInterface
{
    /** @var list<string>|null */
    private ?array $columnNames = null;

    public function __construct(private readonly LowStatement $st, private readonly int $rowCount)
    {
    }

    public function fetchNumeric(): array|false
    {
        if (!$this->st->columns) {
            return false;
        }
        try {
            return $this->st->fetch() ?? false;
        } catch (FirebirdException $e) {
            throw Exception::from($e);
        }
    }

    public function fetchAssociative(): array|false
    {
        $row = $this->fetchNumeric();
        return $row === false ? false : array_combine($this->names(), $row);
    }

    public function fetchOne(): mixed
    {
        $row = $this->fetchNumeric();
        return $row === false ? false : $row[0];
    }

    public function fetchAllNumeric(): array
    {
        $rows = [];
        while (($row = $this->fetchNumeric()) !== false) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function fetchAllAssociative(): array
    {
        $rows = [];
        while (($row = $this->fetchAssociative()) !== false) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function fetchFirstColumn(): array
    {
        $rows = [];
        while (($row = $this->fetchNumeric()) !== false) {
            $rows[] = $row[0];
        }
        return $rows;
    }

    public function rowCount(): int|string
    {
        return $this->rowCount;
    }

    public function columnCount(): int
    {
        return \count($this->st->columns);
    }

    public function getColumnName(int $index): string
    {
        $names = $this->names();
        if (!isset($names[$index])) {
            throw \Doctrine\DBAL\Exception\InvalidColumnIndex::new($index);
        }
        return $names[$index];
    }

    public function free(): void
    {
        try {
            $this->st->closeCursor();
        } catch (FirebirdException) {
        }
    }

    /** @return list<string> */
    private function names(): array
    {
        return $this->columnNames ??= array_map(static fn ($c): string => $c->alias !== '' ? $c->alias : $c->name, $this->st->columns);
    }
}
