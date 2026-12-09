<?php
declare(strict_types=1);

// The separate observer uses the normal PostgreSQL driver throughout. Only the fetched result
// in the caller under test is changed, simulating a driver or query projection mismatch.
final class FixtureStatement extends PDOStatement
{
    protected function __construct(private readonly stdClass $fault) {}

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $orientation = PDO::FETCH_ORI_NEXT, int $offset = 0): mixed
    {
        return $this->project(parent::fetch($mode,$orientation,$offset));
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode,...$args);
        if ($rows) {$rows[0] = $this->project($rows[0]);}
        return $rows;
    }

    public function getIterator(): Iterator
    {
        foreach (parent::getIterator() as $key=>$row) {
            yield $key=>$this->project($row);
        }
    }

    private function project(mixed $row): mixed
    {
        if (is_array($row) && isset($this->fault->prefix) && str_starts_with($this->queryString,$this->fault->prefix)) {
            $field = $this->fault->field;
            if ($this->fault->value === MissingColumn::Row) {
                unset($this->fault->prefix);
                return null;
            }
            if (!array_key_exists($field,$row)) {throw new LogicException("Fixture column $field unavailable.");}
            // libpq settings can turn numeric fields into strings. Other projection changes
            // can return an integer in a field that previously contained text.
            if ($this->fault->value === MissingColumn::Field) {
                unset($row[$field]);
            } else {
                $row[$field] = $this->fault->value;
            }
            unset($this->fault->prefix);
        }
        return $row;
    }
}

enum MissingColumn {case Field; case Row;}
