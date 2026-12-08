<?php

declare(strict_types=1);

namespace CCS\Crypto;

use CCS\Persistence\Database;
use CCS\Runtime;
use RuntimeException;

final class WrapBudget
{
    public const LIMIT = 1048576;
    private function db(): Database
    {
        // A dedicated autocommit connection cannot inherit a caller transaction or a fork's socket.
        $db = Runtime::db();
        $db->query("SET synchronous_commit TO on");
        return $db;
    }

    public function enroll(string $fingerprint, int $limit = self::LIMIT): void
    {
        $this->db()->query('INSERT INTO wrap_usage (id,ceiling) VALUES (?,?)',[$fingerprint,$limit]);
    }

    public function nearLimit(string $fingerprint, ?Database $reader = null): bool
    {
        // Rotation must observe committed usage, even if a caller supplies a transaction snapshot.
        if ($reader === null || $reader->pdo->inTransaction()) {
            $reader = Runtime::db();
        }
        $row = $reader->row('SELECT retired OR spent >= ceiling-(ceiling/10) AS rotate FROM wrap_usage WHERE id=?',[$fingerprint]);
        if ($row === null) {
            throw new RuntimeException('Wrapping-key usage record missing.');
        }
        return $row['rotate'] === true;
    }

    public function reserve(string $fingerprint): void
    {
        if (($this->db()->row('SELECT ccs.reserve_wrap(?) AS charged',[$fingerprint])['charged'] ?? null) !== true) {
            throw new RuntimeException('Wrapping key exhausted or retired.');
        }
    }

    public function retire(string $fingerprint): void
    {
        $this->db()->query('SELECT ccs.retire_wrap(?)',[$fingerprint]);
    }
}
