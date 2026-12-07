<?php

declare(strict_types=1);

namespace CCS\Persistence;

use PDO;
use Throwable;

final class Database
{
    public function __construct(public readonly PDO $pdo)
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec("SET search_path TO ccs, pg_catalog");
        $pdo->exec("SET TIME ZONE 'UTC'");
    }

    /** @param array<array-key,mixed> $args
     * @return array<array-key,mixed>|null
     */
    public function row(string $sql, array $args = []): ?array
    {
        $row = $this->query($sql, $args)->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function executeSqlFile(string $path): void
    {
        $sql = file_get_contents($path);
        if ($sql === false || trim($sql) === '') {
            throw new \RuntimeException('Required SQL script is empty or unavailable.');
        }
        $this->pdo->exec($sql);
    }

    /** @param array<array-key,mixed> $args */
    public function query(string $sql, array $args = []): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    /** @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomic(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $failure) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $failure;
        }
    }
}
