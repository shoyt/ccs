<?php

declare(strict_types=1);

namespace CCS\Tests\System;

use CCS\Api\Input;
use CCS\Api\Service;
use CCS\Notifications\Delivery;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

use function CCS\Tests\phpCliBinary;

require_once dirname(__DIR__).'/php-cli.php';

final class CallbackDeliveryTest extends TestCase
{
    public function testIndependentEventsSignaturesAndDeliveryFailures(): void
    {
        $api = Runtime::service();
        self::assertSame('ccs_test', $api->db->row('SELECT current_database() AS n')['n']);
        $ip = gethostbyname(gethostname());
        $dir = sys_get_temp_dir().'/ccs-callback-'.Input::uuid();
        mkdir($dir,0700);
        $config = "[req]\ndistinguished_name=dn\n[dn]\n[leaf]\nsubjectAltName=IP:$ip\nbasicConstraints=CA:TRUE\n";
        file_put_contents("$dir/tls.cnf",$config);
        $key = openssl_pkey_new(['private_key_bits'=>2048]);
        $options = ['config'=>"$dir/tls.cnf",'digest_alg'=>'sha256'];
        $csr = openssl_csr_new(['commonName'=>$ip],$key,$options);
        $cert = openssl_csr_sign($csr,null,$key,1,$options+['x509_extensions'=>'leaf']);
        openssl_x509_export_to_file($cert,"$dir/cert.pem");
        openssl_pkey_export_to_file($key,"$dir/key.pem");
        $proc = proc_open([phpCliBinary(),dirname(__DIR__).'/Integration/callback-server.php',$ip,$dir],
            [0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
        try {
            stream_set_timeout($pipes[1], 15);
            $port = trim((string)fgets($pipes[1]));
            self::assertTrue(ctype_digit($port) && (int)$port > 0 && (int)$port <= 65535, 'Callback receiver did not report a listening port.');
            $authority = $ip.':'.$port;
            $base = 'https://'.$authority;
            putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST='.json_encode([$authority=>[$ip]]));
            putenv("CCS_CALLBACK_CA_FILE=$dir/cert.pem");
            $registry = (object)['qa'=>(object)['$callbackUri'=>"$base/change"]];
            $body = (object)['configuration'=>(object)['clientIds'=>$registry]];
            $initial = $api->ops->accept($body,null);
            $api->ops->process($initial['operationId']);
            $identity = (object)['ownerId'=>$initial['ownerId'],'appId'=>$initial['appId'],'credential'=>$initial['ownerCredential']];
            $token = $api->auth->exchange($identity)['accessToken'];
            [, $keyResult] = $api->handle('POST','/api/v1/callback-keys',(object)['appId'=>$initial['appId'],'callbackUri'=>"$base/change",'clientId'=>'qa'],$token);
            $request = ['appId'=>$initial['appId'],'callbackUri'=>"$base/change",'clientId'=>'qa'];
            foreach ([[$request,409,'KEY_ALREADY_RETRIEVED'],
                [array_replace($request,['clientId'=>'absent']),404,'NOT_FOUND'],
                [array_replace($request,['clientId'=>[]]),403,'FORBIDDEN'],
                [array_replace($request,['rotate'=>'yes']),400,'INVALID_CALLBACK_KEY_REQUEST']] as [$body,$statusCode,$code]) {
                try {
                    $api->handle('POST','/api/v1/callback-keys',(object)$body,$token);
                    self::fail('Issued a callback key to an ineligible request.');
                } catch (\CCS\Api\Problem $problem) {
                    self::assertSame([$statusCode,$code],[$problem->status,$problem->errors[0]['code']]);
                }
            }
            $root = Runtime::keys()->load()[2];
            $metadata = static function (string $id) use ($api,$token): array {
                [, $status] = $api->handle('GET','/api/v1/operations/'.$id,(object)[],$token);
                return $status['deliveries'][0];
            };
            $pending = $metadata($initial['operationId']);
            foreach (['lastHttpStatus','deliveredAt','terminalAt'] as $field) {
                self::assertNull($pending[$field]);
            }
            $directory = getenv('CCS_KEY_DIR');
            try {
                putenv("CCS_KEY_DIR=$dir/missing");
                try {
                    Delivery::once($api->db);
                    self::fail('Claimed delivery proceeded with no current signing key.');
                } catch (\RuntimeException $failure) {
                    self::assertSame('Key store unavailable.',$failure->getMessage());
                }
                self::assertFalse(Delivery::once($api->db));
                self::assertSame(0,$metadata($initial['operationId'])['attempts']);
                self::assertFileDoesNotExist("$dir/events");
            } finally {
                putenv($directory === false ? 'CCS_KEY_DIR' : 'CCS_KEY_DIR='.$directory);
            }
            $api->db->query('UPDATE notification_deliveries SET next_attempt_at=clock_timestamp() WHERE operation_id=?',[$initial['operationId']]);
            $this->verifyLeaseBeforeSending($api,$initial['operationId'],$dir);
            $api->db->query('UPDATE notification_deliveries SET next_attempt_at=clock_timestamp() WHERE operation_id=?',[$initial['operationId']]);
            // The disposable CA is absent from the system trust store.
            putenv('CCS_CALLBACK_CA_FILE');
            try {
                self::assertTrue(Delivery::once($api->db));
                $untrusted = $metadata($initial['operationId']);
                self::assertSame('pending',$untrusted['status']);
                self::assertNull($untrusted['lastHttpStatus']);
                self::assertFileDoesNotExist("$dir/events");
            } finally {
                putenv("CCS_CALLBACK_CA_FILE=$dir/cert.pem");
            }
            $api->db->query('UPDATE notification_deliveries SET next_attempt_at=clock_timestamp() WHERE operation_id=?',[$initial['operationId']]);
            self::assertTrue(Delivery::once($api->db));
            $success = $metadata($initial['operationId']);
            self::assertSame(200,$success['lastHttpStatus']);
            self::assertMatchesRegularExpression('/Z$/',$success['deliveredAt']);
            self::assertSame($success['terminalAt'],$success['deliveredAt']);
            $event = json_decode(trim(file_get_contents("$dir/events")),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame('/change',$event['path']);
            $headers = $event['headers'];
            self::assertSame(Delivery::signature(base64_decode($keyResult['signingKey']), (int)$headers['x-ccs-timestamp'],$headers['x-ccs-delivery-id'],$event['body']), $headers['x-ccs-signature']);
            self::assertSame('versionChanged',json_decode($event['body'])->eventType);
            [, $status] = $api->handle('GET','/api/v1/operations/'.$initial['operationId'],(object)[],$token);
            [, $result] = $api->handle('GET','/api/v1/credential-results/'.$status['credentialResults'][0]['resultId'],(object)[],$token);
            $clientToken = $api->auth->exchange((object)['appId'=>$initial['appId'],'clientId'=>'qa','credential'=>$result['credential']])['accessToken'];
            $rotation = ['appId'=>$initial['appId'],'callbackUri'=>"$base/change",'rotate'=>true];
            try {
                $api->handle('POST','/api/v1/callback-keys',(object)($rotation+['clientId'=>'another']),$clientToken);
                self::fail('Client rotated a different recipient key.');
            } catch (\CCS\Api\Problem $problem) {
                self::assertSame(403,$problem->status);
            }
            [, $rotated] = $api->handle('POST','/api/v1/callback-keys',(object)$rotation,$clientToken);
            self::assertSame('v2',$rotated['keyId']);
            $actor = $api->auth->principal($token);
            foreach (['redirect'=>'undelivered','gone'=>'undelivered','fail'=>'pending','timeout'=>'pending'] as $path=>$expected) {
                $op = $api->ops->accept((object)['appId'=>$initial['appId'],'action'=>'revoke','expectedVersion'=>99,'callbackUri'=>"$base/$path"],$actor);
                $api->ops->process($op['operationId']);
                self::assertTrue(Delivery::once($api->db,$root));
                $status = $api->db->row('SELECT status,event FROM notification_deliveries WHERE operation_id=?',[$op['operationId']]);
                self::assertSame($expected,$status['status']);
                $delivery = $metadata($op['operationId']);
                self::assertSame(['redirect'=>302,'gone'=>410,'fail'=>503,'timeout'=>null][$path],$delivery['lastHttpStatus']);
                self::assertSame($expected === 'pending', $delivery['terminalAt'] === null);
                self::assertNull($delivery['deliveredAt']);
                self::assertSame('conflict',json_decode($status['event'])->status);
                // Exhaust the configured window deterministically on the synthetic delivery.
                if ($expected === 'pending') {
                    $before = file_get_contents("$dir/events");
                    $api->db->query("UPDATE notification_deliveries SET created_at=now()-interval '2 days',next_attempt_at=now() WHERE operation_id=?",[$op['operationId']]);
                    self::assertTrue(Delivery::once($api->db,$root));
                    self::assertSame('undelivered',$api->db->row('SELECT status FROM notification_deliveries WHERE operation_id=?',[$op['operationId']])['status']);
                    self::assertSame($before,file_get_contents("$dir/events"));
                    $expired = $metadata($op['operationId']);
                    self::assertSame($delivery['lastHttpStatus'],$expired['lastHttpStatus']);
                    self::assertNotNull($expired['terminalAt']);
                    self::assertNull($expired['deliveredAt']);
                    self::assertSame(1,$api->db->row('SELECT attempts FROM notification_deliveries WHERE operation_id=?',[$op['operationId']])['attempts']);
                }
            }
            self::assertStringNotContainsString('/redirect-target',file_get_contents("$dir/events"));
            foreach (['completed'=>null,'failed'=>(object)['clientIds'=>null]] as $expected=>$template) {
                $op = $api->ops->accept((object)[
                    'appId'=>$initial['appId'],'expectedVersion'=>$expected === 'completed' ? 1 : 2,
                    'configuration'=>$template,'callbackUri'=>"$base/outcome",
                ],$actor);
                $api->ops->process($op['operationId']);
                self::assertTrue(Delivery::once($api->db,$root));
                $delivery = $api->db->row('SELECT status,event FROM notification_deliveries WHERE operation_id=?',[$op['operationId']]);
                self::assertSame('delivered',$delivery['status']);
                $event = json_decode($delivery['event']);
                self::assertSame($expected,$event->status);
                self::assertFalse(property_exists($event,'configuration'));
                if ($expected === 'completed') {
                    self::assertSame(2,$event->version);
                    self::assertNotEmpty($event->lastUpdate);
                }
            }
            $subscribers = new \stdClass();
            for ($i=0;$i<8;++$i) {
                $subscribers->{'fixture-'.$i} = (object)['$callbackUri'=>"$base/change"];
            }
            $fanout = $api->ops->accept((object)['appId'=>$initial['appId'],'expectedVersion'=>2,
                'configuration'=>(object)['clientIds'=>$subscribers],'callbackUri'=>"$base/outcome"],$actor);
            $api->ops->process($fanout['operationId']);
            for ($i=0;$i<9;++$i) {
                self::assertTrue(Delivery::once($api->db,$root));
            }
            $timing = $api->db->row("SELECT count(*) AS delivered,
                round((percentile_cont(0.50) WITHIN GROUP (ORDER BY extract(epoch FROM last_update-created_at)*1000))::numeric,2) AS median,
                round((percentile_cont(0.95) WITHIN GROUP (ORDER BY extract(epoch FROM last_update-created_at)*1000))::numeric,2) AS p95
                FROM notification_deliveries WHERE operation_id=? AND status='delivered'",[$fanout['operationId']]);
            self::assertSame(9,$timing['delivered']);
            file_put_contents(dirname(__DIR__,2).'/docs/test-results/callback-latency.json',
                json_encode(['clientSubscriptions'=>8,'operationCallbacks'=>1,'delivered'=>$timing['delivered'],
                    'medianMs'=>(float)$timing['median'],'p95Ms'=>(float)$timing['p95']],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
            $op = $api->ops->accept((object)['appId'=>$initial['appId'],'action'=>'revoke','expectedVersion'=>99,'callbackUri'=>"$base/lease"],$actor);
            $api->ops->process($op['operationId']);
            self::assertTrue(Delivery::once($api->db,$root));
            self::assertFileExists("$dir/abandoned");
            self::assertSame('pending',$metadata($op['operationId'])['status']);
            self::assertTrue(Delivery::once($api->db,$root));
            self::assertSame('delivered',$metadata($op['operationId'])['status']);
            $events = array_map(static fn($line) => json_decode($line,true,flags:JSON_THROW_ON_ERROR),file("$dir/events"));
            $replayed = array_values(array_filter($events,static fn($e) => $e['path'] === '/lease'));
            self::assertCount(2,$replayed);
            self::assertSame($replayed[0]['body'],$replayed[1]['body']);
            self::assertSame($replayed[0]['headers']['x-ccs-delivery-id'],$replayed[1]['headers']['x-ccs-delivery-id']);
            $op = $api->ops->accept((object)['appId'=>$initial['appId'],'action'=>'revoke','expectedVersion'=>99,'callbackUri'=>"$base/fenced"],$actor);
            $api->ops->process($op['operationId']);
            self::assertTrue(Delivery::once($api->db,$root));
            self::assertFileExists("$dir/superseded");
            $claimed = $metadata($op['operationId']);
            self::assertSame('pending',$claimed['status']);
            self::assertSame(0,$claimed['attempts']);
            self::assertFalse(Delivery::once($api->db,$root));
            $api->db->query('UPDATE notification_deliveries SET next_attempt_at=clock_timestamp() WHERE operation_id=?',[$op['operationId']]);
            self::assertTrue(Delivery::once($api->db,$root));
            self::assertSame('delivered',$metadata($op['operationId'])['status']);
            foreach (['worker-stop','database-disconnect'] as $fault) {
                $interrupted = $api->ops->accept((object)['appId'=>$initial['appId'],'action'=>'revoke','expectedVersion'=>99,'callbackUri'=>"$base/$fault"],$actor);
                $api->ops->process($interrupted['operationId']);
                $this->verifyInterruptedDelivery($api,$dir,$fault,$interrupted['operationId'],$root);
            }
            $noticeKey = random_bytes(32);
            file_put_contents("$dir/recovery-notice",base64_encode($noticeKey));
            putenv("CCS_RECOVERY_NOTIFICATION_URI=$base/administration");
            putenv("CCS_RECOVERY_NOTIFICATION_KEY_FILE=$dir/recovery-notice");
            $api->handle('POST','/api/v1/auth/recovery/enroll',$identity,null);
            [, $replacement] = $api->handle('POST','/api/v1/auth/recovery/enroll',$identity,null);
            [, $freshOwner] = $api->handle('POST','/api/v1/auth/recovery/redeem',(object)['appId'=>$identity->appId,
                'ownerId'=>$identity->ownerId,'recoveryCode'=>$replacement['recoveryCodes'][0]],null);
            foreach (['enrolled','replaced','redeemed'] as $event) {
                self::assertTrue(Delivery::once($api->db));
                $messages = file("$dir/events",FILE_IGNORE_NEW_LINES);
                $last = json_decode(end($messages),true,flags:JSON_THROW_ON_ERROR);
                self::assertSame('/administration',$last['path']);
                self::assertEquals(['appId'=>$initial['appId'],'event'=>"ownerRecovery.$event"],json_decode($last['body'],true));
                $headers = $last['headers'];
                self::assertSame('recovery-v1',$headers['x-ccs-key-id']);
                self::assertSame(Delivery::signature($noticeKey,(int)$headers['x-ccs-timestamp'],$headers['x-ccs-delivery-id'],$last['body']),$headers['x-ccs-signature']);
            }
            self::assertFalse(Delivery::once($api->db));
            $identity->credential = $freshOwner['ownerCredential'];
            $api->handle('POST','/api/v1/auth/recovery/enroll',$identity,null);
            $messageCount = count(file("$dir/events"));
            file_put_contents("$dir/recovery-notice",'invalid fixture key');
            self::assertTrue(Delivery::once($api->db));
            $notice = $api->db->row("SELECT id,status,attempts FROM notification_deliveries
                WHERE recovery_audit_id IS NOT NULL AND status='pending'");
            self::assertSame(1,$notice['attempts']);
            foreach (['unset','missing','short','changed-destination'] as $index=>$fault) {
                file_put_contents("$dir/recovery-notice",base64_encode($fault === 'short' ? 'short' : $noticeKey));
                putenv(match ($fault) {
                    'unset' => 'CCS_RECOVERY_NOTIFICATION_KEY_FILE',
                    'missing' => "CCS_RECOVERY_NOTIFICATION_KEY_FILE=$dir/absent",
                    default => "CCS_RECOVERY_NOTIFICATION_KEY_FILE=$dir/recovery-notice",
                });
                putenv('CCS_RECOVERY_NOTIFICATION_URI='.$base.($fault === 'changed-destination' ? '/other' : '/administration'));
                $api->db->query('UPDATE notification_deliveries SET next_attempt_at=now() WHERE id=?',[$notice['id']]);
                self::assertTrue(Delivery::once($api->db));
                self::assertSame(['status'=>'pending','attempts'=>$index+2,'last_http_status'=>null],
                    $api->db->row('SELECT status,attempts,last_http_status FROM notification_deliveries WHERE id=?',[$notice['id']]));
                self::assertCount($messageCount,file("$dir/events"));
            }
            $api->db->query("UPDATE notification_deliveries SET created_at=now()-interval '2 days',next_attempt_at=now() WHERE id=?",[$notice['id']]);
            self::assertTrue(Delivery::once($api->db));
            self::assertSame('undelivered',$api->db->row('SELECT status FROM notification_deliveries WHERE id=?',[$notice['id']])['status']);
            self::assertCount($messageCount,file("$dir/events"));
        } finally {
            putenv('CCS_RECOVERY_NOTIFICATION_URI');
            putenv('CCS_RECOVERY_NOTIFICATION_KEY_FILE');
            if (is_file("$dir/recovery-notice")) {unlink("$dir/recovery-notice");}
            fclose($pipes[0]);
            fclose($pipes[1]);
            $receiverExit = proc_close($proc);
            putenv('CCS_CALLBACK_CA_FILE');
            putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST');
            foreach (['tls.cnf','port','cert.pem','key.pem','events','abandoned','superseded',
                'worker-stop.accepted','worker-stop.release','database-disconnect.accepted','database-disconnect.release'] as $name) {
                if (is_file("$dir/$name")) {
                    unlink("$dir/$name");
                }
            }
            rmdir($dir);
        }
        self::assertSame(0,$receiverExit,'Callback receiver failed during the fixture run.');
    }

    private function verifyLeaseBeforeSending(Service $api, string $operation, string $dir): void
    {
        $lock = fopen(getenv('CCS_KEY_DIR').'/lock','re');
        self::assertTrue(flock($lock,LOCK_EX));
        try {
            $child = proc_open([phpCliBinary(),__DIR__.'/callback-attempt.php'],
                [STDIN,1=>['pipe','w'],STDERR],$pipes);
            stream_set_timeout($pipes[1],5);
            self::assertGreaterThan(0,(int)fgets($pipes[1]));
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                $row = $api->db->row('SELECT claim_token,next_attempt_at>clock_timestamp() AS leased
                    FROM notification_deliveries WHERE operation_id=?',[$operation]);
                if ($row['leased']) {break;}
                usleep(10000);
            } while (hrtime(true) < $deadline);
            self::assertTrue($row['leased']);
            // A second connection supersedes the claim while the notifier waits for the key ring.
            $updated = $api->db->query('UPDATE notification_deliveries SET claim_token=gen_random_uuid()
                WHERE operation_id=? AND claim_token=?',[$operation,$row['claim_token']]);
            self::assertSame(1,$updated->rowCount());
        } finally {
            flock($lock,LOCK_UN);
            fclose($lock);
            if (isset($pipes[1])) {fclose($pipes[1]);}
            if (isset($child) && is_resource($child)) {$exit = proc_close($child);}
        }
        self::assertSame(0,$exit);
        self::assertSame(['status'=>'pending','attempts'=>0],$api->db->row(
            'SELECT status,attempts FROM notification_deliveries WHERE operation_id=?',[$operation]));
        self::assertFileDoesNotExist("$dir/events");
    }

    private function verifyInterruptedDelivery(Service $api, string $dir, string $fault, string $operation, string $root): void
    {
        $command = [phpCliBinary(),__DIR__.'/callback-attempt.php'];
        $checkpoint = $fault === 'worker-stop' && getenv('CCS_COVERAGE_DIR');
        if ($checkpoint) {$command[] = '--checkpoint-kill';}
        $proc = proc_open($command,[STDIN,1=>['pipe','w'],STDERR],$pipes);
        $marker = "$dir/$fault";
        try {
            stream_set_timeout($pipes[1],5);
            $pid = (int)fgets($pipes[1]);
            self::assertGreaterThan(0,$pid);
            $deadline = hrtime(true) + 5_000_000_000;
            while (!is_file("$marker.accepted") && hrtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertFileExists("$marker.accepted");
            $session = $api->db->row("SELECT xact_start IS NULL AS outside_transaction FROM pg_stat_activity
                WHERE pid=? AND datname=current_database()",[$pid]);
            self::assertTrue($session['outside_transaction']);
            if ($fault === 'worker-stop') {
                self::assertTrue(proc_terminate($proc,$checkpoint ? SIGUSR1 : SIGKILL));
            } else {
                self::assertTrue($api->db->row('SELECT pg_terminate_backend(pid) AS stopped FROM pg_stat_activity
                    WHERE pid=? AND datname=current_database()',[$pid])['stopped']);
            }
            touch("$marker.release");
            fclose($pipes[1]);
            $exit = proc_close($proc);
            self::assertSame($fault === 'worker-stop' ? 9 : 2,$exit);
        } finally {
            touch("$marker.release");
            if (is_resource($proc)) {
                proc_terminate($proc,9);
                proc_close($proc);
            }
        }
        $pending = $api->db->row('SELECT status,attempts,claim_token IS NOT NULL AS leased FROM notification_deliveries WHERE operation_id=?',[$operation]);
        self::assertSame(['status'=>'pending','attempts'=>0,'leased'=>true],$pending);
        $api->db->query('UPDATE notification_deliveries SET next_attempt_at=clock_timestamp() WHERE operation_id=?',[$operation]);
        self::assertTrue(Delivery::once($api->db,$root));
        self::assertSame('delivered',$api->db->row('SELECT status FROM notification_deliveries WHERE operation_id=?',[$operation])['status']);
        $events = array_map(static fn ($line) => json_decode($line,true,flags:JSON_THROW_ON_ERROR), file("$dir/events"));
        $seen = array_values(array_filter($events,static fn ($e) => $e['path'] === '/'.$fault));
        self::assertCount(2,$seen);
        self::assertSame($seen[0]['body'],$seen[1]['body']);
        self::assertSame($seen[0]['headers']['x-ccs-delivery-id'],$seen[1]['headers']['x-ccs-delivery-id']);
    }
}
