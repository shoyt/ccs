<?php

declare(strict_types=1);

namespace CCS\Notifications;

use CCS\Api\Problem;
use CCS\Persistence\Database;
use CCS\Runtime;
use SensitiveParameter;

final class Delivery
{
    public static function signingKey(#[SensitiveParameter] string $root, string $appId, ?int $client, string $uri, int $generation = 1): string
    {
        return hash_hkdf('sha256', $root, 32, json_encode(['callback-v1',$appId,$client,$uri,$generation], JSON_THROW_ON_ERROR));
    }

    public static function signature(#[SensitiveParameter] string $key, int $time, string $id, string $body): string
    {
        return hash_hmac('sha256', "$time\n$id\n$body", $key);
    }

    public static function once(Database $db, #[SensitiveParameter] ?string $root = null): bool
    {
        if ($db->pdo->inTransaction()) {
            throw new \LogicException('Delivery requires an independent database transaction.');
        }
        $window = (int) (getenv('CCS_CALLBACK_WINDOW') ?: 86400);
        // The update commits before DNS or HTTPS. next_attempt_at also marks when a claim can be reclaimed.
        $row = $db->row("WITH due AS (
            SELECT d.id,a.app_id,d.created_at+?::int*interval '1 second'<=clock_timestamp() AS expired
            FROM notification_deliveries d LEFT JOIN operations o ON o.id=d.operation_id
            LEFT JOIN audit_events e ON e.id=d.recovery_audit_id JOIN configurations a ON a.id=coalesce(o.configuration_id,e.configuration_id)
            WHERE d.status='pending' AND d.next_attempt_at<=clock_timestamp()
            ORDER BY d.next_attempt_at,d.id LIMIT 1 FOR UPDATE OF d SKIP LOCKED
        ) UPDATE notification_deliveries d SET
            claim_token=CASE WHEN NOT due.expired THEN gen_random_uuid() END,
            status=CASE WHEN due.expired THEN 'undelivered' ELSE 'pending' END,
            terminal_at=CASE WHEN due.expired THEN clock_timestamp() END,
            next_attempt_at=CASE WHEN due.expired THEN d.next_attempt_at ELSE clock_timestamp()+interval '30 seconds' END
            FROM due WHERE d.id=due.id RETURNING d.*,due.app_id",[$window]);
        if (!$row || $row['status'] === 'undelivered') {
            return $row !== null;
        }
        if (!is_string($row['id']) || !is_string($row['app_id']) || !is_string($row['event']) ||
            !is_string($row['callback_uri']) || !is_int($row['key_generation']) || !is_int($row['attempts']) || $row['attempts'] < 0 ||
            ($row['client_id'] !== null && !is_int($row['client_id']))) {
            throw new \RuntimeException('Invalid claimed delivery record.');
        }
        // Load the current key only for a claimed delivery. The lease is rechecked before sending.
        $code = 0;
        try {
            if ($row['recovery_audit_id'] !== null) {
                $file = getenv('CCS_RECOVERY_NOTIFICATION_KEY_FILE');
                $encoded = $file && is_readable($file) ? file_get_contents($file) : false;
                $key = is_string($encoded) ? base64_decode(trim($encoded),true) : false;
                if ($row['callback_uri'] !== getenv('CCS_RECOVERY_NOTIFICATION_URI') || !is_string($key) || strlen($key) !== 32) {
                    throw new Problem(503,'RECOVERY_RECEIVER_UNAVAILABLE','Recovery receiver unavailable.');
                }
                $keyId = 'recovery-v1';
            } else {
                $root ??= Runtime::keys()->load(budgetReader: $db)[2];
                $key = self::signingKey($root, $row['app_id'], $row['client_id'], $row['callback_uri'], $row['key_generation']);
                $keyId = 'v'.$row['key_generation'];
            }
            [$host,$port,$ip] = Destination::resolve($row['callback_uri']);
            // DNS may have outlasted the lease or delivery window.
            if (!$db->row("SELECT id FROM notification_deliveries WHERE id=? AND claim_token=?
                AND next_attempt_at>clock_timestamp() AND created_at+?::int*interval '1 second'>clock_timestamp()",
                [$row['id'],$row['claim_token'],$window])) {
                return true;
            }
            $time = time();
            $signature = self::signature($key, $time, $row['id'], $row['event']);
            $curl = curl_init($row['callback_uri']);
            $address = str_contains($ip, ':') ? "[$ip]" : $ip;
            $configured = curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROXY=>'', CURLOPT_RESOLVE=>["$host:$port:$address"],
                CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$row['event'],
                CURLOPT_CONNECTTIMEOUT_MS=>1500, CURLOPT_TIMEOUT_MS=>3500,
                CURLOPT_WRITEFUNCTION=>static fn ($handle,string $chunk): int => strlen($chunk),
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-CCS-Key-Id: '.$keyId,
                    'X-CCS-Timestamp: ' . $time, 'X-CCS-Delivery-Id: ' . $row['id'], 'X-CCS-Signature: ' . $signature],
            ]);
            if ($ca = getenv('CCS_CALLBACK_CA_FILE')) {
                $configured = $configured && curl_setopt($curl, CURLOPT_CAINFO, $ca);
            }
            if ($configured && curl_exec($curl) !== false) {
                $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            }
        } catch (Problem) {
            // Recheck DNS on every attempt, including after temporarily unavailable DNS.
        }
        $db->atomic(static function () use ($db,$row,$code,$window) {
            $current = $db->row("SELECT created_at+?::int*interval '1 second'>clock_timestamp() AS within_window
                FROM notification_deliveries WHERE id=? AND claim_token=? AND next_attempt_at>clock_timestamp()
                FOR UPDATE",[$window,$row['id'],$row['claim_token']]);
            if (!$current) {
                return;
            }
            $retry = $code === 0 || in_array($code, [408,429], true) || $code >= 500;
            $state = $code >= 200 && $code < 300 ? 'delivered' : ($retry && $current['within_window'] ? 'pending' : 'undelivered');
            $limit = max(1,min(3600,1 << min(12,1+$row['attempts'])));
            $delay = random_int(1,$limit);
            $db->query("UPDATE notification_deliveries SET status=?,claim_token=NULL,attempts=attempts+1,last_http_status=?,
                delivered_at=CASE WHEN ?='delivered' THEN statement_timestamp() END,
                terminal_at=CASE WHEN ?<>'pending' THEN statement_timestamp() END,
                next_attempt_at=least(created_at+?::int*interval '1 second',statement_timestamp()+?::int*interval '1 second') WHERE id=?",
                [$state,$code ?: null,$state,$state,$window,$delay,$row['id']]);
        });
        return true;
    }
}
