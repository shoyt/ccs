<?php

declare(strict_types=1);

namespace CCS\Auth;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Persistence\Database;
use stdClass;

final class RegistrationRecovery
{
    /** @return array<string,mixed> */
    public static function handle(Database $db, Credentials $credentials, string $operation, bool $replace,
        #[\SensitiveParameter] stdClass $body, ?string $correlation): array
    {
        $fields = ['appId','ownerId','recoveryProof'];
        if ($replace) {
            array_push($fields, 'requestId', 'expectedGeneration');
        }
        if (array_diff(array_keys((array)$body), $fields)) {
            throw new Problem(400, 'INVALID_OPERATION', 'Unexpected recovery field.');
        }
        $app = Input::identifier($body->appId ?? null, 'appId');
        $owner = Input::identifier($body->ownerId ?? null, 'ownerId');
        $proof = $body->recoveryProof ?? null;
        if (!is_string($proof) || !preg_match('/^[0-9a-f]{64}$/D', $proof)) {
            throw self::denied();
        }
        $bytes = hex2bin($proof);
        if ($bytes === false) {throw self::denied();}
        $digest = hash('sha256',$bytes);
        $request = $replace ? Input::identifier($body->requestId ?? null, 'requestId') : null;
        $expected = $body->expectedGeneration ?? null;
        if ($replace && (!is_int($expected) || $expected < 0)) {
            throw new Problem(400, 'INVALID_OPERATION', 'Supply a nonnegative expectedGeneration.');
        }
        $binding = $db->row('SELECT a.id,a.owner_id,r.commitment,r.generation FROM registration_recovery r
            JOIN operations o ON o.id=r.id JOIN configurations a ON a.id=o.configuration_id JOIN owners p ON p.id=a.owner_id
            WHERE r.id=? AND a.app_id=? AND p.owner_id=? AND r.expires_at>clock_timestamp()', [$operation,$app,$owner]);
        if (!is_int($binding['owner_id'] ?? null) || !is_int($binding['id'] ?? null) || !is_int($binding['generation'] ?? null) ||
            !is_string($binding['commitment'] ?? null) || !hash_equals($digest,$binding['commitment'])) {
            throw self::denied();
        }
        if (!$replace) {
            return ['generation'=>$binding['generation'],'errors'=>[]];
        }
        return $db->atomic(static function () use ($db,$credentials,$binding,$operation,$digest,$request,$expected,$correlation) {
            $db->query('SELECT id FROM configurations WHERE id=? FOR UPDATE', [$binding['id']]);
            $state = $db->row('SELECT commitment,generation FROM registration_recovery
                WHERE id=? AND expires_at>clock_timestamp() FOR UPDATE', [$operation]);
            if (!is_int($state['generation'] ?? null) || !is_string($state['commitment'] ?? null) || !hash_equals($digest,$state['commitment'])) {
                throw self::denied();
            }
            $receipt = $db->row('SELECT generation FROM recovery_receipts WHERE operation_id=? AND request_id=?', [$operation,$request]);
            if (is_int($receipt['generation'] ?? null) && $receipt['generation'] - 1 === $expected) {
                return ['generation'=>$receipt['generation'],'errors'=>[]];
            }
            if ($receipt || $state['generation'] !== $expected) {
                throw new Problem(409, 'RECOVERY_CONFLICT', 'Recovery generation or request identity conflicts.');
            }
            $generation = $expected + 1;
            $db->query('UPDATE credentials SET revoked=true WHERE owner_id=? AND NOT revoked', [$binding['owner_id']]);
            $fresh = $credentials->create('owner',$binding['owner_id']);
            $db->query('UPDATE registration_recovery SET generation=? WHERE id=?', [$generation,$operation]);
            $db->query('INSERT INTO recovery_receipts(operation_id,request_id,generation) VALUES (?,?,?)', [$operation,$request,$generation]);
            $db->query("INSERT INTO audit_events(configuration_id,operation_id,action,outcome,actor_type,actor_id,correlation_id)
                VALUES (?,?,'registrationRecovery','replaced','system',?,?)", [$binding['id'],$operation,$request,$correlation ?? Input::uuid()]);
            return $fresh + ['generation'=>$generation,'errors'=>[]];
        });
    }

    private static function denied(): Problem
    {
        return new Problem(401, 'UNAUTHORIZED', 'Authentication required.');
    }
}
