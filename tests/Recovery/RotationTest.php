<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Runtime;
use CCS\Workers\Maintenance;
use PHPUnit\Framework\TestCase;

final class RotationTest extends TestCase
{
    public function testBatchedRotationCanResumeAcrossProcesses(): void
    {
        $service = Runtime::service();
        self::assertSame('ccs_test',$service->db->row('SELECT current_database() AS name')['name']);
        $op = $service->ops->accept((object)['configuration'=>json_decode('{"initial":true,"clientIds":{"reader":{}}}'),
            'inheritance'=>json_decode('{"layers":{"prod":{"values":{"workerCount":3}}},"assignments":{"reader":"prod"}}')],null);
        $service->ops->process($op['operationId']);
        $login = (object)['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential']];
        $beforeToken = $service->auth->exchange($login)['accessToken'];
        $actor = $service->auth->principal($beforeToken);
        $snapshot = $service->db->row('SELECT document,committed_at FROM configuration_versions WHERE configuration_id=? AND version=1',[$actor['configuration_id']]);
        for ($v=1;$v<=52;++$v) {
            $change = $service->ops->accept((object)['appId'=>$op['appId'],'expectedVersion'=>$v,'configuration'=>$v],$actor);
            $service->ops->process($change['operationId']);
        }
        [$crypto,,,$kid] = Runtime::keys()->load(true);
        self::assertGreaterThan(0,Maintenance::rewrap($service->db,$crypto,$kid));
        $left = $service->db->row("SELECT count(*) AS n FROM configuration_versions WHERE document->'wrap'->>'kid'<>?",[$kid]);
        self::assertGreaterThan(0,$left['n']);
        unset($service,$crypto);
        $service = Runtime::service();
        [$crypto,,,$kid] = Runtime::keys()->load();
        while (Maintenance::rewrap($service->db,$crypto,$kid)>0) {
            // Simulate the replacement maintenance worker draining the persisted cursor.
        }
        $after = $service->db->row('SELECT document,committed_at FROM configuration_versions WHERE configuration_id=? AND version=1',[$actor['configuration_id']]);
        self::assertSame($snapshot['committed_at'],$after['committed_at']);
        self::assertSame(json_decode($snapshot['document'])->data,json_decode($after['document'])->data);
        self::assertSame($kid,json_decode($after['document'])->wrap->kid);
        [, $read] = $service->handle('POST','/api/v1/get',(object)['appId'=>$op['appId'],'version'=>1],$beforeToken);
        self::assertTrue($read['configuration']->initial);
        [, $resolved] = $service->handle('POST','/api/v1/get',(object)['appId'=>$op['appId'],'version'=>1,'mode'=>'resolved','clientId'=>'reader'],$beforeToken);
        self::assertSame(3,$resolved['configuration']->workerCount);
    }
}
