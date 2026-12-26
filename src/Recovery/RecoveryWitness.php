<?php

declare(strict_types=1);

namespace CCS\Recovery;

use CCS\Persistence\Database;
use RuntimeException;

/** Compare authoritative business state before rekeying, invalidating proofs or replaying work. */
final class RecoveryWitness
{
    private const TABLES = ['owners','configurations','configuration_versions','clients','credentials','operations',
        'operation_payloads','outbox_events','credential_results','notification_deliveries','audit_events',
        'callback_keys','registration_recovery','recovery_receipts','dead_letters'];

    /** @return array<string,array{rows:int,sha256:string}> */
    public static function capture(Database $db): array
    {
        return $db->atomic(static function () use ($db) {
            $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $tables = [];
            foreach (self::TABLES as $table) {
                // The server cursor bounds client memory as version and audit history grow.
                $db->query("DECLARE witness_rows NO SCROLL CURSOR FOR
                    SELECT encode(sha256(convert_to(to_jsonb(t)::text,'UTF8')),'hex') AS digest
                    FROM ccs.$table t ORDER BY id");
                $rows = 0;
                $hash = hash_init('sha256');
                do {
                    $page = $db->query('FETCH FORWARD 512 FROM witness_rows')->fetchAll();
                    foreach ($page as $row) {
                        if (!is_array($row) || !is_string($row['digest'] ?? null)) {throw new RuntimeException('Missing recovery row digest.');}
                        hash_update($hash,$row['digest']);
                    }
                    $rows += count($page);
                } while (count($page) === 512);
                $db->query('CLOSE witness_rows');
                $tables[$table] = ['rows'=>$rows,'sha256'=>hash_final($hash)];
            }
            return $tables;
        });
    }

    /** @return array<string,array{rows:int,sha256:string}> Target-side measurements, after comparison. */
    public static function verify(Database $db, string $path): array
    {
        $bytes = is_file($path) ? file_get_contents($path,length:16385) : false;
        if (!is_string($bytes) || strlen($bytes) > 16384) {throw new RuntimeException('Missing independent recovery witness.');}
        $expected = json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
        $observed = self::capture($db);
        foreach ($observed as $table=>$proof) {
            $entry = is_array($expected) ? ($expected[$table] ?? null) : null;
            if (!is_array($entry) || ($entry['rows'] ?? null) !== $proof['rows'] ||
                ($entry['sha256'] ?? null) !== $proof['sha256']) {
                throw new RecoveryStateMismatch("Recovery state differs in $table. Keep the target fenced.");
            }
        }
        return $observed;
    }
}
