<?php

declare(strict_types=1);

namespace CCS\Notifications;

use CCS\Api\Problem;
use CCS\Auth\Credentials;
use CCS\Persistence\Database;
use stdClass;

/** @phpstan-import-type Actor from Credentials */
final class CallbackKeys
{
    public static function generation(Database $db, int $app, ?int $client, string $uri): int
    {
        $db->query('INSERT INTO callback_keys(configuration_id,client_id,callback_uri) VALUES (?,?,?) ON CONFLICT DO NOTHING', [$app,$client,$uri]);
        $generation = $db->row('SELECT generation FROM callback_keys WHERE configuration_id=? AND client_id IS NOT DISTINCT FROM ?::bigint AND callback_uri=?', [$app,$client,$uri])['generation'] ?? null;
        if (!is_int($generation)) {throw new \RuntimeException('Callback key generation unavailable.');}
        return $generation;
    }

    /** @param Actor $actor
     * @return array{keyId:string,signingKey:string,errors:array{}}
     */
    public static function retrieve(Database $db, string $root, array $actor, stdClass $body): array
    {
        if (($body->appId ?? null) !== $actor['app_id'] || !is_string($body->callbackUri ?? null) || !is_bool($body->rotate ?? false)) {
            throw new Problem(400, 'INVALID_CALLBACK_KEY_REQUEST', 'Invalid recipient or rotation request.');
        }
        Destination::resolve($body->callbackUri);
        return $db->atomic(static function () use ($db,$root,$actor,$body) {
            Credentials::lockAccess($db,$actor);
            $client = $actor['client_pk'];
            if (property_exists($body, 'clientId') || $actor['type'] === 'client') {
                $external = $body->clientId ?? $actor['subject'];
                if (!is_string($external) || ($actor['type'] === 'client' && $external !== $actor['subject'])) {
                    throw new Problem(403, 'FORBIDDEN', 'Recipient is unavailable.');
                }
                $row = $db->row('SELECT id FROM clients WHERE configuration_id=? AND client_id=? AND NOT revoked AND callback_uri=?', [$actor['configuration_id'],$external,$body->callbackUri]);
                if (!is_int($row['id'] ?? null)) {
                    throw new Problem(404, 'NOT_FOUND', 'Recipient is unavailable.');
                }
                $client = $row['id'];
            }
            self::generation($db, $actor['configuration_id'], $client, $body->callbackUri);
            $row = $db->row('UPDATE callback_keys SET generation=generation+?::int,retrieved_at=now()
                WHERE configuration_id=? AND client_id IS NOT DISTINCT FROM ?::bigint AND callback_uri=?
                AND (retrieved_at IS NULL OR ?::boolean) RETURNING generation', [
                ($body->rotate ?? false) ? 1 : 0,$actor['configuration_id'],$client,$body->callbackUri,($body->rotate ?? false) ? 'true':'false',
            ]);
            if (!$row) {
                throw new Problem(409, 'KEY_ALREADY_RETRIEVED', 'Rotate to obtain a new callback signing key.');
            }
            if (!is_int($row['generation'])) {throw new \RuntimeException('Invalid callback key generation.');}
            $key = Delivery::signingKey($root, $actor['app_id'], $client, $body->callbackUri, $row['generation']);
            return ['keyId'=>'v'.$row['generation'],'signingKey'=>base64_encode($key),'errors'=>[]];
        });
    }
}
