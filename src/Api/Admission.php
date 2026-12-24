<?php

declare(strict_types=1);

namespace CCS\Api;

use CCS\Persistence\Database;

final class Admission
{
    public static function check(Database $db, string $address, string $path): void
    {
        $class = match ($path) {
            '/api/v1/put', '/api/v1/client-overlay' => 'write',
            '/api/v1/auth/token', '/api/v1/auth/recovery/enroll', '/api/v1/auth/recovery/redeem' => 'auth',
            default => preg_match('!^/api/v1/operations/[^/]+/(?:lookup|retry|recovery/(?:status|replace))$!D', $path) ? 'auth' : 'read',
        };
        $limit = (int) (getenv('CCS_RATE_' . strtoupper($class)) ?: match ($class) {
            'write'=>600, 'auth'=>120, default=>12000
        });
        $id = hash('sha256', $class . "\0" . $address);
        $bucket = intdiv(time(), 60);
        $row = $db->row('INSERT INTO request_limits(id,bucket,hits) VALUES (?,?,1)
            ON CONFLICT (id) DO UPDATE SET bucket=excluded.bucket,
                hits=CASE WHEN request_limits.bucket=excluded.bucket THEN request_limits.hits+1 ELSE 1 END
            WHERE request_limits.bucket<>excluded.bucket OR request_limits.hits<? RETURNING hits', [$id,$bucket,$limit]);
        if (!$row) {
            throw new Problem(429, 'RATE_LIMITED', 'Request limit reached.');
        }
    }
}
