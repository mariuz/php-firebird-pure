<?php

declare(strict_types=1);

namespace FirebirdPure\Dbal;

use Doctrine\DBAL\Driver\Statement as StatementInterface;
use Doctrine\DBAL\ParameterType;
use FirebirdPure\FirebirdException;
use FirebirdPure\Statement as LowStatement;

final class Statement implements StatementInterface
{
    /** @var array<int,mixed> values by position, counted from 0 */
    private array $values = [];
    /** @var list<string> names bound that the statement does not have */
    private array $unknown = [];

    /** @param list<string|null> $names the name of each question mark, null for a positional one */
    public function __construct(private readonly Connection $conn, private readonly LowStatement $st, private readonly array $names)
    {
    }

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $value = match (true) {
            $value === null || $type === ParameterType::NULL => null,
            \is_resource($value) => stream_get_contents($value),
            $type === ParameterType::BOOLEAN => (bool) $value,
            $type === ParameterType::INTEGER && \is_string($value) && preg_match('/^-?\d+$/', $value) === 1 && $value === (string) (int) $value => (int) $value,
            default => $value,
        };
        if (\is_int($param)) {
            $this->values[$param - 1] = $value;
            return;
        }
        $param = ltrim($param, ':');
        $found = false;
        foreach ($this->names as $i => $name) {
            if ($name === $param) {
                $this->values[$i] = $value;
                $found = true;
            }
        }
        if (!$found) {
            $this->unknown[] = $param;
        }
    }

    public function execute(): Result
    {
        $n = \count($this->st->params);
        $extra = array_filter(array_keys($this->values), static fn (int $i): bool => $i < 0 || $i >= $n);
        if ($extra || $this->unknown) {
            throw new Exception(sprintf('The statement has %d parameters; a value was bound to %s', $n,
                $this->unknown ? 'the unknown name ' . $this->unknown[0] : 'position ' . (min($extra) + 1)), '07001', -804);
        }
        $params = [];
        for ($i = 0; $i < $n; $i++) {
            $params[] = $this->values[$i] ?? null;
        }
        $tr = $this->conn->tr();
        $dml = \in_array($this->st->type, [LowStatement::TYPE_INSERT, LowStatement::TYPE_UPDATE, LowStatement::TYPE_DELETE, LowStatement::TYPE_EXEC_PROCEDURE], true);
        try {
            $this->st->execute($tr, $params, $dml);
            $count = $dml ? $this->st->affectedRows() : 0;
            $this->conn->afterExecute();
        } catch (FirebirdException $e) {
            throw Exception::from($e);
        }
        return new Result($this->st, $count);
    }
}
