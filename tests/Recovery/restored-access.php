<?php

declare(strict_types=1);

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Api\Service;
use CCS\Crypto\Envelope;
use CCS\Runtime;

require dirname(__DIR__,2).'/bootstrap.php';

function verifyCondition(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function denied(int $status, callable $action): void
{
    try {
        $action();
    } catch (Problem $error) {
        verifyCondition($error->status === $status,'Unexpected restore authorization status.');
        return;
    }
    throw new RuntimeException('Restored authorization admitted an ineligible request.');
}

function auditFingerprint(Service $service, string $app): string
{
    $row = $service->db->row("SELECT jsonb_agg(to_jsonb(e) ORDER BY e.id)::text AS events FROM audit_events e
        JOIN configurations a ON a.id=e.configuration_id WHERE a.app_id=?",[$app]);
    verifyCondition(is_string($row['events']),'Missing fixture audit history.');
    return hash('sha256',$row['events']);
}

/** Observe the existing usage ledger while this disposable fixture has a single writer. */
function chargedWrapFingerprint(Service $service, Envelope $crypto): string
{
    $read = static fn (): array => $service->db->query(
        'SELECT id, spent FROM wrap_usage WHERE NOT retired ORDER BY id'
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    $before = $read();
    $crypto->seal('disposable recovery probe', 'ccs:test:recovery-key');
    $changed = [];
    foreach ($read() as $id => $spent) {
        if (!array_key_exists($id, $before) || (int) $spent === (int) $before[$id]) {
            continue;
        }
        verifyCondition((int) $spent === (int) $before[$id] + 1, 'Concurrent wrap in recovery fixture.');
        $changed[] = $id;
    }
    verifyCondition(count($changed) === 1 && preg_match('/^[a-f0-9]{64}$/D', $changed[0]) === 1,
        'Expected one charged recovery key.');
    return $changed[0];
}

function seedAccess(bool $includeDeferred = false): void
{
    $s = Runtime::service();
    verifyCondition(getenv('CCS_FAULT_FIXTURE') === 'disposable' &&
        $s->db->row('SELECT current_database() AS db')['db'] === 'ccs','Use the disposable backup fixture.');
    // Workers and notifier are paused. Only the local test process permits this fixture destination.
    $host = gethostbyname('postgres');
    putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST='.json_encode([$host.':443'=>[$host]],JSON_THROW_ON_ERROR));
    $request = (object)['configuration'=>(object)['marker'=>1,'clientIds'=>(object)['reader'=>(object)[]]],
        'callbackUri'=>"https://$host/fixture",'idempotencyKey'=>Input::uuid()];
    $reg = $s->ops->accept($request,null);
    $s->ops->process($reg['operationId']);
    $app = $reg['appId'];
    $identity = (object)['appId'=>$app,'ownerId'=>$reg['ownerId'],'credential'=>$reg['ownerCredential']];
    $owner = $s->auth->exchange($identity)['accessToken'];
    $route = '/api/v1/operations/'.$reg['operationId'];
    [, $status] = $s->handle('GET',$route,(object)[],$owner);
    verifyCondition(count($status['deliveries']) === 1 && $status['deliveries'][0]['status'] === 'pending','Missing pending fixture callback.');
    $consumed = '/api/v1/credential-results/'.$status['credentialResults'][0]['resultId'];
    [, $result] = $s->handle('GET',$consumed,(object)[],$owner);
    $client = (object)['appId'=>$app,'clientId'=>'reader','credential'=>$result['credential']];
    $oldToken = $s->auth->exchange($client)['accessToken'];
    [, $rotation] = $s->handle('POST','/api/v1/credentials/rotate',(object)['appId'=>$app,'clientId'=>'reader'],$owner);
    $pending = '/api/v1/credential-results/'.$rotation['resultId'];
    $patch = (object)['appId'=>$app,'version'=>1,'writeMode'=>'partial','configuration'=>(object)['marker'=>2]];
    if ($includeDeferred) {
        $patch->inheritance = json_decode('{"layers":{"prod":{"values":{"environment":"prod"}},"west":{"parent":"prod","values":{"region":"west"}}},"assignments":{"reader":"west"}}');
    }
    $write = $s->ops->accept($patch,$s->auth->principal($owner));
    $s->ops->process($write['operationId']);
    $proof = random_bytes(32);
    $enrolled = $s->ops->accept((object)['configuration'=>null,'idempotencyKey'=>Input::uuid(),'recoveryCommitment'=>hash('sha256',$proof)],null);
    $scope = (object)['appId'=>$enrolled['appId'],'ownerId'=>$enrolled['ownerId'],'recoveryProof'=>bin2hex($proof)];
    $recovery = '/api/v1/operations/'.$enrolled['operationId'].'/recovery/status';
    [, $open] = $s->handle('POST',$recovery,$scope,null);
    verifyCondition($open['generation'] === 0,'Recovery proof must be open when captured.');
    $fixture = compact('request','identity','route','consumed','client','oldToken','pending','scope','recovery','host');
    if ($includeDeferred) {
        $deferred = $s->ops->accept((object)['configuration'=>(object)['retry'=>'preserved']], null);
        $fixture['deferredId'] = $deferred['operationId'];
        $s->db->query("UPDATE operations SET retry_after=now()+interval '1 day' WHERE id=?", [$deferred['operationId']]);
    }
    [, $saved] = $s->handle('POST','/api/v1/auth/recovery/enroll',$identity,null);
    $fixture['savedCodes'] = $saved['recoveryCodes'];
    verifyCondition(count($fixture['savedCodes']) === 2,'Saved codes missing from disposable restore fixture.');
    $fixture['audit'] = auditFingerprint($s,$app);
    $fixture['deliveries'] = $status['deliveries'];
    [$crypto] = Runtime::keys()->load();
    echo json_encode($crypto->seal($fixture,'ccs:test:restored-access'),JSON_THROW_ON_ERROR);
}

function changeOwnerAfterBackup(): void
{
    verifyCondition(getenv('CCS_FAULT_FIXTURE') === 'disposable' && getenv('PGHOST') === 'postgres',
        'Use the disposable source.');
    [$crypto] = Runtime::keys()->load();
    $f = $crypto->open(json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR),'ccs:test:restored-access');
    $s = Runtime::service();
    $f->retiredIdentity = clone $f->identity;
    $f->retiredBearer = $s->auth->exchange($f->identity)['accessToken'];
    [, $fresh] = $s->handle('POST','/api/v1/auth/recovery/redeem',(object)[
        'ownerId'=>$f->identity->ownerId,'appId'=>$f->identity->appId,'recoveryCode'=>$f->savedCodes[0],
    ],null);
    $f->identity->credential = $fresh['ownerCredential'];
    $f->savedCodes[] = $fresh['replacementRecoveryCode'];
    denied(401,fn () => $s->auth->exchange($f->retiredIdentity));
    denied(401,fn () => $s->auth->principal($f->retiredBearer));
    $s->auth->exchange($f->identity);
    $f->audit = auditFingerprint($s,$f->identity->appId);
    $f->sourceWrapKeySha256 = chargedWrapFingerprint($s, $crypto);
    echo json_encode($crypto->seal($f,'ccs:test:restored-access'),JSON_THROW_ON_ERROR);
}

function verifyAccess(string $backupId, bool $tierOne): void
{
    $started = hrtime(true);
    verifyCondition(getenv('CCS_RESTORE_ISOLATED') === '1' && getenv('PGHOST') === 'restore-db' &&
        getenv('PGDATABASE') === 'ccs_restore_verify','Use a fresh isolated restore database.');
    $sealed = json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
    $command = [PHP_BINARY,'bin/backup.php','verify',$backupId];
    if ($tierOne) {$command[] = '--tier1';}
    $process = proc_open($command,[0=>STDIN,1=>['pipe','w'],2=>STDERR],$pipes);
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    verifyCondition(proc_close($process) === 0,'Isolated backup verification failed.');
    $report = json_decode($json,true,flags:JSON_THROW_ON_ERROR);
    [$crypto] = Runtime::keys()->load();
    $f = $crypto->open($sealed,'ccs:test:restored-access');
    $s = Runtime::service();
    $app = $f->identity->appId;
    $owner = $s->auth->exchange($f->identity)['accessToken'];
    if ($tierOne) {
        if (isset($f->sourceWrapKeySha256)) {
            $targetKey = chargedWrapFingerprint($s, $crypto);
            verifyCondition($f->sourceWrapKeySha256 !== $targetKey, 'Restore retained the source wrapping key.');
            $report['sourceWrapKeySha256'] = $f->sourceWrapKeySha256;
            $report['targetWrapKeySha256'] = $targetKey;
        }
        denied(401,fn () => $s->auth->exchange($f->retiredIdentity));
        denied(401,fn () => $s->auth->principal($f->retiredBearer));
        $report['postBackupOwnerReplacementVerified'] = true;
        $report['retiredCredentialHttpStatus'] = 401;
        $report['retiredBearerHttpStatus'] = 401;
    }
    foreach ([1,2] as $version) {
        [, $view] = $s->handle('POST','/api/v1/get',(object)['appId'=>$app,'version'=>$version],$owner);
        verifyCondition($view['configuration']->marker === $version && $view['version'] === $version,'Incorrect historical configuration.');
        if ($version === 1) {
            $report['restoreToFirstAuthorizedReadMilliseconds'] = round((hrtime(true)-$started)/1e6, 3);
        }
    }
    foreach ($f->savedCodes as $code) {
        $redeem = (object)['appId'=>$app,'ownerId'=>$f->identity->ownerId,'recoveryCode'=>$code];
        denied(401,fn () => $s->handle('POST','/api/v1/auth/recovery/redeem',$redeem,null));
    }
    denied(401,fn () => $s->auth->exchange($f->client));
    denied(401,fn () => $s->auth->principal($f->oldToken));
    denied(404,fn () => $s->handle('GET',$f->consumed,(object)[],$owner));
    denied(401,fn () => $s->handle('POST',$f->recovery,$f->scope,null));
    verifyCondition(auditFingerprint($s,$app) === $f->audit,'Audit rows changed across restore.');
    $resultPath = $f->pending;
    $resultState = static fn () => $s->db->row('SELECT r.expires_at<=clock_timestamp() AS expired
        FROM credential_results r JOIN credentials k ON k.id=r.credential_id
        JOIN clients c ON c.id=k.client_id JOIN configurations a ON a.id=c.configuration_id
        WHERE r.id=? AND r.consumed_at IS NULL AND r.document IS NOT NULL AND a.app_id=? AND c.client_id=?
        AND NOT a.revoked AND NOT c.revoked AND NOT k.revoked AND (k.valid_until IS NULL OR k.valid_until>clock_timestamp())',
        [basename($f->pending),$app,$f->client->clientId]);
    $state = $resultState();
    verifyCondition(is_bool($state['expired'] ?? null),'Expected the original unconsumed client result.');
    try {
        [, $new] = $s->handle('GET',$resultPath,(object)[],$owner);
        verifyCondition(!$state['expired'],'An expired credential result was released.');
        $report['clientResultDisposition'] = 'consumed';
    } catch (Problem $error) {
        if ($error->status !== 404 || $error->errors[0]['code'] !== 'RESULT_UNAVAILABLE' ||
            ($resultState()['expired'] ?? null) !== true) {
            throw $error;
        }
        [, $rotation] = $s->handle('POST','/api/v1/credentials/rotate',(object)['appId'=>$app,'clientId'=>$f->client->clientId],$owner);
        $resultPath = '/api/v1/credential-results/'.$rotation['resultId'];
        verifyCondition($resultPath !== $f->pending,'Rotation reused an expired result.');
        [, $new] = $s->handle('GET',$resultPath,(object)[],$owner);
        denied(404,fn () => $s->handle('GET',$f->pending,(object)[],$owner));
        $report['clientResultDisposition'] = 'expired-and-rotated';
    }
    denied(404,fn () => $s->handle('GET',$resultPath,(object)[],$owner));
    $f->client->credential = $new['credential'];
    $token = $s->auth->exchange($f->client)['accessToken'];
    denied(403,fn () => $s->handle('POST','/api/v1/get',(object)['appId'=>$app,'mode'=>'base'],$token));
    denied(403,fn () => $s->handle('POST','/api/v1/get',(object)['appId'=>$app,'clientId'=>'other'],$token));
    denied(403,fn () => $s->handle('POST','/api/v1/credentials/revoke',(object)['appId'=>$app,'clientId'=>'reader'],$token));
    denied(404,fn () => $s->handle('GET','/api/v1/absent',(object)[],$token));
    [, $view] = $s->handle('POST','/api/v1/get',(object)['appId'=>$app],$token);
    verifyCondition($view['configuration']->marker === 2,'Restored client read failed.');
    if (isset($f->deferredId)) {
        verifyCondition($view['configuration']->environment === 'prod' && $view['configuration']->region === 'west',
            'Restored assignment or parent layer was lost.');
    }
    putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST='.json_encode([$f->host.':443'=>[$f->host]],JSON_THROW_ON_ERROR));
    $duplicate = $s->ops->accept($f->request,null);
    verifyCondition(!isset($duplicate['ownerCredential']) && $f->route === '/api/v1/operations/'.$duplicate['operationId'],'Restored idempotency mismatch.');
    [, $status] = $s->handle('GET',$f->route,(object)[],$owner);
    verifyCondition(json_encode($status['deliveries'],JSON_THROW_ON_ERROR) === json_encode($f->deliveries,JSON_THROW_ON_ERROR),'Callback state changed across restore.');
    $update = $s->ops->accept((object)['appId'=>$app,'version'=>2,'writeMode'=>'partial',
        'configuration'=>(object)['marker'=>3]],$s->auth->principal($owner));
    $s->ops->process($update['operationId']);
    [, $view] = $s->handle('POST','/api/v1/get',(object)['appId'=>$app,'mode'=>'base'],$owner);
    verifyCondition($view['version'] === 3 && $view['configuration']->marker === 3,'Restored write did not commit.');
    $report['verifiedRestoredWrites'] = 1;
    if (isset($f->deferredId)) {
        $id = $f->deferredId;
        $state = static fn() => $s->db->row("SELECT a.version,
            EXISTS(SELECT 1 FROM outbox_events WHERE operation_id=o.id) AS pending
            FROM operations o JOIN configurations a ON a.id=o.configuration_id WHERE o.id=?", [$id]);
        $s->ops->process($id);
        verifyCondition($report['deferredOperationsVerified'] === 1 && $state() === ['version'=>0,'pending'=>true],
            'Restore lost deferred work or applied it before its retry deadline.');
        $s->db->query("UPDATE operations SET retry_after=now()-interval '1 second' WHERE id=?", [$id]);
        $s->ops->process($id);
        $s->ops->process($id);
        verifyCondition($state() === ['version'=>1,'pending'=>false], 'Deferred redelivery did not commit exactly once.');
        $report['deferredRedeliveryVerified'] = true;
    }
    if ($tierOne) {
        $report['replayedOperations'] = [];
        $outstandingIds = [explode('/', $f->recovery)[4], $f->deferredId];
        verifyCondition(count(array_unique($outstandingIds)) === $report['preReplay']['tables']['outbox_events']['rows'],
            'Fixture does not account for every captured outbox entry.');
        foreach ($outstandingIds as $id) {
            $effects = static fn () => $s->db->row("SELECT o.status, o.result_version,
                (SELECT count(*) FROM configuration_versions WHERE configuration_id=o.configuration_id) AS versions,
                (SELECT count(*) FROM audit_events WHERE operation_id=o.id) AS audits,
                (SELECT count(*) FROM notification_deliveries WHERE operation_id=o.id) AS deliveries,
                (SELECT count(*) FROM outbox_events WHERE operation_id=o.id) AS outbox
                FROM operations o WHERE o.id=?", [$id]);
            $before = $effects();
            verifyCondition($before && $before['status'] === 'completed' && $before['result_version'] === 1 &&
                $before['versions'] === 1 && $before['audits'] === 1 && $before['outbox'] === 0,
                'Outstanding registration did not reach a single committed version and audit.');
            $s->ops->process($id);
            $after = $effects();
            verifyCondition($before === $after, 'Redelivery changed a committed business effect.');
            $report['replayedOperations'][$id] = ['beforeRedelivery'=>$before, 'afterRedelivery'=>$after];
        }
        $report['retiredSavedCodesDenied'] = count($f->savedCodes);
        $report['ownerHistoryVersionsRead'] = [1, 2];
    }
    $report['restoredAccessVerified'] = true;
    echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL;
}

function seedPending(): void
{
    $service = Runtime::service();
    verifyCondition(getenv('CCS_FAULT_FIXTURE') === 'disposable' &&
        $service->db->row('SELECT current_database() AS db')['db'] === 'ccs', 'Use the disposable migration source.');
    for ($n = 0; $n < 2; ++$n) {
        echo $service->ops->accept((object)['configuration'=>null],null)['operationId'], PHP_EOL;
    }
}

function verifyMigrationFallback(): void
{
    $s = Runtime::service();
    verifyCondition(getenv('CCS_FAULT_FIXTURE') === 'disposable' &&
        $s->db->row("SELECT current_database() AS db,current_setting('server_version_num')::int / 10000 AS major")
            === ['db'=>'ccs','major'=>17], 'Expected the original disposable PostgreSQL 17 source.');
    [$crypto] = Runtime::keys()->load();
    $sealed = json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
    $f = $crypto->open($sealed,'ccs:test:restored-access');
    $owner = $s->auth->exchange($f->identity)['accessToken'];
    $request = (object)['appId'=>$f->identity->appId,'mode'=>'base'];
    [, $view] = $s->handle('POST','/api/v1/get',$request,$owner);
    verifyCondition($view['version'] === 2 && $view['configuration']->marker === 2, 'Source snapshot changed during rehearsal.');
    $write = $s->ops->accept((object)['appId'=>$request->appId,'version'=>2,'writeMode'=>'partial',
        'configuration'=>(object)['marker'=>17]],$s->auth->principal($owner));
    $s->ops->process($write['operationId']);
    [, $view] = $s->handle('POST','/api/v1/get',$request,$owner);
    verifyCondition($view['version'] === 3 && $view['configuration']->marker === 17, 'Original writer could not resume.');
}

match ($argv[1] ?? '') {
    'pending' => seedPending(),
    'fallback' => verifyMigrationFallback(),
    'seed' => seedAccess(),
    'seed-deferred' => seedAccess(true),
    'change-owner' => changeOwnerAfterBackup(),
    'verify' => verifyAccess($argv[2],in_array('--tier1',$argv,true)),
    default => throw new RuntimeException('Specify a restore fixture action.'),
};
