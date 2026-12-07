<?php

declare(strict_types=1);

namespace CCS\Tests\Concurrency;

use CCS\Api\Input;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

use function CCS\Tests\phpCliBinary;

require_once dirname(__DIR__).'/php-cli.php';

final class WritersTest extends TestCase
{
    private function race(array $requests, ?string $token, bool $process = true, ?string $route = null): array
    {
        $jobs = [];
        foreach ($requests as $request) {
            $cmd = [phpCliBinary()];
            if (PHP_OS_FAMILY === 'Windows') {
                $cmd = array_merge($cmd, ['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=sodium','-d','extension=pdo_pgsql','-d','extension=openssl']);
            }
            $cmd[] = __DIR__.'/writer.php';
            $proc = proc_open($cmd, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
            fwrite($pipes[0], json_encode(['body'=>$request,'token'=>$token,'process'=>$process,'route'=>$route], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $jobs[] = [$proc,$pipes];
        }
        $results = [];
        foreach ($jobs as [$proc,$pipes]) {
            $out = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($proc), $error);
            $results[] = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        }
        return $results;
    }

    public function testCompetingRecoveryRequestsAtOneGenerationIssueOneCredential(): void
    {
        $api = Runtime::service();
        $proof = random_bytes(32);
        $op = $api->ops->accept((object)['configuration'=>null,'idempotencyKey'=>Input::uuid(),'recoveryCommitment'=>hash('sha256',$proof)],null);
        $route = '/api/v1/operations/'.$op['operationId'].'/recovery/replace';
        $body = ['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'recoveryProof'=>bin2hex($proof),'expectedGeneration'=>0];
        $requests = array_map(static fn () => $body + ['requestId'=>Input::uuid()],range(1,4));
        $results = $this->race($requests,null,false,$route);
        self::assertSame([true],array_values(array_column($results,'issued')));
        self::assertSame(array_fill(0,3,'RECOVERY_CONFLICT'),array_values(array_column($results,'error')));
        $body['expectedGeneration'] = 1;
        $results = $this->race(array_fill(0,4,$body+['requestId'=>Input::uuid()]),null,false,$route);
        self::assertCount(1,array_filter(array_column($results,'issued')));
        self::assertSame([2,2,2,2],array_column($results,'generation'));
    }

    public function testConcurrentRegistrationsAndWriters(): void
    {
        $api = Runtime::service();
        self::assertSame('ccs_test', $api->db->row('SELECT current_database() AS name')['name']);
        $input = ['idempotencyKey'=>Input::uuid(),'configuration'=>null];
        $dup = $this->race(array_fill(0,10,$input), null);
        self::assertCount(1, array_unique(array_column($dup,'id')));
        self::assertCount(1, array_filter(array_column($dup,'bootstrap')));
        $op = $api->ops->accept((object)['configuration'=>null], null);
        $api->ops->process($op['operationId']);
        $token = $api->auth->exchange((object)['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential']])['accessToken'];
        $this->race(array_fill(0,10,['appId'=>$op['appId'],'expectedVersion'=>1,'configuration'=>null]), $token);
        $counts = $api->db->query("SELECT status,count(*) AS n FROM operations WHERE configuration_id=(SELECT id FROM configurations WHERE app_id=?) AND expected_version=1 GROUP BY status", [$op['appId']])->fetchAll();
        self::assertEquals(['completed'=>1,'conflict'=>9], array_column($counts,'n','status'));
    }

    public function testWaitingWriterCannotAdvanceAfterDeadline(): void
    {
        $api = Runtime::service();
        $db = $api->db;
        self::assertSame('ccs_test',$db->row('SELECT current_database() AS n')['n']);
        $created = $api->ops->accept((object)['configuration'=>'original'],null);
        $api->ops->process($created['operationId']);
        $identity = (object)['appId'=>$created['appId'],'ownerId'=>$created['ownerId'],'credential'=>$created['ownerCredential']];
        $actor = $api->auth->principal($api->auth->exchange($identity)['accessToken']);
        $deadline = $db->row("SELECT to_char((clock_timestamp()+interval '4 seconds') AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS stamp")['stamp'];
        $op = $api->ops->accept((object)['configuration'=>'late','appId'=>$created['appId'],'expectedVersion'=>1,'expiresAt'=>$deadline],$actor);
        $db->pdo->beginTransaction();
        try {
            $db->row('SELECT id FROM configurations WHERE app_id=? FOR UPDATE',[$created['appId']]);
            $proc = proc_open([phpCliBinary(),__DIR__.'/writer.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
            fwrite($pipes[0],json_encode(['operationId'=>$op['operationId']],JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $pid = (int)fgets($pipes[1]);
            for ($i=0;$i<200;++$i) {
                if ($db->row('SELECT pg_backend_pid()=ANY(pg_blocking_pids(?)) AS waiting',[$pid])['waiting']) {
                    break;
                }
                usleep(10000);
            }
            self::assertLessThan(200,$i);
            self::assertTrue($db->row('SELECT clock_timestamp() < ?::timestamptz AS timely',[$deadline])['timely']);
            $db->query('SELECT pg_sleep(greatest(0,extract(epoch FROM ?::timestamptz-clock_timestamp())))',[$deadline]);
            $db->pdo->commit();
        } finally {
            if ($db->pdo->inTransaction()) {
                $db->pdo->rollBack();
            }
            if (isset($proc)) {
                fclose($pipes[1]);
                self::assertSame(0,proc_close($proc));
            }
        }
        $outcome = $db->row("SELECT a.version,o.errors->0->>'code' AS reason FROM operations o
            JOIN configurations a ON a.id=o.configuration_id WHERE o.id=?",[$op['operationId']]);
        self::assertSame(['version'=>1,'reason'=>'OPERATION_EXPIRED'],$outcome);
    }

    public function testConcurrentAdmissionsRespectAvailableCapacity(): void
    {
        $api = Runtime::service();
        $pending = $api->db->row('SELECT count(*) AS n FROM outbox_events')['n'];
        putenv('CCS_MAX_PENDING='.($pending+1));
        try {
            $results = $this->race(array_fill(0,6,['configuration'=>null]), null, false);
            $accepted = array_column($results, 'id');
            foreach ($accepted as $id) {
                $api->ops->process($id);
            }
            self::assertCount(1, $accepted);
            self::assertSame(array_fill(0,5,'OVERLOADED'), array_column($results,'error'));
        } finally {
            putenv('CCS_MAX_PENDING');
        }
    }
}
