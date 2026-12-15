<?php

declare(strict_types=1);

namespace CCS\Auth;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Persistence\Database;
use stdClass;

final class OwnerRecovery
{
    /** @return array{recoveryCodes:list<string>,errors:array{}} */
    public static function enroll(Database $db, Credentials $credentials, #[\SensitiveParameter] stdClass $body, ?string $correlation): array
    {
        if (!isset($body->ownerId)) {
            throw self::denied();
        }
        $actor = $credentials->authenticate($body);
        return $db->atomic(static function () use ($db,$actor,$correlation) {
            Credentials::lockAccess($db,$actor,true);
            $codes = [bin2hex(random_bytes(32)),bin2hex(random_bytes(32))];
            $db->query('UPDATE configurations SET recovery_codes=ARRAY[?::text,?::text] WHERE id=?', [
                hash('sha256',$codes[0]),hash('sha256',$codes[1]),$actor['configuration_id'],
            ]);
            self::audit($db,$actor['configuration_id'],$actor['subject'],'enrolled',$correlation);
            return ['recoveryCodes'=>$codes,'errors'=>[]];
        });
    }

    /** @return array{ownerCredential:string,replacementRecoveryCode:string,errors:array{}} */
    public static function redeem(Database $db, Credentials $credentials, #[\SensitiveParameter] stdClass $body, ?string $correlation): array
    {
        $app = Input::identifier($body->appId ?? null,'appId');
        $owner = Input::identifier($body->ownerId ?? null,'ownerId');
        $code = $body->recoveryCode ?? null;
        if (!is_string($code) || !preg_match('/^[0-9a-f]{64}$/D',$code)) {
            throw self::denied();
        }
        $digest = hash('sha256',$code);
        return $db->atomic(static function () use ($db,$credentials,$app,$owner,$digest,$correlation) {
            // The conditional update consumes the code and locks the same row as live access checks.
            $replacement = bin2hex(random_bytes(32));
            $row = $db->row("UPDATE configurations a SET recovery_codes=array_replace(recovery_codes,?::text,?::text)
                FROM owners o WHERE a.owner_id=o.id AND o.owner_id=? AND a.app_id=? AND a.state='active'
                AND ?=ANY(a.recovery_codes) RETURNING a.id,a.owner_id", [$digest,hash('sha256',$replacement),$owner,$app,$digest]);
            if (!is_int($row['id'] ?? null) || !is_int($row['owner_id'] ?? null)) {
                throw self::denied();
            }
            $db->query('UPDATE credentials SET revoked=true WHERE owner_id=? AND NOT revoked',[$row['owner_id']]);
            $fresh = $credentials->create('owner',$row['owner_id']);
            self::audit($db,$row['id'],$owner,'redeemed',$correlation);
            return $fresh + ['replacementRecoveryCode'=>$replacement,'errors'=>[]];
        });
    }

    private static function audit(Database $db,int $configuration,string $owner,string $outcome,?string $correlation): void
    {
        $db->query("INSERT INTO audit_events(configuration_id,actor_type,actor_id,action,outcome,correlation_id)
            VALUES (?,'owner',?,'ownerRecovery',?,?)",[$configuration,$owner,$outcome,$correlation ?? Input::uuid()]);
    }

    private static function denied(): Problem
    {
        return new Problem(401,'UNAUTHORIZED','Authentication required.');
    }
}
