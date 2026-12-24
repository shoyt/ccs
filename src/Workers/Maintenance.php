<?php

declare(strict_types=1);

namespace CCS\Workers;

use CCS\Crypto\Envelope;
use CCS\Persistence\Database;

final class Maintenance
{
    public static function rewrap(Database $db, Envelope $crypto, string $kid): int
    {
        $sources = [
            'configuration_versions'=>["SELECT v.id,v.document,v.snapshot_kind||':'||a.app_id||':'||v.version AS context FROM configuration_versions v JOIN configurations a ON a.id=v.configuration_id",'v'],
            'operation_payloads'=>["SELECT p.id,p.document,'operation:'||a.app_id||':'||o.id AS context FROM operation_payloads p JOIN operations o ON o.id=p.operation_id JOIN configurations a ON a.id=o.configuration_id",'p'],
            'credential_results'=>["SELECT r.id,r.document,'credential:'||r.id AS context FROM credential_results r",'r'],
        ];
        $count = 0;
        foreach ($sources as $table => [$sql,$alias]) {
            $count += $db->atomic(static function () use ($db,$crypto,$kid,$table,$alias,$sql) {
                // Both ranges use the wrap-key index when all or most rows already have the active key.
                $key = "$alias.document->'wrap'->>'kid'";
                $rows = $db->query("$sql WHERE ($key < ? OR $key > ?) ORDER BY $alias.id LIMIT 50 FOR UPDATE OF $alias SKIP LOCKED", [$kid,$kid])->fetchAll();
                foreach ($rows as $row) {
                    if (!is_array($row) || !is_string($row['context'] ?? null) ||
                        (!is_int($row['id'] ?? null) && !is_string($row['id'] ?? null))) {
                        throw new \RuntimeException('Invalid encrypted record identity.');
                    }
                    $record = Envelope::fromJson($row['document'] ?? null);
                    $new = $crypto->rewrap($record, $row['context']);
                    $db->query("UPDATE $table SET document=? WHERE id=?", [json_encode($new, JSON_THROW_ON_ERROR),$row['id']]);
                }
                return count($rows);
            });
        }
        $db->query('UPDATE credential_results SET document=NULL WHERE expires_at<=now() AND document IS NOT NULL');
        $db->query('UPDATE registration_recovery SET commitment=NULL WHERE commitment IS NOT NULL AND expires_at<=now()');
        $db->query('DELETE FROM request_limits WHERE last_update<now()-interval \'1 day\'');
        return $count;
    }
}
